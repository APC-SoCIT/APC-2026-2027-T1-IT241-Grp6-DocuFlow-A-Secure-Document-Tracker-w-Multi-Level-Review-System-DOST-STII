<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An Officer-in-Charge (OIC) covering for an absent reviewer. The period
 * is open while end_date is null.
 */
#[Fillable(['absent_reviewer_id', 'oic_id', 'reason', 'start_date', 'end_date'])]
class OicPeriod extends Model
{
    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public function absentReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'absent_reviewer_id');
    }

    public function oic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'oic_id');
    }
}
