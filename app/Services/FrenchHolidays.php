<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The 11 French public holidays, computed for any year (no list to update by hand each year).
 * Alsace-Moselle's two extra days (Good Friday, 26 December) are not included.
 */
class FrenchHolidays
{
    /** Holidays on the same day every year (month-day). */
    private const FIXED = ['01-01', '05-01', '05-08', '07-14', '08-15', '11-01', '11-11', '12-25'];

    public static function includes(CarbonInterface $day): bool
    {
        return in_array($day->toDateString(), self::forYear($day->year), true);
    }

    /** @return list<string> the year's holidays, as Y-m-d */
    public static function forYear(int $year): array
    {
        $easter = self::easterSunday($year);

        return [
            ...array_map(fn (string $monthDay) => $year.'-'.$monthDay, self::FIXED),
            $easter->addDays(1)->toDateString(),  // Easter Monday
            $easter->addDays(39)->toDateString(), // Ascension Day
            $easter->addDays(50)->toDateString(), // Whit Monday
        ];
    }

    /**
     * Easter Sunday in the Gregorian calendar (Meeus / Jones / Butcher algorithm). Plain arithmetic, so it does not
     * need PHP's calendar extension (easter_date), which the server may not have.
     */
    public static function easterSunday(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = ($h + $l - 7 * $m + 114) % 31 + 1;

        return CarbonImmutable::create($year, $month, $day);
    }
}
