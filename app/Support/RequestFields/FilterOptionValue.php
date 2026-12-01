<?php

namespace App\Support\RequestFields;

use Illuminate\Support\Str;

/**
 * A value typed by a field manager (sucursal, producto, tipo) as an option
 * of a filter. Field managers write freely, so «Grupal», «GRUPAL.», « grupal »
 * and «Grúpal» are one option, and noise like «0», «o0», «30!» or «sl2» is
 * not an option at all.
 *
 * - key(): what makes two spellings the same option: WhatsApp markers
 *   dropped, spaces collapsed, accents stripped, uppercase, leading and
 *   trailing punctuation removed. Null when the value is noise: fewer than
 *   three letters (pure numbers, punctuation, stray keystrokes).
 * - label(): how a spelling is shown: the same cleaning, accents kept,
 *   uppercase.
 *
 * Pure functions: no database, no container.
 */
final class FilterOptionValue
{
    /** Letters a value needs to be an option. */
    private const MIN_LETTERS = 3;

    public static function key(string $value): ?string
    {
        $clean = self::clean($value);

        if ($clean === '' || preg_match_all('/\p{L}/u', $clean) < self::MIN_LETTERS) {
            return null;
        }

        return mb_strtoupper(Str::ascii($clean));
    }

    public static function label(string $value): string
    {
        return mb_strtoupper(self::clean($value));
    }

    private static function clean(string $value): string
    {
        $value = str_replace(['*', '_', '~', '`'], ' ', $value);
        $value = (string) preg_replace('/\s+/u', ' ', $value);

        return trim((string) preg_replace('/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u', '', $value));
    }
}
