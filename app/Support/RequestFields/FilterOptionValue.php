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
 * Products are special (productKey/productLabel): their codes are short
 * («S12», «S6», «PG») so the three-letter rule would drop them, and field
 * managers often append the disbursement day to the product («S12 JUEVES»,
 * «S12 VIERNES»), which would split one product into one option per day. For
 * the product field the trailing weekday is removed and a code with a letter
 * and at least two alphanumerics counts as an option.
 *
 * Pure functions: no database, no container.
 */
final class FilterOptionValue
{
    /** Letters a value needs to be an option. */
    private const MIN_LETTERS = 3;

    /** Letters-or-digits a product code needs to be an option («S12», «PG»). */
    private const PRODUCT_MIN_ALNUM = 2;

    /**
     * Weekdays (and the short forms people write) a product value may end
     * with, the day the loan was disbursed: dropped so «S12 JUEVES» and
     * «S12 VIERNES» are the same product «S12». Compared accentless.
     *
     * @var list<string>
     */
    private const WEEKDAYS = [
        'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado', 'domingo',
        'lun', 'mar', 'mie', 'jue', 'vie', 'sab', 'dom',
    ];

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

    /**
     * The key of a product value: the trailing weekday removed, then uppercase
     * accentless. Null for noise: a value with no letter or fewer than two
     * alphanumerics («30», «0», «x»).
     */
    public static function productKey(string $value): ?string
    {
        $clean = self::withoutTrailingWeekday($value);

        if ($clean === '' || preg_match('/\p{L}/u', $clean) !== 1 || preg_match_all('/[\p{L}\p{N}]/u', $clean) < self::PRODUCT_MIN_ALNUM) {
            return null;
        }

        return mb_strtoupper(Str::ascii($clean));
    }

    /**
     * How a product is shown: the trailing weekday removed, accents kept,
     * uppercase.
     */
    public static function productLabel(string $value): string
    {
        return mb_strtoupper(self::withoutTrailingWeekday($value));
    }

    /**
     * The value without the weekday words it ends with («S12 JUEVES» → «S12»),
     * cleaned. The only word is never dropped (a value that is just a weekday
     * stays as is).
     */
    public static function withoutTrailingWeekday(string $value): string
    {
        $clean = self::clean($value);

        if ($clean === '') {
            return '';
        }

        // The disbursement date typed after it: «S12. 07-12-2026» => «S12».
        $clean = self::clean((string) preg_replace('/[\s.,]*\d{1,2}[-\/]\d{1,2}[-\/]\d{2,4}$/u', '', $clean));

        if ($clean === '') {
            return '';
        }

        $words = explode(' ', $clean);

        while (count($words) > 1 && in_array(Str::ascii(mb_strtolower(end($words))), self::WEEKDAYS, true)) {
            array_pop($words);
        }

        return implode(' ', $words);
    }

    private static function clean(string $value): string
    {
        $value = str_replace(['*', '_', '~', '`'], ' ', $value);
        $value = (string) preg_replace('/\s+/u', ' ', $value);

        return trim((string) preg_replace('/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u', '', $value));
    }
}
