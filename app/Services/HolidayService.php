<?php

namespace App\Services;

use App\Models\Holiday;

/**
 * The Holiday Calendar: the days that don't count toward TAT.
 */
class HolidayService
{
    /**
     * The regular holidays with a fixed date, added by the system every
     * year. Check them against the year's official proclamation. Holidays
     * with changing dates (Holy Week, Eid'l Fitr, Eid'l Adha, National
     * Heroes Day) are added by the Super Admin.
     */
    public const FIXED_REGULAR_HOLIDAYS = [
        '01-01' => "New Year's Day",
        '04-09' => 'Araw ng Kagitingan',
        '05-01' => 'Labor Day',
        '06-12' => 'Independence Day',
        '11-30' => 'Bonifacio Day',
        '12-25' => 'Christmas Day',
        '12-30' => 'Rizal Day',
    ];

    /**
     * Add the year's fixed-date regular holidays, skipping dates that
     * already have an entry.
     *
     * @return int How many were added.
     */
    public function preload(int $year): int
    {
        $added = 0;
        foreach (self::FIXED_REGULAR_HOLIDAYS as $monthDay => $name) {
            $holiday = Holiday::firstOrCreate(['holiday_date' => "{$year}-{$monthDay}"], [
                'name' => $name,
                'type' => Holiday::TYPE_HOLIDAY,
                'source' => Holiday::SOURCE_PRELOADED,
            ]);
            $added += (int) $holiday->wasRecentlyCreated;
        }

        return $added;
    }
}
