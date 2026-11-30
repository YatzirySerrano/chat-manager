<?php

namespace App\Reports\ControlDesk;

use App\Services\ControlDesk\Metric;
use Carbon\CarbonImmutable;

/**
 * Presentation of the Mesa de Control figures in the PDF, the same as the
 * boards (resources/js/components/control-desk/format.ts, es-MX): the
 * server keeps full precision and only rounds here. A missing figure reads
 * «No aplica» (zero denominator) or «No disponible» (missing data), never 0.
 *
 * @phpstan-import-type MetricArray from Metric
 */
final class ControlDeskFormat
{
    public static function count(int|float|null $value): string
    {
        return number_format((float) ($value ?? 0), 0, '.', ',');
    }

    /**
     * «98.99 %»: up to two decimals, no trailing zeros.
     */
    public static function percent(float|int $value): string
    {
        return self::upToTwo($value).' %';
    }

    /**
     * «$719,200» (whole pesos unless there are cents).
     */
    public static function currency(float|int $value): string
    {
        $cents = abs($value - round($value)) >= 0.005;

        return ($value < 0 ? '−' : '').'$'.number_format(abs((float) $value), $cents ? 2 : 0, '.', ',');
    }

    public static function currencyCents(float|int $value): string
    {
        return ($value < 0 ? '−' : '').'$'.number_format(abs((float) $value), 2, '.', ',');
    }

    public static function decimal(float|int $value): string
    {
        return number_format((float) $value, 2, '.', ',');
    }

    public static function minutes(float|int $value): string
    {
        return self::decimal($value).' min';
    }

    public static function hours(float|int $value): string
    {
        return self::upToTwo($value).' h';
    }

    /**
     * Signed gap: «+3», «−1», «0».
     */
    public static function signed(int|float|null $value): string
    {
        if ($value === null) {
            return 'No aplica';
        }

        return match (true) {
            $value > 0 => '+'.self::count($value),
            $value < 0 => '−'.self::count(abs($value)),
            default => '0',
        };
    }

    public static function reason(?string $reason): string
    {
        return $reason === Metric::NOT_APPLICABLE ? 'No aplica' : 'No disponible';
    }

    /**
     * A metric as text: its formatted value or the reason it is missing.
     *
     * @param  MetricArray|array<string, mixed>|null  $metric
     */
    public static function metric(?array $metric, string $format): string
    {
        $value = $metric['value'] ?? null;

        if (! is_int($value) && ! is_float($value)) {
            return self::reason(is_string($metric['reason'] ?? null) ? $metric['reason'] : null);
        }

        return match ($format) {
            'percent' => self::percent($value),
            'decimal' => self::decimal($value),
            'minutes' => self::minutes($value),
            'hours' => self::hours($value),
            'currency' => self::currency($value),
            'currencyCents' => self::currencyCents($value),
            default => self::count($value),
        };
    }

    /**
     * Whether a metric carries a value (and not a reason).
     *
     * @param  array<string, mixed>|null  $metric
     */
    public static function has(?array $metric): bool
    {
        return is_int($metric['value'] ?? null) || is_float($metric['value'] ?? null);
    }

    /**
     * Compliance tone of the requirement: ≥ 100 green, 90–99.99 amber,
     * < 90 red, missing muted.
     *
     * @param  array<string, mixed>|null  $metric
     */
    public static function tone(?array $metric): string
    {
        if (! self::has($metric)) {
            return 'muted';
        }

        $value = (float) $metric['value'];

        return $value >= 100 ? 'success' : ($value >= 90 ? 'warning' : 'destructive');
    }

    /**
     * «24 nov 2026» from a YYYY-MM-DD date.
     */
    public static function shortDate(?string $date): string
    {
        if ($date === null || $date === '') {
            return '—';
        }

        $months = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        $day = CarbonImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));

        return $day instanceof CarbonImmutable ? $day->day.' '.$months[$day->month - 1].' '.$day->year : $date;
    }

    private static function upToTwo(float|int $value): string
    {
        $text = number_format((float) $value, 2, '.', ',');

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
