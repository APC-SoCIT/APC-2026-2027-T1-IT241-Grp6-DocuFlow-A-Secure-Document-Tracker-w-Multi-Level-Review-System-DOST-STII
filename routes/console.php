<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Overdue review reminders, every morning (they only go out on working days).
// Needs `php artisan schedule:run` every minute, or run the command by hand.
Schedule::command('docuflow:overdue-reminders')
    ->dailyAt('08:00')
    ->timezone('Asia/Manila');

// The next year's fixed-date regular holidays, every December 1.
Schedule::command('docuflow:preload-holidays')
    ->yearlyOn(12, 1, '01:00')
    ->timezone('Asia/Manila');
