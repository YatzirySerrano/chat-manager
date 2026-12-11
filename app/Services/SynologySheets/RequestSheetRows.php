<?php

namespace App\Services\SynologySheets;

use App\Enums\ConversationOutcome;
use App\Models\Conversation;
use App\Models\ConversationRequest;
use App\Services\ControlDesk\RequestCompleteness;
use App\Support\Branches\BranchResolver;
use App\Support\RequestFields\RequestFieldCatalog;
use App\Support\RequestOutcomeEvidence;
use App\Support\Sheets\SheetRow;
use Carbon\CarbonImmutable;

/**
 * What «ATENCION A SOLICITUDES» should hold for one conversation, read from
 * the database (the source of truth):
 *
 * - a completed request of Mesa de Control: one row, or one per request when
 *   it was split («¿Más de una solicitud?»), keyed CM-{conversation}-{n};
 * - «No es solicitud», merged into another or of another department: no
 *   rows (any written before are cleared);
 * - reopened or still open: null, the sheet is left as it is until it is
 *   completed again (then its rows are updated in place).
 *
 * Requests completed before synology_sheets.since are never written.
 *
 * @phpstan-import-type Data from SheetRow
 */
class RequestSheetRows
{
    public function __construct(private RequestCompleteness $completeness) {}

    /**
     * @return list<Data>|null
     */
    public function for(?Conversation $conversation): ?array
    {
        if ($conversation === null || $conversation->not_request_at !== null || $conversation->merged_at !== null) {
            return [];
        }

        if (! $this->completeness->applies($conversation)) {
            return [];
        }

        if ($conversation->completed_at === null) {
            return null;
        }

        $timezone = (string) config('synology_sheets.timezone', 'America/Mexico_City');
        $completed = CarbonImmutable::instance($conversation->completed_at)->setTimezone($timezone);
        $since = config('synology_sheets.since');

        if (is_string($since) && $since !== '' && $completed->toDateString() < $since) {
            return null;
        }

        $conversation->loadMissing(['contact:id,name', 'closedBy:id,name', 'creditRequests.completedBy:id,name']);

        $fields = RequestFieldCatalog::values($conversation->request_fields);
        $branchTags = $conversation->contact_id !== null
            ? (BranchResolver::tagsFor([$conversation->contact_id])[$conversation->contact_id] ?? [])
            : [];
        $gestor = trim((string) $conversation->contact?->name);
        $analyst = trim((string) $conversation->closedBy?->name);

        if ($conversation->creditRequests->isNotEmpty()) {
            return $conversation->creditRequests
                ->sortBy('position')
                ->values()
                ->map(fn (ConversationRequest $sub, int $index): array => $this->row(
                    'CM-'.$conversation->id.'-'.($index + 1),
                    CarbonImmutable::instance($sub->outcome_at ?? $conversation->outcome_at ?? $conversation->completed_at)->setTimezone($timezone),
                    // The sub-request's own data; what only the conversation captured (resolution, phone) fills the rest of the first.
                    [...($index === 0 ? $fields : []), ...RequestFieldCatalog::values($sub->request_fields)],
                    $sub->outcome,
                    $sub->outcome_amount,
                    $branchTags,
                    $gestor,
                    trim((string) $sub->completedBy?->name) ?: $analyst,
                ))
                ->all();
        }

        return [$this->row(
            'CM-'.$conversation->id.'-1',
            CarbonImmutable::instance($conversation->outcome_at ?? $conversation->completed_at)->setTimezone($timezone),
            $fields,
            $conversation->outcome,
            $conversation->outcome_amount,
            $branchTags,
            $gestor,
            $analyst,
        )];
    }

    /**
     * @param  array<string, string>  $fields
     * @param  list<string>  $branchTags
     * @return Data
     */
    private function row(string $key, CarbonImmutable $date, array $fields, ?ConversationOutcome $outcome, ?string $authorized, array $branchTags, string $gestor, string $analyst): array
    {
        $amount = static function (?string $value): ?float {
            $plain = $value === null ? null : RequestOutcomeEvidence::amount($value);

            return $plain === null ? null : (float) $plain;
        };

        // MONTO, as the team's rows show it: a restructuring («Reestructura»)
        // authorizes nothing and carries what is owed; an approval, the
        // authorized amount; a rejection or a cancellation, what was requested.
        $monto = match (true) {
            RequestFieldCatalog::restructureType($fields['tipo'] ?? null) => $amount($fields['monto_en_adeudo'] ?? null),
            $outcome === ConversationOutcome::Approved => $authorized !== null ? (float) $authorized : $amount($fields['monto_autorizado'] ?? null),
            default => $amount($fields['monto_solicitado'] ?? null),
        };

        $approved = $outcome === ConversationOutcome::Approved;
        $rejected = $outcome === ConversationOutcome::Rejected;
        $video = mb_strtoupper(trim($fields['video_desembolso'] ?? ''));

        return [
            'key' => $key,
            'date' => $date,
            // As the request wrote it; else the contact's sucursal etiqueta.
            'sucursal' => trim($fields['sucursal'] ?? '') !== '' ? trim($fields['sucursal']) : (string) (BranchResolver::resolve($branchTags, null) ?? ''),
            'cliente' => trim($fields['cliente'] ?? $fields['grupo'] ?? ''),
            'tipo' => trim($fields['tipo'] ?? ''),
            'producto' => trim($fields['producto'] ?? ''),
            'monto' => $monto,
            // As the team's rows show it: a rejection disbursed nothing ($0.00); a
            // cancellation keeps what was offered, if it was captured.
            'desembolso' => $rejected ? 0.0 : $amount($fields['desembolso'] ?? null),
            'pago' => $rejected ? 0.0 : $amount($fields['cantidad_a_pagar'] ?? null),
            'outcome' => $outcome,
            'gestor' => $gestor,
            'analista' => $analyst,
            'telefono' => trim($fields['telefono'] ?? ''),
            // «STATUS DE VIDEO DESEMBOLSO»: SI, NO, RETRO or NA as answered; nothing
            // was disbursed in a rejection or a cancellation («NO»).
            'video' => $video !== '' ? $video : ($approved || $outcome === null ? '' : 'NO'),
            'observaciones' => trim($fields['observaciones'] ?? ''),
        ];
    }
}
