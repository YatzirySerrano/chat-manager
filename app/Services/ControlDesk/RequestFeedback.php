<?php

namespace App\Services\ControlDesk;

use Illuminate\Database\Query\Builder;

/**
 * «Retroalimentación» (retro) of a request in Mesa de Control: the request
 * had to be reworked (the credit did not pass and it was sent again,
 * analysis issues…). Only what the analyst confirms when completing it
 * counts («¿Tuvo retro?», `conversations.feedback_confirmed`); marking
 * «Necesita información» is a different thing and never counts. A request
 * without retro is «Calidad a la primera» (FPY); one with retro is
 * classified by how many times: 1, 2, 3 or more. Not confirmed = 0.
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
        return 'COALESCE(conversations.feedback_confirmed, 0)';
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
