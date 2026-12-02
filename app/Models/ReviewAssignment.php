<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A version of a document given to one reviewer at one level. It is open
 * while ended_at is null. covered_reviewer_id is set when the reviewer is
 * an Officer-in-Charge (OIC) covering for someone.
 */
#[Fillable([
    'document_version_id',
    'reviewer_id',
    'covered_reviewer_id',
    'review_level',
    'assigned_at',
    'opened_at',
    'ended_at',
    'end_reason',
    'tat_working_days',
])]
class ReviewAssignment extends Model
{
    public const END_DECIDED = 'Decided';

    public const END_ROLE_CHANGED = 'Role changed';

    public const END_ACCOUNT_DISABLED = 'Account disabled';

    public const END_NEW_DIVISION_CHIEF = 'New Division Chief';

    public const END_OIC_STARTED = 'OIC started';

    public const END_OIC_ENDED = 'OIC ended';

    public const END_RETURNED_BY_SYSTEM = 'Returned by system';

    public const END_CANCELLED = 'Cancelled';

    // New = assigned but not opened yet; Ongoing = opened, no decision yet.
    public const STATE_NEW = 'New';

    public const STATE_ONGOING = 'Ongoing';

    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'review_level' => 'integer',
            'tat_working_days' => 'integer',
            'assigned_at' => 'datetime',
            'opened_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function reviewState(): string
    {
        return $this->opened_at === null ? self::STATE_NEW : self::STATE_ONGOING;
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class, 'document_version_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function coveredReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'covered_reviewer_id');
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }
}
