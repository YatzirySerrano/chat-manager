<?php

namespace App\Services\VolanteCredits;

use App\Enums\ConversationOrigin;
use App\Enums\ConversationOutcome;
use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Models\Tag;
use App\Services\ControlDesk\ControlDeskPeriod;
use App\Services\PlatformSettings;
use App\Support\Branches\BranchResolver;
use App\Support\RequestFields\FilterOptionValue;
use App\Support\RequestFields\RequestFieldCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * «Créditos autorizados de asesores volante»: the weekly report the team sends
 * with every credit authorized this week to a request written by a field
 * manager tagged as «VOLANTE».
 *
 * A credit request is a Conversation; its authorized result lives in
 * `outcome` / `outcome_amount` / `outcome_at`, and its data (cliente,
 * sucursal, producto, tipo) in `request_fields` (RequestFieldCatalog). The
 * volante is the CONTACT who wrote the request, included only when that
 * contact carries the «volante» tag (etiqueta). The sucursal comes from the
 * contact's sucursal etiqueta («MIACATLAN» next to «VOLANTE»), as everywhere
 * else (BranchResolver). Grouped by sucursal and, within it, by volante, with
 * subtotals and a grand total.
 *
 * The amount is the authorized one (`outcome_amount`); the date is when the
 * result was recorded (`outcome_at`, or the completion). The product shows
 * without the disbursement day field managers append (FilterOptionValue), so
 * «S12 JUEVES» reads «S12».
 *
 * @phpstan-type Row array{folio: string, conversation_id: int, url: string, date: string, date_iso: string, sucursal: string, cliente: string, volante: string, tipo: string, monto: float, producto: string}
 * @phpstan-type VolanteGroup array{volante: string, rows: list<Row>, count: int, amount: float}
 * @phpstan-type BranchGroup array{sucursal: string, count: int, amount: float, volantes: list<VolanteGroup>}
 * @phpstan-type Report array{period: array<string, mixed>, tag_exists: bool, rows: list<Row>, branches: list<BranchGroup>, totals: array{count: int, amount: float, volantes: int, sucursales: int}}
 */
class VolanteCreditsReport
{
    /** The etiqueta that marks a contact as a field manager (asesor volante). */
    public const TAG_SLUG = 'volante';

    /** Date of the authorization: when recorded, or the completion without one. */
    private const DATE = 'COALESCE(conversations.outcome_at, conversations.completed_at)';

    private const FALLBACK = '—';

    public function __construct(private PlatformSettings $settings) {}

    public function timezone(): string
    {
        return (string) $this->settings->get('general.timezone', config('app.timezone', 'UTC'));
    }

    /**
     * The ISO week (Monday–Sunday) anchored on a local date (today by default).
     */
    public function period(?string $date = null): ControlDeskPeriod
    {
        return ControlDeskPeriod::resolve('week', $date, null, null, $this->timezone());
    }

    /**
     * Whether the «volante» etiqueta exists: without it the report is empty
     * and the screen explains how to create it, instead of looking broken.
     */
    public function tagExists(): bool
    {
        return Tag::query()->where('slug', self::TAG_SLUG)->exists();
    }

    /**
     * @return Report
     */
    public function build(ControlDeskPeriod $period): array
    {
        $timezone = $period->timezone;

        $approved = ConversationOutcome::Approved->value;

        $conversations = Conversation::query()
            ->with(['contact:id,name', 'creditRequests'])
            ->where('conversations.origin', ConversationOrigin::Live->value)
            ->whereNull('conversations.history_only_at')
            ->whereNull('conversations.merged_at')
            ->where('conversations.status', ConversationStatus::Closed->value)
            ->whereNotNull('conversations.completed_at')
            // Approved as a whole, or split into sub-requests with an approval.
            ->where(fn ($query) => $query
                ->where('conversations.outcome', $approved)
                ->orWhereHas('creditRequests', fn ($sub) => $sub->where('outcome', $approved)))
            ->whereRaw(self::DATE.' >= ?', [$period->fromUtc()])
            ->whereRaw(self::DATE.' < ?', [$period->toUtc()])
            ->whereHas('tags', fn ($query) => $query->where('tags.slug', self::TAG_SLUG))
            ->orderByRaw(self::DATE)
            ->orderByDesc('conversations.id')
            ->get();

        $rows = [];
        $branchTags = BranchResolver::tagsFor($conversations->pluck('contact_id'));

        foreach ($conversations as $conversation) {
            $volante = self::clean($conversation->contact?->name);
            $contactBranches = $branchTags[$conversation->contact_id] ?? [];

            // A split conversation contributes one row per approved sub-request
            // (each its own client and amount); a normal one, its single row.
            if ($conversation->creditRequests->isNotEmpty()) {
                foreach ($conversation->creditRequests as $sub) {
                    if ($sub->outcome !== ConversationOutcome::Approved) {
                        continue;
                    }

                    $fields = RequestFieldCatalog::values($sub->request_fields);
                    $date = CarbonImmutable::instance($sub->outcome_at ?? $conversation->outcome_at ?? $conversation->completed_at)->setTimezone($timezone);

                    $rows[] = $this->row($conversation->id, $conversation->id.'-'.($sub->position + 1), $date, $fields, $volante, (float) ($sub->outcome_amount ?? 0), $contactBranches);
                }

                continue;
            }

            if ($conversation->outcome !== ConversationOutcome::Approved) {
                continue;
            }

            $fields = RequestFieldCatalog::values($conversation->request_fields);
            $date = CarbonImmutable::instance($conversation->outcome_at ?? $conversation->completed_at)->setTimezone($timezone);

            $rows[] = $this->row($conversation->id, (string) $conversation->id, $date, $fields, $volante, (float) ($conversation->outcome_amount ?? 0), $contactBranches);
        }

        $rows = $this->sort($rows);

        return [
            'period' => $this->periodMeta($period),
            'tag_exists' => $this->tagExists(),
            'rows' => $rows,
            'branches' => $this->group($rows),
            'totals' => [
                'count' => count($rows),
                'amount' => round(array_sum(array_map(fn (array $row): float => $row['monto'], $rows)), 2),
                'volantes' => count(array_unique(array_map(fn (array $row): string => $row['volante'], $rows))),
                'sucursales' => count(array_unique(array_map(fn (array $row): string => $row['sucursal'], $rows))),
            ],
        ];
    }

