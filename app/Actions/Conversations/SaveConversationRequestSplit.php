<?php

namespace App\Actions\Conversations;

use App\Enums\ConversationOutcome;
use App\Models\Conversation;
use App\Models\ConversationRequest;
use App\Models\User;
use App\Support\RequestFields\RequestFieldCatalog;
use App\Support\RequestOutcomeEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Splits a conversation that holds more than one credit request into its
 * sub-requests, or clears the split. A field manager (volante) sometimes
 * sends the request template several times, for different clients, so one
 * `outcome` / `outcome_amount` on the conversation cannot represent it.
 *
 * The analyst assigns the messages of each client and its result; this
 * replaces the conversation's sub-requests (conversation_requests) wholesale,
 * inside a transaction. An empty list removes the split and the conversation
 * goes back to behaving as a single request. The weekly volante report reads
 * the sub-requests when they exist.
 */
class SaveConversationRequestSplit
{
    /** The fields of a sub-request, in the order of a request. */
    private const FIELD_KEYS = ['cliente', 'sucursal', 'tipo', 'producto', 'monto_solicitado', 'desembolso', 'cantidad_a_pagar', 'video_desembolso', 'observaciones', 'telefono'];

    /**
     * @param  list<array{client?: ?string, branch?: ?string, type?: ?string, product?: ?string, requested?: ?string, outcome?: ?string, amount?: ?string, date?: ?string, message_ids?: list<int>}>  $groups
     * @param  string  $timezone  Platform time zone, for the result date.
     * @return int Number of sub-requests saved.
     */
    public function handle(Conversation $conversation, User $actor, array $groups, string $timezone): int
    {
        // Only the conversation's own messages may be assigned to a sub-request.
        $validMessageIds = $conversation->messages()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        return DB::transaction(function () use ($conversation, $actor, $groups, $timezone, $validMessageIds): int {
            $conversation->creditRequests()->delete();

            $position = 0;

            foreach ($groups as $group) {
                $outcome = ConversationOutcome::tryFrom((string) ($group['outcome'] ?? ''));
                $amount = $outcome === ConversationOutcome::Approved && isset($group['amount']) && $group['amount'] !== ''
                    ? number_format((float) $group['amount'], 2, '.', '')
                    : null;
                $date = $outcome === null ? null : $this->resultDate($group['date'] ?? null, $timezone);

                $request = new ConversationRequest;
                $request->forceFill([
                    'conversation_id' => $conversation->id,
                    'position' => $position++,
                    'request_fields' => $this->fields($group),
                    'message_ids' => array_values(array_intersect(
                        array_map('intval', $group['message_ids'] ?? []),
                        $validMessageIds,
                    )),
                    'outcome' => $outcome?->value,
                    'outcome_amount' => $amount,
                    'outcome_at' => $date?->utc()->format('Y-m-d H:i:s'),
                    'outcome_by_user_id' => $outcome === null ? null : $actor->id,
                ])->save();
            }

            return $position;
        });
    }

    /**
     * The request data of a sub-request as a {key,label,value} list, in the
     * order of a request, dropping the empty fields.
     *
     * @param  array{client?: ?string, branch?: ?string, type?: ?string, product?: ?string, requested?: ?string}  $group
     * @return list<array{key: string, label: string, value: string}>
     */
    private function fields(array $group): array
    {
        $values = [
            'cliente' => $group['client'] ?? null,
            'sucursal' => $group['branch'] ?? null,
            'tipo' => $group['type'] ?? null,
            'producto' => $group['product'] ?? null,
            // «Monto solicitado» as people read it («$3,000»).
            'monto_solicitado' => is_string($requested = $group['requested'] ?? null) && ($amount = RequestOutcomeEvidence::amount($requested)) !== null
                ? RequestOutcomeEvidence::display($amount)
                : $requested,
            // What was resolved, as the requests sheet records it.
            'desembolso' => self::money($group['disbursement'] ?? null),
            'cantidad_a_pagar' => self::money($group['payment'] ?? null),
            'video_desembolso' => is_string($group['video'] ?? null) ? mb_strtoupper(trim($group['video'])) : null,
            'observaciones' => $group['observations'] ?? null,
            'telefono' => $group['phone'] ?? null,
        ];

        $fields = [];

        foreach (self::FIELD_KEYS as $key) {
            $value = is_string($values[$key] ?? null) ? trim((string) $values[$key]) : '';

            if ($value !== '') {
                $fields[] = [
                    'key' => $key,
                    'label' => (string) RequestFieldCatalog::labelOf($key),
                    'value' => mb_substr($value, 0, RequestFieldCatalog::VALUE_MAX),
                ];
            }
        }

        return $fields;
    }

    /** «2521.4» → «$2,521.40»; as written when it is not an amount. */
    private static function money(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $amount = RequestOutcomeEvidence::amount($value);

        return $amount !== null ? RequestOutcomeEvidence::display($amount) : $value;
    }

    /**
     * The local result date (Y-m-d) at noon, or now when none is given.
     */
    private function resultDate(?string $date, string $timezone): CarbonImmutable
    {
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);

            if ($parsed instanceof CarbonImmutable) {
                return $parsed->setTime(12, 0);
            }
        }

        return CarbonImmutable::now($timezone);
    }
}
