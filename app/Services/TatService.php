<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Holiday;
use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * Turnaround time (TAT) in working days, Philippine time. Counting starts the
 * working day after the document reaches the reviewer. Only working days
 * count: by default Monday to Thursday, and never a holiday, special
 * non-working day or work suspension.
 */
class TatService
{
    private const TIMEZONE = 'Asia/Manila';

    /**
     * Held for more than this many working days = overdue.
     */
    public const OVERDUE_AFTER_DAYS = 5;

    /**
     * ISO day numbers (Monday = 1) when no setting is stored.
     */
    private const DEFAULT_WORKING_DAYS = [1, 2, 3, 4];

    /** @var list<int>|null */
    private ?array $workingDays = null;

    /** @var array<string, true>|null Holiday dates ('Y-m-d'), loaded once. */
    private ?array $holidays = null;

    /**
     * TAT to show for a document: the running count while a reviewer holds
     * it, otherwise the last reviewer's final TAT. Null before any review,
     * and while it is Cancelled by Source (no reviewer holds it).
     */
    public function currentTat(Document $document): ?int
    {
        if ($document->assigned_at !== null) {
            return $this->workingDaysSinceAssignment($document);
        }
        if ($document->status === Document::STATUS_CANCELLED) {
            return null;
        }

        return $document->reviews()->latest('id')->value('tat_days');
    }

    /**
     * Pending with the assigned reviewer for more than 5 working days.
     */
    public function isOverdue(Document $document): bool
    {
        return $document->assigned_at !== null
            && $this->workingDaysSinceAssignment($document) > self::OVERDUE_AFTER_DAYS;
    }

    /**
     * Working days since the current reviewer received the document, up to
     * now (or $at).
     */
    public function workingDaysSinceAssignment(Document $document, ?Carbon $at = null): int
    {
        return $this->workingDaysBetween($document->assigned_at, $at ?? now());
    }

    /**
     * Working days from the day after $assignedAt up to and including the
     * day of $until (Philippine dates). The day it arrives never counts.
     */
    public function workingDaysBetween(Carbon $assignedAt, Carbon $until): int
    {
        $day = $assignedAt->copy()->setTimezone(self::TIMEZONE)->startOfDay()->addDay();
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
     * A working day (Monday to Thursday by default) that isn't a holiday,
     * special non-working day or work suspension.
     */
    public function isWorkingDay(Carbon $date): bool
    {
        $local = $date->copy()->setTimezone(self::TIMEZONE);

        return in_array($local->dayOfWeekIso, $this->workingDays(), true)
            && ! isset($this->holidays()[$local->toDateString()]);
    }

    /**
     * @return list<int>
     */
    private function workingDays(): array
    {
        return $this->workingDays ??= array_map('intval', (array) Setting::get(Setting::WORKING_DAYS, self::DEFAULT_WORKING_DAYS));
    }

    /**
     * @return array<string, true>
     */
    private function holidays(): array
    {
        return $this->holidays ??= Holiday::pluck('date')
            ->mapWithKeys(fn ($date) => [substr((string) $date, 0, 10) => true])
            ->all();
    }
}
