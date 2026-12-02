<?php

namespace Database\Seeders;

use App\Models\WorkingDaySetting;
use Illuminate\Database\Seeder;

class WorkingDaySettingSeeder extends Seeder
{
    /**
     * Monday to Thursday, from January 1, 2026.
     */
    public function run(): void
    {
        WorkingDaySetting::firstOrCreate(['effective_from' => '2026-01-01'], [
            'monday' => true,
            'tuesday' => true,
            'wednesday' => true,
            'thursday' => true,
            'friday' => false,
            'saturday' => false,
            'sunday' => false,
        ]);
    }
}
