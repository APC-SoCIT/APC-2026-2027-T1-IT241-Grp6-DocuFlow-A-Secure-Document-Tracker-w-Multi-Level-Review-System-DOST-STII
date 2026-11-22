<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A day that doesn't count toward TAT: a holiday, a special non-working day,
 * or a work suspension (a half-day suspension counts as the whole day).
 */
#[Fillable(['date', 'name', 'type'])]
class Holiday extends Model
{
    public const TYPE_HOLIDAY = 'holiday';
    public const TYPE_SPECIAL_NON_WORKING = 'special_non_working';
    public const TYPE_WORK_SUSPENSION = 'work_suspension';

    // `date` stays a plain 'Y-m-d' string (no date cast), so it compares the
    // same on SQLite and MySQL.
}
