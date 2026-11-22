<?php

namespace Database\Seeders;

use App\Models\Holiday;
use Illuminate\Database\Seeder;

/**
 * 2026 Philippine regular holidays and special non-working days, plus one
 * demo work suspension. They don't count toward TAT. Safe to run again.
 *
 * Eid'l Fitr and Eid'l Adha are proclaimed separately each year; add them
 * once their dates are announced.
 */
class HolidaySeeder extends Seeder
{
    private const DAYS = [
        // Regular holidays
        ['2026-01-01', "New Year's Day", Holiday::TYPE_HOLIDAY],
        ['2026-04-02', 'Maundy Thursday', Holiday::TYPE_HOLIDAY],
        ['2026-04-03', 'Good Friday', Holiday::TYPE_HOLIDAY],
        ['2026-04-09', 'Araw ng Kagitingan', Holiday::TYPE_HOLIDAY],
        ['2026-05-01', 'Labor Day', Holiday::TYPE_HOLIDAY],
        ['2026-06-12', 'Independence Day', Holiday::TYPE_HOLIDAY],
        ['2026-08-31', 'National Heroes Day', Holiday::TYPE_HOLIDAY],
        ['2026-11-30', 'Bonifacio Day', Holiday::TYPE_HOLIDAY],
        ['2026-12-25', 'Christmas Day', Holiday::TYPE_HOLIDAY],
        ['2026-12-30', 'Rizal Day', Holiday::TYPE_HOLIDAY],
        // Special non-working days
        ['2026-02-17', 'Chinese New Year', Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-04-04', 'Black Saturday', Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-08-21', 'Ninoy Aquino Day', Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-11-01', "All Saints' Day", Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-11-02', "All Souls' Day", Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-12-08', 'Feast of the Immaculate Conception', Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-12-24', 'Christmas Eve', Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-12-31', 'Last Day of the Year', Holiday::TYPE_SPECIAL_NON_WORKING],
        // Demo: a work suspension (e.g. a typhoon)
        ['2026-11-12', 'Work suspension (demo)', Holiday::TYPE_WORK_SUSPENSION],
    ];

    public function run(): void
    {
        foreach (self::DAYS as [$date, $name, $type]) {
            Holiday::updateOrCreate(['date' => $date], ['name' => $name, 'type' => $type]);
        }
    }
}
