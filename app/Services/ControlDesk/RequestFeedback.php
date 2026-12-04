<?php

namespace App\Services\ControlDesk;

use App\Enums\ConversationEventType;
use App\Models\Conversation;
use Illuminate\Database\Query\Builder;

/**
 * «Retroalimentación» (retro) of a request in Mesa de Control: every time it
 * went back to the field manager because something was missing. Field
 * managers know by policy what a request must carry, so a request that
 * needed no retro is «Calidad a la primera» (FPY) and one that needed it is
 * classified by how many times: 1, 2, 3 or more.
 *
 * The analyst confirms it when completing the request («¿Tuvo retro?»,
 * `conversations.feedback_confirmed`); while not confirmed, it is counted
 * from what already happened:
 *
 * - each «Necesita información» a person gave the request (the
 *   `readiness_reverted` event: returned to the field manager, out of the
 *   queue until the data arrives), and
 * - each one registered by hand («Registrar retroalimentación»,
 *   request_reprocesses), for a retro given outside that button.
 *
 * The filter values travel the same in the web boards, the exports and the
 * API (`quality`).
 */
final class RequestFeedback
{
    public const FIRST_PASS = 'first_pass';

    public const WITH_FEEDBACK = 'feedback';

    public const ONCE = 'feedback_1';

    public const TWICE = 'feedback_2';

    public const THREE_OR_MORE = 'feedback_3_plus';

    /** Values of the `quality` filter. */
    public const VALUES = [self::FIRST_PASS, self::WITH_FEEDBACK, self::ONCE, self::TWICE, self::THREE_OR_MORE];

    /** The classification of every request: one bucket each. */
    public const BUCKETS = [self::FIRST_PASS, self::ONCE, self::TWICE, self::THREE_OR_MORE];

    public static function label(string $value): string
    {
        return match ($value) {
            self::FIRST_PASS => 'FPY · Calidad a la primera',
            self::WITH_FEEDBACK => 'Con retro (todas)',
            self::ONCE => 'Con 1 retro',
            self::TWICE => 'Con 2 retros',
            self::THREE_OR_MORE => 'Con 3 o más retros',
            default => $value,
        };
    }

    /**
     * Options of the filter, in this order.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (string $value): array => ['value' => $value, 'label' => self::label($value)], self::VALUES);
    }

    /**
     * The bucket of a request with `$count` retros.
     */
    public static function bucket(int $count): string
    {
        return match (true) {
            $count <= 0 => self::FIRST_PASS,
            $count === 1 => self::ONCE,
            $count === 2 => self::TWICE,
            default => self::THREE_OR_MORE,
        };
    }

    /**
     * SQL of the number of retros of the row of `conversations`.
     *
     * @return literal-string
     */
    public static function sql(): string
    {
        return 'COALESCE(conversations.feedback_confirmed, (SELECT COUNT(*) FROM conversation_events AS feedback_events'
            .' WHERE feedback_events.conversation_id = conversations.id'
            ." AND feedback_events.type = '".ConversationEventType::ReadinessReverted->value."')"
            .' + (SELECT COUNT(*) FROM request_reprocesses AS feedback_manual'
            .' WHERE feedback_manual.conversation_id = conversations.id))';
    }

    /**
     * The retros counted from the timeline of one request (what «¿Tuvo
     * retro?» offers before the analyst confirms it).
     */
    public static function automatic(Conversation $conversation): int
    {
        return $conversation->events()->where('type', ConversationEventType::ReadinessReverted->value)->count()
            + $conversation->reprocesses()->count();
    }

    /**
     * Keep the requests of one value of the filter (unknown values: none).
     */
    public static function constrain(Builder $query, string $value): Builder
    {
        $sql = self::sql();

        return match ($value) {
            self::FIRST_PASS => $query->whereRaw($sql.' = 0'),
            self::WITH_FEEDBACK => $query->whereRaw($sql.' >= 1'),
            self::ONCE => $query->whereRaw($sql.' = 1'),
            self::TWICE => $query->whereRaw($sql.' = 2'),
            self::THREE_OR_MORE => $query->whereRaw($sql.' >= 3'),
            default => $query->whereRaw('1 = 0'),
        };
    }
}
