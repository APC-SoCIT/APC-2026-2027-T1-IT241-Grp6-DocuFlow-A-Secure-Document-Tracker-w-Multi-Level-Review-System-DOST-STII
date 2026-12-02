<?php

namespace Database\Seeders;

use App\Models\AiSetting;
use Illuminate\Database\Seeder;

/**
 * The one AI settings row. The AI Assistant starts off.
 */
class AiSettingSeeder extends Seeder
{
    public function run(): void
    {
        if (AiSetting::doesntExist()) {
            AiSetting::create(['is_enabled' => false]);
        }
    }
}
