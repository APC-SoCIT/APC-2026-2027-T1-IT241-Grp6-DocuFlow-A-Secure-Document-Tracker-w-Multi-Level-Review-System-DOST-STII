<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * A reviewer's decision on one review assignment. The reviewer, level,
 * version and TAT are on the assignment.
 */
#[Fillable([
    'review_assignment_id',
    'decision',
    'official_remarks',
    'marked_for_ai',
    'decided_at',
])]
class Review extends Model
{
    public const DECISION_FORWARDED = 'Forwarded';

    public const DECISION_ENDORSED = 'Endorsed';

    public const DECISION_APPROVED = 'Approved';

    public const DECISION_RETURNED = 'Returned';

    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'marked_for_ai' => 'boolean',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * Completed reviews are read-only: never changed or deleted.
     */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Reviews cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Reviews cannot be deleted.'));
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(ReviewAssignment::class, 'review_assignment_id');
    }

    public function aiSuggestions(): HasMany
    {
        return $this->hasMany(AiSuggestion::class);
    }

    /**
     * The AI knowledge entry made from these remarks, when they were marked.
     */
    public function aiKnowledge(): HasOne
    {
        return $this->hasOne(AiKnowledge::class, 'source_review_id');
    }
}
