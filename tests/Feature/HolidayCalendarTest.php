<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Holiday;
use App\Models\User;
use App\Models\WorkingDaySetting;
use App\Services\TatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * UC-03.5: Holiday Calendar and Working Days.
 */
class HolidayCalendarTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $source;

    private User $l1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->admin = User::where('email', 'superadmin@docuflow.test')->firstOrFail();
        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
    }

    private function submit(): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    private function tatOf(Document $document): int
    {
        return app(TatService::class)->currentTat($document->fresh());
    }

    private function add(array $data)
    {
        return $this->actingAs($this->admin)->post(route('holiday-calendar.store'), [
            'holiday_date' => '2027-02-25',
            'name' => 'EDSA Revolution Anniversary',
            'type' => Holiday::TYPE_SPECIAL_NON_WORKING,
            ...$data,
        ]);
    }

    public function test_the_page_shows_the_working_days_and_the_years_days(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 10:00', 'Asia/Manila'));

        $this->actingAs($this->admin)->get(route('holiday-calendar.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/HolidayCalendar')
                ->where('year', 2026)
                ->where('years.0', 2026)
                ->where('workingDaysLabel', 'Monday to Thursday')
                ->where('tomorrow', 'December 3, 2026')
                ->where('holidays.0.date', '2026-01-01')
                ->where('holidays.0.source', 'Preloaded by the system'));

        $this->actingAs($this->admin)->get(route('holiday-calendar.index', ['year' => 2027]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('year', 2027)->has('holidays', 7));
    }

    public function test_adding_a_holiday_inside_an_open_tat_window_lowers_the_tat_by_one(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 10:00', 'Asia/Manila')); // a Monday
        $document = $this->submit();
        $this->travelTo(Carbon::parse('2026-10-08 10:00', 'Asia/Manila')); // Thursday: 3 working days
        $this->assertSame(3, $this->tatOf($document));

        $this->add(['holiday_date' => '2026-10-07', 'name' => 'Typhoon', 'type' => Holiday::TYPE_WORK_SUSPENSION])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Typhoon was added.');

        $this->assertSame(2, $this->tatOf($document));
        $holiday = Holiday::where('holiday_date', '2026-10-07')->sole();
        $this->assertSame([Holiday::SOURCE_ADDED, null, null], [$holiday->source, $holiday->last_changed_by_id, $holiday->updated_at]);
        $this->assertEquals(['holiday_date' => '2026-10-07', 'name' => 'Typhoon', 'type' => Holiday::TYPE_WORK_SUSPENSION], AuditLog::where('action', AuditLog::HOLIDAY_ADDED)->sole()->new_values);

        $this->actingAs($this->admin)->get(route('holiday-calendar.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('holidays', fn ($rows) => collect($rows)->firstWhere('date', '2026-10-07')['source'] === "Added by {$this->admin->full_name}"));
    }

    public function test_a_date_with_an_entry_is_not_added_again(): void
    {
        $this->add(['holiday_date' => '2026-12-25', 'name' => 'Christmas again'])
            ->assertSessionHasErrors(['holiday_date' => '2026-12-25 already has an entry: Christmas Day (Holiday).']);
        $this->add(['type' => 'Fiesta'])->assertSessionHasErrors('type');
        $this->add(['name' => ''])->assertSessionHasErrors(['name' => 'Enter the name.']);
    }

    public function test_edit_and_remove_are_recorded_and_refresh_the_overdue_marks(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 10:00', 'Asia/Manila'));
        $document = $this->submit();
        $this->travelTo(Carbon::parse('2026-10-14 10:00', 'Asia/Manila')); // 6 working days
        $this->artisan('docuflow:overdue-reminders')->assertSuccessful();
        $this->assertTrue($document->fresh()->is_overdue);

        // A holiday inside the window: down to 5, no longer overdue, right away.
        $this->add(['holiday_date' => '2026-10-06', 'name' => 'Holiday'])->assertSessionHasNoErrors();
        $this->assertFalse($document->fresh()->is_overdue);

        $holiday = Holiday::where('holiday_date', '2026-10-06')->sole();
        $this->actingAs($this->admin)->put(route('holiday-calendar.update', $holiday), [
            'holiday_date' => '2026-10-10', 'name' => 'Moved holiday', 'type' => Holiday::TYPE_HOLIDAY,
        ])->assertSessionHasNoErrors();
        $holiday->refresh();
        $this->assertSame([$this->admin->id, '2026-10-10'], [$holiday->last_changed_by_id, $holiday->holiday_date]);
        $this->assertNotNull($holiday->updated_at);
        $this->assertTrue($document->fresh()->is_overdue, 'a Saturday holiday changes nothing: overdue again');
        $edited = AuditLog::where('action', AuditLog::HOLIDAY_EDITED)->sole();
        $this->assertEquals(['holiday_date' => '2026-10-06', 'name' => 'Holiday', 'type' => Holiday::TYPE_SPECIAL_NON_WORKING], $edited->old_values);

        $this->actingAs($this->admin)->get(route('holiday-calendar.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('holidays', fn ($rows) => collect($rows)->firstWhere('date', '2026-10-10')['last_changed_by'] === $this->admin->full_name));

        $this->actingAs($this->admin)->delete(route('holiday-calendar.destroy', $holiday))->assertSessionHas('success', 'Moved holiday was removed.');
        $this->assertNull($holiday->fresh());
        $this->assertSame('Moved holiday', AuditLog::where('action', AuditLog::HOLIDAY_REMOVED)->sole()->old_values['name']);
    }

    public function test_changing_the_working_days_today_changes_no_tat_until_tomorrow(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 10:00', 'Asia/Manila')); // Monday
        $document = $this->submit();
        $this->travelTo(Carbon::parse('2026-10-09 10:00', 'Asia/Manila')); // Friday
        $this->assertSame(3, $this->tatOf($document));

        // Friday counts from tomorrow (Saturday 10 October) on.
        $this->actingAs($this->admin)->post(route('working-days.update'), ['days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'The working days are now Monday to Friday, from October 10, 2026.');

        $this->assertSame(3, $this->tatOf($document), 'today (a Friday) still does not count');
        $setting = WorkingDaySetting::latest('id')->first();
        $this->assertSame(['2026-10-10', $this->admin->id], [$setting->effective_from, $setting->changed_by_id]);
        $this->assertSame(['working_days' => 'Monday to Thursday'], AuditLog::where('action', AuditLog::WORKING_DAYS_CHANGED)->sole()->old_values);

        $this->travelTo(Carbon::parse('2026-10-16 10:00', 'Asia/Manila')); // the next Friday
        $this->assertSame(8, $this->tatOf($document), 'Mon to Thu, then Mon to Fri');
    }

    public function test_two_working_day_changes_on_the_same_day_the_later_one_applies(): void
    {
        $this->travelTo(Carbon::parse('2026-10-09 10:00', 'Asia/Manila'));
        $this->actingAs($this->admin)->post(route('working-days.update'), ['days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']]);
        $this->actingAs($this->admin)->post(route('working-days.update'), ['days' => ['tuesday', 'wednesday']]);

        $this->travelTo(Carbon::parse('2026-10-20 10:00', 'Asia/Manila'));
        $this->assertSame(['tuesday', 'wednesday'], app(TatService::class)->currentWorkingDays());
    }

    public function test_at_least_one_working_day(): void
    {
        $this->actingAs($this->admin)->post(route('working-days.update'), ['days' => []])
            ->assertSessionHasErrors(['days' => 'Choose at least one working day.']);
        $this->actingAs($this->admin)->post(route('working-days.update'), ['days' => ['someday']])->assertSessionHasErrors('days.0');
        $this->assertSame(1, WorkingDaySetting::count());
    }

    public function test_preloading_adds_the_fixed_holidays_and_skips_existing_dates(): void
    {
        $this->artisan('docuflow:preload-holidays', ['year' => 2028])
            ->expectsOutput('Added 7 holidays for 2028.')
            ->assertSuccessful();
        $this->artisan('docuflow:preload-holidays', ['year' => 2028])->expectsOutput('Added 0 holidays for 2028.');
        $this->assertSame(7, Holiday::where('holiday_date', 'like', '2028-%')->where('source', Holiday::SOURCE_PRELOADED)->count());

        $this->travelTo(Carbon::parse('2028-12-01 01:00', 'Asia/Manila'));
        $this->artisan('docuflow:preload-holidays')->expectsOutput('Added 7 holidays for 2029.');
    }
}
