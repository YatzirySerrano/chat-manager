<?php

namespace App\Support\Sheets;

use DateTimeInterface;

/**
 * The week number of the team's calendar («SEM.» in the sheet of requests),
 * not ISO 8601:
 *
 * - week 1 always starts on January 1st and ends on the first Sunday of the
 *   year (January 1st alone when it is a Sunday);
 * - from week 2 on, weeks run Monday to Sunday;
 * - the last week ends on December 31st whatever day it is, so no week holds
 *   dates of another year and the count restarts every January 1st.
 *
 * 2026: week 1 = 01–04/01, week 2 = 05–11/01, week 45 = 02–08/11,
 * week 53 = 28–31/12. Pure: the caller passes the date already in the
 * team's time zone (America/Mexico_City).
 */
final class RequestWeek
{
    public static function of(DateTimeInterface $date): int
    {
        $year = (int) $date->format('Y');
        $dayOfYear = (int) $date->format('z');

        // ISO day of January 1st (1 = Monday … 7 = Sunday): days until its first Sunday.
        $janFirst = (int) date('N', mktime(0, 0, 0, 1, 1, $year));
        $firstSunday = 7 - $janFirst;

        if ($dayOfYear <= $firstSunday) {
            return 1;
        }

        return 2 + intdiv($dayOfYear - $firstSunday - 1, 7);
    }
}
