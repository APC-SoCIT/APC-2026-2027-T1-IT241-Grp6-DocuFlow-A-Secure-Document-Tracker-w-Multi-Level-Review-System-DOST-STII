<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A day that doesn't count toward TAT: a holiday, a special non-working day,
 * or a work suspension (a half-day suspension counts as the whole day).
 */
#[Fillable(['last_changed_by_id', 'holiday_date', 'name', 'type', 'source', 'updated_at'])]
class Holiday extends Model
{
    public const TYPE_HOLIDAY = 'Holiday';

    public const TYPE_SPECIAL_NON_WORKING = 'Special Non-Working Day';

    public const TYPE_WORK_SUSPENSION = 'Work Suspension';

    public const SOURCE_PRELOADED = 'Preloaded';

    public const SOURCE_ADDED = 'Added';

    // updated_at and last_changed_by_id are set by hand when a holiday is
    // edited, so they stay empty for one that was never changed.
    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'updated_at' => 'datetime',
        ];
    }

    // `holiday_date` stays a plain 'Y-m-d' string (no date cast), so it
    // compares the same on SQLite and MySQL.

    public function lastChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_changed_by_id');
    }
}
