<?php

namespace App\Console\Commands;

use App\Services\HolidayService;
use Illuminate\Console\Command;

/**
 * Adds the fixed-date regular holidays of a year (next year by default) to
 * the Holiday Calendar. Runs every December 1 (see routes/console.php).
 * Dates that already have an entry are skipped, so it is safe to run again.
 */
class PreloadHolidays extends Command
{
    protected $signature = 'docuflow:preload-holidays {year? : The year, next year by default}';

    protected $description = 'Add the fixed-date regular holidays of a year to the Holiday Calendar';

    public function handle(HolidayService $holidays): int
    {
        $year = (int) ($this->argument('year') ?? now('Asia/Manila')->addYear()->year);
        if ($year < 2000 || $year > 2100) {
            $this->error('Give a year between 2000 and 2100.');

            return self::INVALID;
        }

        $added = $holidays->preload($year);
        $this->info("Added {$added} ".($added === 1 ? 'holiday' : 'holidays')." for {$year}.");

        return self::SUCCESS;
    }
}
