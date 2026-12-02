<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Holiday;
use App\Models\User;
use App\Models\WorkingDaySetting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * UC-03.5: the Holiday Calendar and the working days, which decide which
 * days count toward TAT. After every change the overdue flags are worked
 * out again; ended assignments keep their saved TAT.
 */
class HolidayService
{
    /**
     * The regular holidays with a fixed date, added by the system every
     * year. Check them against the year's official proclamation. Holidays
     * with changing dates (Holy Week, Eid'l Fitr, Eid'l Adha, National
     * Heroes Day) are added by the Super Admin.
     */
    public const FIXED_REGULAR_HOLIDAYS = [
        '01-01' => "New Year's Day",
        '04-09' => 'Araw ng Kagitingan',
        '05-01' => 'Labor Day',
        '06-12' => 'Independence Day',
        '11-30' => 'Bonifacio Day',
        '12-25' => 'Christmas Day',
        '12-30' => 'Rizal Day',
    ];

    public const TYPES = [Holiday::TYPE_HOLIDAY, Holiday::TYPE_SPECIAL_NON_WORKING, Holiday::TYPE_WORK_SUSPENSION];

    public function __construct(
        private AuditService $audit,
        private OverdueService $overdue,
        private TatService $tat,
    ) {}

    /**
     * Add the year's fixed-date regular holidays, skipping dates that
     * already have an entry.
     *
     * @return int How many were added.
     */
    public function preload(int $year): int
    {
        $added = 0;
        foreach (self::FIXED_REGULAR_HOLIDAYS as $monthDay => $name) {
            $holiday = Holiday::firstOrCreate(['holiday_date' => "{$year}-{$monthDay}"], [
                'name' => $name,
                'type' => Holiday::TYPE_HOLIDAY,
                'source' => Holiday::SOURCE_PRELOADED,
            ]);
            $added += (int) $holiday->wasRecentlyCreated;
        }

        return $added;
    }

    /**
     * @throws ValidationException When the date already has an entry.
     */
    public function add(User $actor, string $date, string $name, string $type): Holiday
    {
        return DB::transaction(function () use ($actor, $date, $name, $type) {
            $this->ensureDateIsFree($date);

            $holiday = Holiday::create([
                'holiday_date' => $date,
                'name' => $name,
                'type' => $type,
                'source' => Holiday::SOURCE_ADDED,
            ]);
            $this->audit->record(AuditLog::HOLIDAY_ADDED, $actor, new: $this->values($holiday));
            $this->overdue->refreshFlags();

            return $holiday;
        });
    }

    /**
     * @throws ValidationException When the new date already has another entry.
     */
    public function edit(User $actor, Holiday $holiday, string $date, string $name, string $type): void
    {
        DB::transaction(function () use ($actor, $holiday, $date, $name, $type) {
            $this->ensureDateIsFree($date, $holiday);

            $old = $this->values($holiday);
            $holiday->update([
                'holiday_date' => $date,
                'name' => $name,
                'type' => $type,
                'last_changed_by_id' => $actor->id,
                'updated_at' => now(),
            ]);
            $this->audit->record(AuditLog::HOLIDAY_EDITED, $actor, old: $old, new: $this->values($holiday));
            $this->overdue->refreshFlags();
        });
    }

    /**
     * Removed from the calendar (the only row the app ever deletes); the
     * audit trail keeps what it was.
     */
    public function remove(User $actor, Holiday $holiday): void
    {
        DB::transaction(function () use ($actor, $holiday) {
            $this->audit->record(AuditLog::HOLIDAY_REMOVED, $actor, old: $this->values($holiday));
            $holiday->delete();
            $this->overdue->refreshFlags();
        });
    }

    /**
     * New working days, counted from tomorrow. Old rows stay, so earlier
     * days keep the working days they had.
     *
     * @param  list<string>  $days  e.g. ['monday', 'tuesday']
     */
    public function changeWorkingDays(User $actor, array $days): WorkingDaySetting
    {
        return DB::transaction(function () use ($actor, $days) {
            $old = $this->tat->currentWorkingDays();
            $setting = WorkingDaySetting::create([
                'changed_by_id' => $actor->id,
                'effective_from' => $this->tomorrow(),
                'changed_at' => now(),
                ...array_fill_keys(WorkingDaySetting::DAYS, false),
                ...array_fill_keys($days, true),
            ]);
            $this->audit->record(AuditLog::WORKING_DAYS_CHANGED, $actor,
                old: ['working_days' => self::describeDays($old)],
                new: ['working_days' => self::describeDays($days), 'effective_from' => $setting->effective_from]);
            $this->overdue->refreshFlags();

            return $setting;
        });
    }

    public function tomorrow(): string
    {
        return now(TatService::TIMEZONE)->addDay()->toDateString();
    }

    /**
     * How many documents are still in review (their TAT follows a change).
     */
    public function documentsInReview(): int
    {
        return Document::whereIn('status', Document::PENDING_BY_LEVEL)->count();
    }

    /**
     * Who added each holiday of these dates, from the audit trail.
     *
     * @param  Collection<int, Holiday>  $holidays
     * @return array<string, string> date => name
     */
    public function addedBy(Collection $holidays): array
    {
        $dates = $holidays->pluck('holiday_date')->map(fn ($d) => substr((string) $d, 0, 10))->all();

        return AuditLog::with('actor:id,full_name')
            ->where('action', AuditLog::HOLIDAY_ADDED)
            ->orderBy('id')
            ->get()
            ->filter(fn (AuditLog $log) => in_array($log->new_values['holiday_date'] ?? null, $dates, true))
            ->mapWithKeys(fn (AuditLog $log) => [$log->new_values['holiday_date'] => $log->actor?->full_name])
            ->all();
    }

    /**
     * "Monday to Thursday", "Monday", or "Monday, Wednesday and Friday".
     *
     * @param  list<string>  $days
     */
    public static function describeDays(array $days): string
    {
        $order = array_flip(WorkingDaySetting::DAYS);
        $days = array_values(array_unique($days));
        usort($days, fn ($a, $b) => $order[$a] <=> $order[$b]);
        $names = array_map('ucfirst', $days);

        $consecutive = count($days) > 2
            && count($days) - 1 === $order[end($days)] - $order[$days[0]];

        return match (true) {
            $days === [] => 'None',
            $consecutive => "{$names[0]} to ".end($names),
            count($names) === 1 => $names[0],
            default => implode(', ', array_slice($names, 0, -1)).' and '.end($names),
        };
    }

    private function ensureDateIsFree(string $date, ?Holiday $except = null): void
    {
        $existing = Holiday::where('holiday_date', $date)
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))
            ->first();
        if ($existing) {
            throw ValidationException::withMessages(['holiday_date' => "{$date} already has an entry: {$existing->name} ({$existing->type})."]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function values(Holiday $holiday): array
    {
        return [
            'holiday_date' => substr((string) $holiday->holiday_date, 0, 10),
            'name' => $holiday->name,
            'type' => $holiday->type,
        ];
    }
}
