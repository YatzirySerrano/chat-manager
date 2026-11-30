<?php

namespace App\Services\ControlDesk;

/**
 * A figure of Mesa de Control: a value with full precision, or null with
 * its reason — «No aplica» (`not_applicable`, the denominator is zero) or
 * «No disponible» (`not_available`, the data is missing). Never a fake zero.
 *
 * @phpstan-type MetricArray array{value: float|int|null, reason: 'not_applicable'|'not_available'|null}
 */
final class Metric
{
    public const NOT_APPLICABLE = 'not_applicable';

    public const NOT_AVAILABLE = 'not_available';

    /**
     * @return MetricArray
     */
    public static function value(int|float $value): array
    {
        return ['value' => $value, 'reason' => null];
    }

    /**
     * @return MetricArray
     */
    public static function notApplicable(): array
    {
        return ['value' => null, 'reason' => self::NOT_APPLICABLE];
    }

    /**
     * @return MetricArray
     */
    public static function notAvailable(): array
    {
        return ['value' => null, 'reason' => self::NOT_AVAILABLE];
    }

    /**
     * numerator ÷ denominator × scale; «No aplica» on a zero denominator and
     * «No disponible» when either side is missing.
     *
     * @return MetricArray
     */
    public static function ratio(int|float|null $numerator, int|float|null $denominator, int|float $scale = 1): array
    {
        if ($numerator === null || $denominator === null) {
            return self::notAvailable();
        }

        if ($denominator == 0) {
            return self::notApplicable();
        }

        return self::value($numerator / $denominator * $scale);
    }

    /**
     * The value of another metric divided again (e.g. processed ÷ hours,
     * where hours may themselves be missing).
     *
     * @param  MetricArray  $denominator
     * @return MetricArray
     */
    public static function over(int|float|null $numerator, array $denominator, int|float $scale = 1): array
    {
        if ($denominator['value'] === null) {
            return ['value' => null, 'reason' => $denominator['reason'] ?? self::NOT_AVAILABLE];
        }

        return self::ratio($numerator, $denominator['value'], $scale);
    }
}
