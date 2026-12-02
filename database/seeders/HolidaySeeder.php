<?php

namespace Database\Seeders;

use App\Models\Holiday;
use App\Services\HolidayService;
use Illuminate\Database\Seeder;

/**
 * Days that don't count toward TAT. The fixed-date regular holidays of 2026
 * and 2027 are preloaded by the system; the 2026 holidays with changing
 * dates, the special non-working days, and one demo work suspension are
 * added as a Super Admin would. Safe to run again.
 */
class HolidaySeeder extends Seeder
{
    private const ADDED_2026 = [
        ['2026-02-17', 'Chinese New Year', Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-03-20', "Eid'l Fitr", Holiday::TYPE_HOLIDAY],
        ['2026-04-02', 'Maundy Thursday', Holiday::TYPE_HOLIDAY],
        ['2026-04-03', 'Good Friday', Holiday::TYPE_HOLIDAY],
        ['2026-04-04', 'Black Saturday', Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-08-21', 'Ninoy Aquino Day', Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-08-31', 'National Heroes Day', Holiday::TYPE_HOLIDAY],
        ['2026-11-01', "All Saints' Day", Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-11-02', "All Souls' Day", Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-11-12', 'Work suspension (demo)', Holiday::TYPE_WORK_SUSPENSION],
        ['2026-12-08', 'Feast of the Immaculate Conception', Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-12-24', 'Christmas Eve', Holiday::TYPE_SPECIAL_NON_WORKING],
        ['2026-12-31', 'Last Day of the Year', Holiday::TYPE_SPECIAL_NON_WORKING],
    ];

    public function run(HolidayService $holidays): void
    {
        $holidays->preload(2026);
        $holidays->preload(2027);

        foreach (self::ADDED_2026 as [$date, $name, $type]) {
            Holiday::firstOrCreate(['holiday_date' => $date], [
                'name' => $name,
                'type' => $type,
                'source' => Holiday::SOURCE_ADDED,
            ]);
        }
    }
}
