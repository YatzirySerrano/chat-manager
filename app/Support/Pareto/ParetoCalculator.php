<?php

namespace App\Support\Pareto;

/**
 * The single Pareto method of the platform (docs/mesa-de-control.md,
 * section 4), the same on the boards, the exports and the API.
 *
 * - Positive values are ordered from the largest to the smallest; ties by
 *   `key` ascending (natural order), so the result is stable.
 * - `share` = value ÷ Σ positives × 100 and `cumulative` = Σ shares so far,
 *   both computed from the accumulated values with full precision (never by
 *   adding rounded shares).
 * - The cut is the first category whose cumulative share reaches 80 %.
 * - `group` and `rest`: how many categories, their % of the categories, their
 *   value and their % of the total.
 * - Negative values form a separate Pareto of losses (largest absolute loss
 *   first, over the total of losses), with the same cut.
 * - The reconciliation tells Σ positives, Σ negatives, the net and how many
 *   categories are zero.
 * - Without positive total there is no base: `no_base` true («Sin base para
 *   calcular la concentración»).
 *
 * Pure: no database, no clock.
 *
 * @phpstan-type ParetoInput array{key: string|int, label: string, value: int|float}
 * @phpstan-type ParetoItem array{key: string, label: string, value: int|float, share: float, cumulative: float, in_group: bool, position: int}
 * @phpstan-type ParetoSlice array{count: int, categories_pct: float, value: int|float, value_pct: float}
 * @phpstan-type ParetoResult array{no_base: bool, total: int|float, items: list<ParetoItem>, cut_position: int|null, group: ParetoSlice, rest: ParetoSlice, reading: string, losses: list<ParetoItem>, reconciliation: array{positive: int|float, negative: int|float, net: int|float, zero_count: int}}
 */
final class ParetoCalculator
{
    /** Cumulative share (in %) that closes the group. */
    public const THRESHOLD = 80;

    public const NO_BASE_READING = 'Sin base para calcular la concentración';

    /**
     * @param  iterable<ParetoInput>  $items
     * @param  string  $categories  Plural noun of the categories («analistas»).
     * @param  string  $measure  What the values measure («solicitudes procesadas»).
     * @return ParetoResult
     */
    public static function calculate(iterable $items, string $categories = 'analistas', string $measure = 'solicitudes procesadas'): array
    {
        $positives = [];
        $negatives = [];
        $zeros = 0;

        foreach ($items as $item) {
            $normalized = ['key' => (string) $item['key'], 'label' => (string) $item['label'], 'value' => $item['value']];

            match (true) {
                $item['value'] > 0 => $positives[] = $normalized,
                $item['value'] < 0 => $negatives[] = $normalized,
                default => $zeros++,
            };
        }

        $positive = array_sum(array_column($positives, 'value'));
        $negative = array_sum(array_column($negatives, 'value'));

        [$ranked, $cut] = self::rank($positives, $positive);
        [$losses] = self::rank(array_map(fn (array $item): array => [...$item, 'value' => -$item['value']], $negatives), -$negative);
        // Losses keep their sign in the output.
        $losses = array_map(fn (array $item): array => [...$item, 'value' => -$item['value']], $losses);

        $count = count($ranked);
        $groupCount = $cut ?? 0;
        $groupValue = array_sum(array_column(array_slice($ranked, 0, $groupCount), 'value'));
        $restValue = $positive - $groupValue;
        $noBase = $positive <= 0;

        $group = [
            'count' => $groupCount,
            'categories_pct' => $count > 0 ? $groupCount / $count * 100 : 0.0,
            'value' => $groupValue,
            'value_pct' => $noBase ? 0.0 : $groupValue / $positive * 100,
        ];
        $rest = [
            'count' => $count - $groupCount,
            'categories_pct' => $count > 0 ? ($count - $groupCount) / $count * 100 : 0.0,
            'value' => $restValue,
            'value_pct' => $noBase ? 0.0 : $restValue / $positive * 100,
        ];

        return [
            'no_base' => $noBase,
            'total' => $positive,
            'items' => $ranked,
            'cut_position' => $cut,
            'group' => $group,
            'rest' => $rest,
            'reading' => $noBase ? self::NO_BASE_READING : self::reading($count, $group, $rest, $categories, $measure),
            'losses' => $losses,
            'reconciliation' => [
                'positive' => $positive,
                'negative' => $negative,
                'net' => $positive + $negative,
                'zero_count' => $zeros,
            ],
        ];
    }

    /**
     * Orders positive values and marks the group up to the cut.
     *
     * @param  list<array{key: string, label: string, value: int|float}>  $items
     * @return array{0: list<ParetoItem>, 1: int|null}
     */
    private static function rank(array $items, int|float $total): array
    {
        usort($items, fn (array $a, array $b): int => $b['value'] <=> $a['value'] ?: strnatcmp($a['key'], $b['key']));

        $ranked = [];
        $accumulated = 0;
        $cut = null;

        foreach ($items as $index => $item) {
            $accumulated += $item['value'];
            $position = $index + 1;
            $reached = $accumulated * 100 >= self::THRESHOLD * $total;

            $ranked[] = [
                'key' => $item['key'],
                'label' => $item['label'],
                'value' => $item['value'],
                'share' => $total > 0 ? $item['value'] / $total * 100 : 0.0,
                'cumulative' => $total > 0 ? $accumulated / $total * 100 : 0.0,
                'in_group' => $cut === null,
                'position' => $position,
            ];

            if ($cut === null && $reached) {
                $cut = $position;
            }
        }

        return [$ranked, $cut];
    }

    /**
     * «2 de 10 analistas (20%) concentran el 80% de las solicitudes
     * procesadas; las 8 restantes concentran el 20%».
     *
     * @param  ParetoSlice  $group
     * @param  ParetoSlice  $rest
     */
    private static function reading(int $count, array $group, array $rest, string $categories, string $measure): string
    {
        $text = sprintf(
            '%d de %d %s (%s) %s el %s de las %s',
            $group['count'],
            $count,
            $categories,
            self::percent($group['categories_pct']),
            $group['count'] === 1 ? 'concentra' : 'concentran',
            self::percent($group['value_pct']),
            $measure,
        );

        if ($rest['count'] === 0) {
            return $text;
        }

        return $text.sprintf(
            '; %s concentra%s el %s',
            $rest['count'] === 1 ? 'la restante' : "las {$rest['count']} restantes",
            $rest['count'] === 1 ? '' : 'n',
            self::percent($rest['value_pct']),
        );
    }

    /**
     * «20%», «88.89%»: two decimals at most, only when there are.
     */
    private static function percent(float $value): string
    {
        $rounded = round($value, 2);

        return rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.').'%';
    }
}
