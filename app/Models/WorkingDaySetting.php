<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The working days that count toward TAT, from effective_from on. Each
 * change adds a new row; old rows are kept.
 */
#[Fillable([
    'changed_by_id',
    'effective_from',
    'monday',
    'tuesday',
    'wednesday',
    'thursday',
    'friday',
    'saturday',
    'sunday',
    'changed_at',
])]
class WorkingDaySetting extends Model
{
    public const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        // effective_from stays a plain 'Y-m-d' string (no date cast), so it
        // is stored and compared the same on SQLite and MySQL.
        return [
            'changed_at' => 'datetime',
            ...array_fill_keys(self::DAYS, 'boolean'),
        ];
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_id');
    }
}
