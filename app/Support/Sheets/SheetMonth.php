<?php

namespace App\Support\Sheets;

use DateTimeInterface;
use Illuminate\Support\Str;

/**
 * The monthly tab of the sheet of requests: «DICIEMBRE 2026», «ENERO 2027»…
 * An existing tab is recognized however it was typed by hand («Diciembre
 * 2026.», «DICIEMBRE  2026 »): case, accents, extra spaces and a trailing
 * dot do not matter. Pure.
 */
final class SheetMonth
{
    private const MONTHS = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

    /** «DICIEMBRE 2026» for a date already in the team's time zone. */
    public static function title(DateTimeInterface $date): string
    {
        return self::MONTHS[(int) $date->format('n') - 1].' '.$date->format('Y');
    }

    /** A tab title compared loosely («Diciembre 2026.» → «DICIEMBRE 2026»). */
    public static function normalize(string $title): string
    {
        $plain = Str::upper(Str::ascii(trim($title)));
        $plain = (string) preg_replace('/\s+/', ' ', $plain);

        return rtrim($plain, '. ');
    }

    /**
     * The title of the existing tab that is that month, or null.
     *
     * @param  list<string>  $titles
     */
    public static function find(array $titles, string $wanted): ?string
    {
        $key = self::normalize($wanted);

        foreach ($titles as $title) {
            if (self::normalize($title) === $key) {
                return $title;
            }
        }

        return null;
    }
}
