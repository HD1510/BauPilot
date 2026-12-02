<?php

namespace App\Support\WorkTime;

use Carbon\CarbonImmutable;

/**
 * Gesetzliche Feiertage in Österreich — feste Tage und die
 * beweglichen rund um Ostern.
 */
final class AustrianHolidays
{
    private const FIXED = [
        '01-01' => 'Neujahr',
        '01-06' => 'Heilige Drei Könige',
        '05-01' => 'Staatsfeiertag',
        '08-15' => 'Mariä Himmelfahrt',
        '10-26' => 'Nationalfeiertag',
        '11-01' => 'Allerheiligen',
        '12-08' => 'Mariä Empfängnis',
        '12-25' => 'Christtag',
        '12-26' => 'Stefanitag',
    ];

    /** Tage nach dem Ostersonntag */
    private const MOVABLE = [
        1 => 'Ostermontag',
        39 => 'Christi Himmelfahrt',
        50 => 'Pfingstmontag',
        60 => 'Fronleichnam',
    ];

    /**
     * Name des Feiertags oder null.
     */
    public static function name(CarbonImmutable $date): ?string
    {
        return self::forYear($date->year)[$date->toDateString()] ?? null;
    }

    /**
     * @return array<string, string> Datum (Y-m-d) => Name
     */
    public static function forYear(int $year): array
    {
        $holidays = [];

        foreach (self::FIXED as $monthDay => $name) {
            $holidays["{$year}-{$monthDay}"] = $name;
        }

        $easter = self::easterSunday($year);

        foreach (self::MOVABLE as $offset => $name) {
            $holidays[$easter->addDays($offset)->toDateString()] = $name;
        }

        ksort($holidays);

        return $holidays;
    }

    /**
     * Ostersonntag nach der gregorianischen Osterformel.
     */
    public static function easterSunday(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = ($h + $l - 7 * $m + 114) % 31 + 1;

        return CarbonImmutable::create($year, $month, $day)->startOfDay();
    }
}
