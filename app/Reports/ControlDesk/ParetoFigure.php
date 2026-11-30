<?php

namespace App\Reports\ControlDesk;

/**
 * Geometry of the Pareto chart of the team PDF, drawn as inline SVG with
 * the look of resources/js/components/charts/ParetoChart.vue: bars in
 * descending order on the left axis (the group up to the cut green over a
 * light band, the rest blue), the cumulative share as a line with markers
 * on the right axis (0–100 %), a dashed 80 % reference and a dashed
 * vertical line with a marker and its percentage at the cut category.
 *
 * The values arrive computed by ParetoCalculator; this only places them.
 */
final class ParetoFigure
{
    /**
     * @param  array<string, mixed>  $pareto  The Pareto of the team board.
     * @return array<string, mixed>|null Null when there is nothing to draw.
     */
    public static function build(array $pareto, float $width = 980, float $plotHeight = 230, float $threshold = 80): ?array
    {
        /** @var list<array{key: string, label: string, value: int|float, share: float, cumulative: float, in_group: bool}> $items */
        $items = array_values((array) ($pareto['items'] ?? []));

        if (($pareto['no_base'] ?? false) === true || $items === []) {
            return null;
        }

        $count = count($items);
        $short = fn (string $label): string => mb_strlen($label) > 18 ? mb_substr($label, 0, 17).'…' : $label;
        $longest = max(array_map(fn (array $item): int => mb_strlen($short((string) $item['label'])), $items));
        $pad = ['top' => 40.0, 'right' => 64.0, 'left' => 64.0];
        $band = ($width - $pad['left'] - $pad['right']) / max(1, $count);
        $rotate = $longest * 6.4 + 10 > $band;
        $labelSpace = $rotate ? min(110, $longest * 6.4 * 0.7 + 24) : 30;
        $baseline = $pad['top'] + $plotHeight;
        $height = $baseline + $labelSpace;

        $top = max(1, ...array_map(fn (array $item): float => (float) $item['value'], $items));
        $raw = $top / 4;
        $magnitude = 10 ** floor(log10($raw));
        $nice = 10;

        foreach ([1, 1.5, 2, 2.5, 5, 10] as $factor) {
            if ($factor * $magnitude >= $raw) {
                $nice = $factor;
                break;
            }
        }

        $step = $nice * $magnitude;
        $leftMax = $step * 4;
        $yLeft = fn (float $amount): float => $baseline - ($amount / $leftMax) * $plotHeight;
        $yRight = fn (float $percent): float => $baseline - (min(100, $percent) / 100) * $plotHeight;
        $cx = fn (int $index): float => $pad['left'] + $band * $index + $band / 2;
        $barWidth = min(64, $band * 0.62);

        $bars = [];
        $points = [];

        foreach ($items as $index => $item) {
            $value = (float) $item['value'];
            $y = $yLeft($value);
            $bars[] = [
                'x' => round($cx($index) - $barWidth / 2, 2),
                'y' => round($y, 2),
                'width' => round($barWidth, 2),
                'height' => round(max($value > 0 ? 2 : 0, $baseline - $y), 2),
                'in_group' => (bool) $item['in_group'],
                'label' => $short((string) $item['label']),
                'cx' => round($cx($index), 2),
            ];
            $points[] = ['x' => round($cx($index), 2), 'y' => round($yRight((float) $item['cumulative']), 2)];
        }

        $groupCount = count(array_filter($items, fn (array $item): bool => (bool) $item['in_group']));
        $cutPosition = is_int($pareto['cut_position'] ?? null) ? $pareto['cut_position'] : null;
        $cut = null;

        if ($cutPosition !== null && isset($items[$cutPosition - 1])) {
            $cutItem = $items[$cutPosition - 1];
            $text = self::pct((float) $cutItem['cumulative']);
            $cut = [
                'x' => round($cx($cutPosition - 1), 2),
                'y' => round($yRight((float) $cutItem['cumulative']), 2),
                'text' => $text,
                'box_width' => round(mb_strlen($text) * 7.6 + 14, 2),
            ];
        }

        $last = $items[$count - 1];

        return [
            'width' => $width,
            'height' => round($height, 2),
            'pad' => $pad,
            'plot_height' => $plotHeight,
            'baseline' => round($baseline, 2),
            'band' => round($band, 2),
            'rotate' => $rotate,
            'group_band' => $groupCount === 0 ? null : ['x' => $pad['left'], 'width' => round($band * $groupCount, 2)],
            'left_ticks' => array_map(fn (int $i): array => ['y' => round($yLeft($i * $step), 2), 'label' => self::compact($i * $step), 'zero' => $i === 0], [0, 1, 2, 3, 4]),
            'right_ticks' => array_map(fn (int $tick): array => ['y' => round($yRight($tick), 2), 'label' => $tick.'%', 'threshold' => $tick == $threshold], [0, 20, 40, 60, 80, 100]),
            'threshold_y' => round($yRight($threshold), 2),
            'bars' => $bars,
            'points' => $points,
            'line' => $count > 1 ? implode(' ', array_map(fn (array $point, int $index): string => ($index === 0 ? 'M' : 'L').$point['x'].','.$point['y'], $points, array_keys($points))) : null,
            'cut' => $cut,
            'last_label' => $count > 1 && $cutPosition !== $count
                ? ['x' => end($points)['x'], 'y' => round(end($points)['y'] + 18, 2), 'text' => self::pct((float) $last['cumulative'])]
                : null,
        ];
    }

    /**
     * «88.89%» (up to two decimals), as the chart of the board writes it.
     */
    public static function pct(float $value): string
    {
        $text = number_format($value, 2, '.', ',');

        return rtrim(rtrim($text, '0'), '.').'%';
    }

    private static function compact(float $value): string
    {
        if ($value >= 1000) {
            $text = number_format($value / 1000, 1, '.', '');

            return rtrim(rtrim($text, '0'), '.').' mil';
        }

        $text = number_format($value, 1, '.', '');

        return rtrim(rtrim($text, '0'), '.');
    }
}
