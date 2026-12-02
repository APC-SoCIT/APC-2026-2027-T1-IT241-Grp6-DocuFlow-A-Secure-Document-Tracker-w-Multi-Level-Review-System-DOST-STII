<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Holiday;
use App\Models\ReviewAssignment;
use App\Models\WorkingDaySetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Turnaround time (TAT) in working days, Philippine time. Counting starts the
 * day after the document reaches the reviewer and runs up to and including
 * today (or the day the assignment ended). A day counts when its weekday is
 * a working day in the working-day setting that applies to it, and it is not
 * in the Holiday Calendar.
 */
class TatService
{
    public const TIMEZONE = 'Asia/Manila';

    /**
     * Held for more than this many working days = overdue.
     */
    public const OVERDUE_AFTER_DAYS = 5;

    /** @var Collection<int, WorkingDaySetting>|null Newest first. */
    private ?Collection $settings = null;

    /** @var array<string, true>|null Holiday dates ('Y-m-d'). */
    private ?array $holidays = null;

    /**
     * Forget the cached working days and holidays (after they change).
     */
    public function flush(): void
    {
        $this->settings = null;
        $this->holidays = null;
    }

    /**
     * An assignment's TAT: the saved number once it ended, otherwise the
     * running count up to now (or $at).
     */
    public function tatFor(ReviewAssignment $assignment, ?Carbon $at = null): int
    {
        if ($assignment->ended_at !== null && $assignment->tat_working_days !== null) {
            return $assignment->tat_working_days;
        }

        return $this->workingDaysBetween($assignment->assigned_at, $assignment->ended_at ?? $at ?? now());
    }

    /**
     * TAT to show for a document: the running count while a reviewer holds
     * it, otherwise the last reviewer's final TAT. Null before any decision,
     * and while it is Cancelled by Source.
     */
    public function currentTat(Document $document): ?int
    {
        if ($open = $document->openAssignment) {
            return $this->tatFor($open);
        }
        if ($document->status === Document::STATUS_CANCELLED) {
            return null;
        }

        return ReviewAssignment::query()
            ->whereIn('document_version_id', $document->versions()->select('id'))
            ->where('end_reason', ReviewAssignment::END_DECIDED)
            ->latest('ended_at')
            ->latest('id')
            ->value('tat_working_days');
    }

    /**
     * Pending with one reviewer for more than 5 working days.
     */
    public function isOverdueAssignment(ReviewAssignment $assignment, ?Carbon $at = null): bool
    {
        return $assignment->ended_at === null && $this->tatFor($assignment, $at) > self::OVERDUE_AFTER_DAYS;
    }

    /**
     * Average TAT of decided assignments, to one decimal; null when there are none.
     */
    public function averageTat(Builder $assignments): ?float
    {
        $average = $assignments->clone()
            ->where('end_reason', ReviewAssignment::END_DECIDED)
            ->whereNotNull('tat_working_days')
            ->avg('tat_working_days');

        return $average === null ? null : round((float) $average, 1);
    }

    /**
     * Working days from the day after $from up to and including the day of
     * $until (Philippine dates). The day it arrives never counts.
     */
    public function workingDaysBetween(Carbon $from, Carbon $until): int
    {
        $day = $from->copy()->setTimezone(self::TIMEZONE)->startOfDay()->addDay();
        $last = $until->copy()->setTimezone(self::TIMEZONE)->startOfDay();

        $count = 0;
        for (; $day->lte($last); $day->addDay()) {
            if ($this->isWorkingDay($day)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * A day whose weekday is a working day in the setting that applies to
     * it, and that isn't a holiday, special non-working day or work suspension.
     */
    public function isWorkingDay(Carbon $date): bool
    {
        $local = $date->copy()->setTimezone(self::TIMEZONE);
        $setting = $this->settingFor($local->toDateString());

        return $setting !== null
            && (bool) $setting->{strtolower($local->englishDayOfWeek)}
            && ! isset($this->holidays()[$local->toDateString()]);
    }

    /**
     * The working days that apply on a date: the latest row with
     * effective_from on or before it (the highest id when several start the
     * same day). Before the first row, the first row applies.
     */
    public function settingFor(string $date): ?WorkingDaySetting
    {
        $settings = $this->settings();

        return $settings->first(fn (WorkingDaySetting $s) => substr((string) $s->effective_from, 0, 10) <= $date)
            ?? $settings->last();
    }

    /**
     * The working days that apply today, e.g. ['monday', 'tuesday', ...].
     *
     * @return list<string>
     */
    public function currentWorkingDays(): array
    {
        $setting = $this->settingFor(now(self::TIMEZONE)->toDateString());

        return array_values(array_filter(WorkingDaySetting::DAYS, fn (string $day) => (bool) $setting?->{$day}));
    }

    /**
     * @return Collection<int, WorkingDaySetting>
     */
    private function settings(): Collection
    {
        return $this->settings ??= WorkingDaySetting::orderByDesc('effective_from')->orderByDesc('id')->get();
    }

    /**
     * @return array<string, true>
     */
    private function holidays(): array
    {
        return $this->holidays ??= Holiday::pluck('holiday_date')
            ->mapWithKeys(fn ($date) => [substr((string) $date, 0, 10) => true])
            ->all();
    }
}
