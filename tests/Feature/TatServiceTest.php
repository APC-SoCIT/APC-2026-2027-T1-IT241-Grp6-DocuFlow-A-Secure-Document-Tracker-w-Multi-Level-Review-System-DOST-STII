<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Holiday;
use App\Models\Setting;
use App\Services\TatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * TAT in working days: counted from the working day after the document
 * reaches the reviewer, Monday to Thursday by default, never on a holiday,
 * special non-working day or work suspension.
 */
class TatServiceTest extends TestCase
{
    use RefreshDatabase;

    private function manila(string $dateTime): Carbon
    {
        return Carbon::parse($dateTime, 'Asia/Manila');
    }

    private function between(string $assigned, string $until): int
    {
        return app(TatService::class)->workingDaysBetween($this->manila($assigned), $this->manila($until));
    }

    public function test_assigned_on_a_thursday_friday_to_sunday_dont_count_and_monday_is_day_1(): void
    {
        // Thursday 8 October 2026.
        $this->assertSame(0, $this->between('2026-10-08 09:00', '2026-10-08 17:00'), 'the day it arrives never counts');
        $this->assertSame(0, $this->between('2026-10-08 09:00', '2026-10-09 17:00'), 'Friday');
        $this->assertSame(0, $this->between('2026-10-08 09:00', '2026-10-11 17:00'), 'Sunday');
        $this->assertSame(1, $this->between('2026-10-08 09:00', '2026-10-12 09:00'), 'Monday is day 1');
        $this->assertSame(4, $this->between('2026-10-08 09:00', '2026-10-15 09:00'), 'Monday to Thursday');
    }

    public function test_holidays_special_days_and_work_suspensions_are_skipped(): void
    {
        Holiday::create(['date' => '2026-11-30', 'name' => 'Bonifacio Day', 'type' => Holiday::TYPE_HOLIDAY]);
        Holiday::create(['date' => '2026-12-08', 'name' => 'Immaculate Conception', 'type' => Holiday::TYPE_SPECIAL_NON_WORKING]);
        Holiday::create(['date' => '2026-12-02', 'name' => 'Typhoon (half day)', 'type' => Holiday::TYPE_WORK_SUSPENSION]);

        // Assigned Wednesday 25 November: Thu 26 = 1, Mon 30 is a holiday, Tue 1 = 2,
        // Wed 2 is suspended (half a day counts as a whole day), Thu 3 = 3.
        $this->assertSame(1, $this->between('2026-11-25 10:00', '2026-11-30 10:00'));
        $this->assertSame(2, $this->between('2026-11-25 10:00', '2026-12-01 10:00'));
        $this->assertSame(2, $this->between('2026-11-25 10:00', '2026-12-02 10:00'));
        $this->assertSame(3, $this->between('2026-11-25 10:00', '2026-12-03 10:00'));
        // Mon 7 = 4, Tue 8 is a special non-working day, Wed 9 = 5.
        $this->assertSame(5, $this->between('2026-11-25 10:00', '2026-12-09 10:00'));

        $tat = app(TatService::class);
        $this->assertFalse($tat->isWorkingDay($this->manila('2026-11-30')));
        $this->assertFalse($tat->isWorkingDay($this->manila('2026-12-02')));
        $this->assertFalse($tat->isWorkingDay($this->manila('2026-12-04')), 'a Friday');
        $this->assertTrue($tat->isWorkingDay($this->manila('2026-12-03')));
    }

    public function test_days_follow_philippine_time(): void
    {
        // 11:30 PM Wednesday in Manila is still Wednesday there (15:30 UTC).
        $assigned = Carbon::parse('2026-10-07 15:30', 'UTC');
        $tat = app(TatService::class);

        $this->assertSame(0, $tat->workingDaysBetween($assigned, $this->manila('2026-10-07 23:59')));
        $this->assertSame(1, $tat->workingDaysBetween($assigned, $this->manila('2026-10-08 00:30')), 'Thursday in Manila');
    }

    public function test_the_working_days_come_from_the_settings(): void
    {
        $this->assertSame([1, 2, 3, 4], Setting::get(Setting::WORKING_DAYS), 'seeded by the migration');

        Setting::put(Setting::WORKING_DAYS, [1, 2, 3, 4, 5]);

        // Friday now counts.
        $this->assertSame(1, $this->between('2026-10-08 09:00', '2026-10-09 17:00'));
    }

    public function test_overdue_after_more_than_5_working_days(): void
    {
        $tat = app(TatService::class);
        $document = new Document(['assigned_at' => $this->manila('2026-10-05 10:00')]); // a Monday

        $this->travelTo($this->manila('2026-10-13 10:00')); // working day 5
        $this->assertSame(5, $tat->currentTat($document));
        $this->assertFalse($tat->isOverdue($document));

        $this->travelTo($this->manila('2026-10-14 10:00')); // working day 6
        $this->assertTrue($tat->isOverdue($document));
    }
}
