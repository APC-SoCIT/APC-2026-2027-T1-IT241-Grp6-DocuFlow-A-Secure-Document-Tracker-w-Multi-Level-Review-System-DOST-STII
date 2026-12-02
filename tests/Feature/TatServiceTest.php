<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Models\ReviewAssignment;
use App\Models\WorkingDaySetting;
use App\Services\TatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * TAT in working days: counted from the day after the document reaches the
 * reviewer, on the working days of the setting that applies to each date
 * (Monday to Thursday, seeded), never on a holiday, special non-working day
 * or work suspension.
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

    private function holiday(string $date, string $name, string $type): void
    {
        Holiday::create(['holiday_date' => $date, 'name' => $name, 'type' => $type, 'source' => Holiday::SOURCE_ADDED]);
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
        $this->holiday('2026-11-30', 'Bonifacio Day', Holiday::TYPE_HOLIDAY);
        $this->holiday('2026-12-08', 'Immaculate Conception', Holiday::TYPE_SPECIAL_NON_WORKING);
        $this->holiday('2026-12-02', 'Typhoon (half day)', Holiday::TYPE_WORK_SUSPENSION);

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

    public function test_each_date_uses_the_working_days_that_apply_on_it(): void
    {
        $this->assertSame(['monday', 'tuesday', 'wednesday', 'thursday'], app(TatService::class)->currentWorkingDays(), 'seeded');

        // From Monday 12 October, Friday counts too.
        WorkingDaySetting::create(['effective_from' => '2026-10-12', 'friday' => true, 'changed_at' => now()]);

        // Friday 9 October is before the change; Friday 16 October is after it.
        $this->assertSame(0, $this->between('2026-10-08 09:00', '2026-10-09 17:00'));
        $this->assertSame(5, $this->between('2026-10-11 09:00', '2026-10-16 17:00'), 'Monday to Friday');
    }

    public function test_two_changes_on_the_same_day_the_later_one_applies(): void
    {
        WorkingDaySetting::create(['effective_from' => '2026-10-12', 'friday' => true, 'changed_at' => now()]);
        WorkingDaySetting::create(['effective_from' => '2026-10-12', 'monday' => false, 'changed_at' => now()]);

        // The later row: Tuesday to Thursday, no Friday.
        $this->assertSame(3, $this->between('2026-10-11 09:00', '2026-10-16 17:00'));
    }

    public function test_an_ended_assignment_keeps_its_saved_tat_and_an_open_one_counts_up_to_now(): void
    {
        $tat = app(TatService::class);
        $open = new ReviewAssignment(['assigned_at' => $this->manila('2026-10-05 10:00')]); // a Monday

        $this->travelTo($this->manila('2026-10-13 10:00')); // working day 5
        $this->assertSame(5, $tat->tatFor($open));
        $this->assertFalse($tat->isOverdueAssignment($open));

        $this->travelTo($this->manila('2026-10-14 10:00')); // working day 6
        $this->assertTrue($tat->isOverdueAssignment($open), 'overdue after more than 5 working days');

        $ended = new ReviewAssignment([
            'assigned_at' => $this->manila('2026-10-05 10:00'),
            'ended_at' => $this->manila('2026-10-06 10:00'),
            'tat_working_days' => 1,
        ]);
        // A holiday added later doesn't change the saved number.
        $this->holiday('2026-10-06', 'Added later', Holiday::TYPE_WORK_SUSPENSION);
        $tat->flush();
        $this->assertSame(1, $tat->tatFor($ended));
        $this->assertFalse($tat->isOverdueAssignment($ended));
    }
}