    /**
     * «SEMANA 48 · DEL 23 AL 27 DE NOVIEMBRE» and the dates the screen and
     * the sheet share.
     *
     * @return array<string, mixed>
     */
    public function periodMeta(ControlDeskPeriod $period): array
    {
        $from = $period->from;
        $to = $period->lastDay();
        $months = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

        $span = $from->month === $to->month
            ? 'DEL '.$from->format('d').' AL '.$to->format('d').' DE '.$months[$to->month - 1]
            : 'DEL '.$from->format('d').' DE '.$months[$from->month - 1].' AL '.$to->format('d').' DE '.$months[$to->month - 1];

        return [
            ...$period->toArray(),
            'iso_week' => $from->isoWeek,
            'iso_year' => $from->isoWeekYear,
            'week_label' => 'SEMANA '.$from->isoWeek,
            'span_label' => $span.' '.$to->year,
            'prev' => $from->subWeek()->toDateString(),
            'next' => $from->addWeek()->toDateString(),
        ];
    }

    /**
     * Rows grouped by sucursal and, within each, by volante, with subtotals.
     *
     * @param  list<Row>  $rows
     * @return list<BranchGroup>
     */
    private function group(array $rows): array
    {
        $bySucursal = [];

        foreach ($rows as $row) {
            $bySucursal[$row['sucursal']][$row['volante']][] = $row;
        }

        $groups = [];

        foreach ($bySucursal as $sucursal => $volantesRaw) {
            $volantes = [];
            $branchAmount = 0.0;
            $branchCount = 0;

            foreach ($volantesRaw as $volante => $volanteRows) {
                $amount = round(array_sum(array_map(fn (array $row): float => $row['monto'], $volanteRows)), 2);
                $volantes[] = [
                    'volante' => (string) $volante,
                    'rows' => $volanteRows,
                    'count' => count($volanteRows),
                    'amount' => $amount,
                ];
                $branchAmount += $amount;
                $branchCount += count($volanteRows);
            }

            $groups[] = [
                'sucursal' => (string) $sucursal,
                'count' => $branchCount,
                'amount' => round($branchAmount, 2),
                'volantes' => $volantes,
            ];
        }

        return $groups;
    }

    /**
     * Ordered by sucursal (the unknown one last), then volante, then date and
     * client, so the groups come out stable.
     *
     * @param  list<Row>  $rows
     * @return list<Row>
     */
    private function sort(array $rows): array
    {
        usort($rows, fn (array $a, array $b): int => [
            $a['sucursal'] === self::FALLBACK, Str::lower($a['sucursal']), Str::lower($a['volante']), $a['date_iso'], Str::lower($a['cliente']),
        ] <=> [
            $b['sucursal'] === self::FALLBACK, Str::lower($b['sucursal']), Str::lower($b['volante']), $b['date_iso'], Str::lower($b['cliente']),
        ]);

        return $rows;
    }

    /**
     * One report row from a set of request fields and its authorized amount.
     * The client falls back to the volante's own name when the request did
     * not name one.
     *
     * @param  array<string, string>  $fields  request_fields values by key
     * @param  list<string>  $branchTags  the contact's sucursal etiquetas
     * @return Row
     */
    private function row(int $conversationId, string $folio, CarbonImmutable $date, array $fields, string $volante, float $monto, array $branchTags): array
    {
        $cliente = self::clean($fields['cliente'] ?? null);

        return [
            'folio' => $folio,
            // The conversation the credit was taken from (opens it in Conversaciones).
            'conversation_id' => $conversationId,
            'url' => route('conversations.show', $conversationId),
            'date' => $date->format('d/m/Y'),
            'date_iso' => $date->toDateString(),
            'sucursal' => BranchResolver::resolve($branchTags, $fields['sucursal'] ?? null) ?? self::FALLBACK,
            'cliente' => $cliente !== self::FALLBACK ? $cliente : $volante,
            'volante' => $volante,
            'tipo' => self::clean($fields['tipo'] ?? null),
            'monto' => $monto,
            'producto' => self::product($fields['producto'] ?? null),
        ];
    }

    private static function clean(?string $value): string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? self::FALLBACK : $value;
    }

    /**
     * The product without the disbursement day appended to it.
     */
    private static function product(?string $value): string
    {
        $value = $value === null ? '' : FilterOptionValue::withoutTrailingWeekday($value);

        return $value === '' ? self::FALLBACK : $value;
    }
}
