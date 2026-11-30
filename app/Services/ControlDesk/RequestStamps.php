<?php

namespace App\Services\ControlDesk;

use App\Enums\ConversationEventType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The time stamps of requests read from their timeline
 * (docs/mesa-de-control.md, section 1), for any number of requests in two
 * bounded queries:
 *
 * - ready: the first «Solicitud confirmada como completa»
 *   (readiness_confirmed); a request that never needed information is ready
 *   since it was received;
 * - taken: the first accepted, assigned or auto_assigned event;
 * - pauses: the «Esperando información» intervals (readiness_reverted until
 *   the next readiness_confirmed), counted only between taken and resolved.
 *
 * Durations are in minutes with full precision; a missing or inconsistent
 * stamp gives null, never zero.
 *
 * @phpstan-type Stamps array{ready_at: CarbonImmutable|null, taken_at: CarbonImmutable|null, pauses: list<array{0: CarbonImmutable, 1: CarbonImmutable|null}>}
 * @phpstan-type Durations array{lead: float|null, queue: float|null, active: float|null, taken_at: CarbonImmutable|null}
 */
class RequestStamps
{
    private const TAKEN = [ConversationEventType::Accepted, ConversationEventType::Assigned, ConversationEventType::AutoAssigned];

    /**
     * @param  list<int>  $ids
     * @return array<int, Stamps>
     */
    public function load(array $ids): array
    {
        $stamps = [];

        foreach (array_chunk($ids, 2000) as $chunk) {
            $taken = array_map(fn (ConversationEventType $type): string => $type->value, self::TAKEN);
            $rows = DB::table('conversation_events')
                ->whereIn('conversation_id', $chunk)
                ->whereIn('type', [...$taken, ConversationEventType::ReadinessConfirmed->value, ConversationEventType::ReadinessReverted->value])
                ->groupBy('conversation_id')
                ->select('conversation_id')
                ->selectRaw('MIN(CASE WHEN type IN (?, ?, ?) THEN created_at END) AS taken_at', $taken)
                ->selectRaw('MIN(CASE WHEN type = ? THEN created_at END) AS ready_at', [ConversationEventType::ReadinessConfirmed->value])
                ->selectRaw('SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) AS reverts', [ConversationEventType::ReadinessReverted->value])
                ->get();
            $paused = [];

            foreach ($rows as $row) {
                $id = (int) $row->conversation_id;
                $stamps[$id] = [
                    'ready_at' => self::time($row->ready_at),
                    'taken_at' => self::time($row->taken_at),
                    'pauses' => [],
                ];

                if ((int) $row->reverts > 0) {
                    $paused[] = $id;
                }
            }

            // Only the requests that ever waited for information (few) need their readiness events.
            if ($paused !== []) {
                $events = DB::table('conversation_events')
                    ->whereIn('conversation_id', $paused)
                    ->whereIn('type', [ConversationEventType::ReadinessConfirmed->value, ConversationEventType::ReadinessReverted->value])
                    ->orderBy('conversation_id')
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get(['conversation_id', 'type', 'created_at']);
                $open = [];
                $pauses = [];

                foreach ($events as $event) {
                    $id = (int) $event->conversation_id;
                    $at = self::time($event->created_at);

                    if ($at === null) {
                        continue;
                    }

                    if ($event->type === ConversationEventType::ReadinessReverted->value) {
                        $open[$id] ??= $at;
                    } elseif (isset($open[$id])) {
                        $pauses[$id][] = [$open[$id], $at];
                        unset($open[$id]);
                    }
                }

                foreach ($open as $id => $since) {
                    $pauses[$id][] = [$since, null];
                }

                foreach ($pauses as $id => $intervals) {
                    if (isset($stamps[$id])) {
                        $stamps[$id] = [...$stamps[$id], 'pauses' => $intervals];
                    }
                }
            }
        }

        return $stamps;
    }

    /**
     * Lead time, queue time and active attention of one request, in minutes.
     *
     * @param  Stamps|null  $stamps
     * @return Durations
     */
    public static function durations(?CarbonImmutable $received, ?CarbonImmutable $resolved, ?array $stamps): array
    {
        $taken = $stamps['taken_at'] ?? null;
        // Never needed information: ready since it was received.
        $ready = $stamps === null || ($stamps['ready_at'] === null && $stamps['pauses'] === []) ? $received : $stamps['ready_at'];

        $lead = $received !== null && $resolved !== null && $resolved->greaterThanOrEqualTo($received)
            ? ($resolved->getTimestamp() - $received->getTimestamp()) / 60
            : null;

        $queue = $taken !== null && $ready !== null
            ? max(0, $taken->getTimestamp() - $ready->getTimestamp()) / 60
            : null;

        $active = null;

        if ($taken !== null && $resolved !== null && $resolved->greaterThanOrEqualTo($taken)) {
            $seconds = $resolved->getTimestamp() - $taken->getTimestamp();

            foreach ($stamps['pauses'] ?? [] as [$start, $end]) {
                $from = max($start->getTimestamp(), $taken->getTimestamp());
                $until = min(($end ?? $resolved)->getTimestamp(), $resolved->getTimestamp());

                if ($until > $from) {
                    $seconds -= $until - $from;
                }
            }

            $active = max(0, $seconds) / 60;
        }

        return ['lead' => $lead, 'queue' => $queue, 'active' => $active, 'taken_at' => $taken];
    }

    /**
     * A stored UTC timestamp.
     */
    public static function time(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value, 'UTC') : null;
    }
}
