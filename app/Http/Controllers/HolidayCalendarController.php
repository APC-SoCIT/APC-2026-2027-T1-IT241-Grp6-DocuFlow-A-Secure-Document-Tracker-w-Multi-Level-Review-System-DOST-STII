<?php

namespace App\Http\Controllers;

use App\Models\Holiday;
use App\Models\WorkingDaySetting;
use App\Services\HolidayService;
use App\Services\TatService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * UC-03.5: Holiday Calendar and Working Days (Super Admin).
 */
class HolidayCalendarController extends Controller
{
    public function __construct(
        private HolidayService $holidays,
        private TatService $tat,
    ) {}

    /**
     * The current working days, and the selected year's non-working days.
     */
    public function index(Request $request): Response
    {
        $currentYear = (int) now(TatService::TIMEZONE)->year;
        $year = (int) ($request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']])['year'] ?? $currentYear);

        $holidays = Holiday::with('lastChangedBy:id,full_name')
            ->where('holiday_date', '>=', "{$year}-01-01")
            ->where('holiday_date', '<=', "{$year}-12-31")
            ->orderBy('holiday_date')
            ->get();
        $addedBy = $this->holidays->addedBy($holidays);

        // The current year first, then every other year with entries.
        $years = Holiday::pluck('holiday_date')
            ->map(fn ($date) => (int) substr((string) $date, 0, 4))
            ->push($currentYear + 1)
            ->unique()
            ->reject(fn (int $y) => $y === $currentYear)
            ->sortDesc()
            ->prepend($currentYear)
            ->values();

        $workingDays = $this->tat->currentWorkingDays();

        return Inertia::render('Admin/HolidayCalendar', [
            'year' => $year,
            'years' => $years,
            'holidays' => $holidays->map(fn (Holiday $h) => [
                'id' => $h->id,
                'date' => substr((string) $h->holiday_date, 0, 10),
                'name' => $h->name,
                'type' => $h->type,
                'source' => $h->source === Holiday::SOURCE_PRELOADED
                    ? 'Preloaded by the system'
                    : 'Added by '.($addedBy[substr((string) $h->holiday_date, 0, 10)] ?? 'the Super Admin'),
                'last_changed_by' => $h->lastChangedBy?->full_name,
            ]),
            'types' => HolidayService::TYPES,
            'workingDays' => $workingDays,
            'workingDaysLabel' => HolidayService::describeDays($workingDays),
            'tomorrow' => Carbon::parse($this->holidays->tomorrow())->format('F j, Y'),
            'documentsInReview' => $this->holidays->documentsInReview(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validated($request);
        $holiday = $this->holidays->add($request->user(), $validated['holiday_date'], $validated['name'], $validated['type']);

        return $this->back($holiday, "{$holiday->name} was added");
    }

    public function update(Request $request, Holiday $holiday): RedirectResponse
    {
        $validated = $this->validated($request);
        $this->holidays->edit($request->user(), $holiday, $validated['holiday_date'], $validated['name'], $validated['type']);

        return $this->back($holiday, "{$holiday->name} was updated");
    }

    public function destroy(Request $request, Holiday $holiday): RedirectResponse
    {
        $this->holidays->remove($request->user(), $holiday);

        return $this->back($holiday, "{$holiday->name} was removed", 'info');
    }

    /**
     * Working Days: at least one day; they apply from tomorrow.
     */
    public function workingDays(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'days' => ['required', 'array', 'min:1'],
            'days.*' => [Rule::in(WorkingDaySetting::DAYS)],
        ], [
            'days.required' => 'Choose at least one working day.',
            'days.min' => 'Choose at least one working day.',
        ]);

        $setting = $this->holidays->changeWorkingDays($request->user(), $validated['days']);

        return redirect()->route('holiday-calendar.index')->with('success',
            'The working days are now '.HolidayService::describeDays($validated['days']).', from '.Carbon::parse($setting->effective_from)->format('F j, Y'));
    }

    /**
     * @return array{holiday_date: string, name: string, type: string}
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'holiday_date' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(HolidayService::TYPES)],
        ], [
            'holiday_date.required' => 'Choose the date.',
            'name.required' => 'Enter the name.',
            'type.required' => 'Choose the type.',
        ]);
    }

    private function back(Holiday $holiday, string $message, string $type = 'success'): RedirectResponse
    {
        return redirect()->route('holiday-calendar.index', ['year' => substr((string) $holiday->holiday_date, 0, 4)])
            ->with($type, $message);
    }
}
