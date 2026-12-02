<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A day that doesn't count toward TAT: a holiday, a special non-working day,
 * or a work suspension (a half-day suspension counts as the whole day).
 */
#[Fillable(['last_changed_by_id', 'holiday_date', 'name', 'type', 'source'])]
class Holiday extends Model
{
    public const TYPE_HOLIDAY = 'Holiday';
    public const TYPE_SPECIAL_NON_WORKING = 'Special Non-Working Day';
    public const TYPE_WORK_SUSPENSION = 'Work Suspension';

    public const SOURCE_PRELOADED = 'Preloaded';
    public const SOURCE_ADDED = 'Added';

    // Only updated_at.
    public const CREATED_AT = null;

    // `holiday_date` stays a plain 'Y-m-d' string (no date cast), so it
    // compares the same on SQLite and MySQL.

    public function lastChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_changed_by_id');
    }
}
