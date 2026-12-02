<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

/**
 * The review level, assigned reviewer, review state, revision count,
 * duplicate warning and "cancelled from" are not stored here. They are
 * worked out from the versions, attachments and review assignments.
 */
#[Fillable([
    'submitter_id',
    'first_reviewer_id',
    'document_type_id',
    'reference_number',
    'other_type_name',
    'description',
    'first_review_level',
    'status',
    'date_submitted',
    'is_overdue',
])]
class Document extends Model
{
    public const STATUS_PENDING_L1 = 'Pending Level 1 Review';

    public const STATUS_PENDING_L2 = 'Pending Level 2 Review';

    public const STATUS_PENDING_L3 = 'Pending Level 3 Review';

    public const STATUS_RETURNED = 'Returned to Source';

    public const STATUS_CANCELLED = 'Cancelled by Source';

    public const STATUS_APPROVED = 'Approved - Complete';

    public const STATUSES = [
        self::STATUS_PENDING_L1,
        self::STATUS_PENDING_L2,
        self::STATUS_PENDING_L3,
        self::STATUS_RETURNED,
        self::STATUS_CANCELLED,
        self::STATUS_APPROVED,
    ];

    // The status of a document waiting at each review level.
    public const PENDING_BY_LEVEL = [
        1 => self::STATUS_PENDING_L1,
        2 => self::STATUS_PENDING_L2,
        3 => self::STATUS_PENDING_L3,
    ];

    // What a Cancelled by Source document had cancelled.
    public const CANCELLED_FROM_SUBMISSION = 'submission';

    public const CANCELLED_FROM_RESUBMISSION = 'resubmission';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'first_review_level' => 'integer',
            'is_overdue' => 'boolean',
            'date_submitted' => 'datetime',
        ];
    }

    /**
     * The type as shown in the UI: what the submitter typed for "Other",
     * otherwise the type's name.
     */
    public function typeLabel(): string
    {
        return $this->documentType->isOther() && filled($this->other_type_name)
            ? $this->other_type_name
            : $this->documentType->name;
    }

    public function statusLabel(): string
    {
        return $this->status;
    }

    /**
     * The level of the open review assignment, or null when nobody is
     * reviewing the document.
     */
    protected function currentReviewLevel(): Attribute
    {
        return Attribute::get(fn (): ?int => $this->openAssignment?->review_level);
    }

    /**
     * Who holds the open review assignment.
     */
    protected function assignedReviewer(): Attribute
    {
        return Attribute::get(fn (): ?User => $this->openAssignment?->reviewer);
    }

    /**
     * "New" or "Ongoing" for the open review assignment.
     */
    protected function reviewState(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->openAssignment?->reviewState());
    }

    /**
     * Resubmissions so far: the latest version number minus 1.
     */
    protected function revisionCount(): Attribute
    {
        return Attribute::get(fn (): int => max(($this->currentVersion?->version_number ?? 1) - 1, 0));
    }

    /**
     * "Possible duplicate of {ref}" when the submitter sent a matching link
     * or file anyway, from the current version's attachments.
     */
    protected function duplicateWarning(): Attribute
    {
        return Attribute::get(function (): ?string {
            $reference = $this->currentVersion?->attachments->whereNotNull('duplicate_reference')->first()?->duplicate_reference;

            return $reference ? "Possible duplicate of {$reference}" : null;
        });
    }

    /**
     * For a Cancelled by Source document: whether the first submission
     * (version 1) or a resubmission was cancelled.
     */
    protected function cancelledFrom(): Attribute
    {
        return Attribute::get(fn (): ?string => match (true) {
            $this->status !== self::STATUS_CANCELLED => null,
            $this->currentVersion?->version_number === 1 => self::CANCELLED_FROM_SUBMISSION,
            default => self::CANCELLED_FROM_RESUBMISSION,
        });
    }

    /**
     * Documents this account can see and open. Same rule as isVisibleTo():
     * - Document Source: the documents they submitted.
     * - Immediate Supervisor (L1), Section Head (L2): submitted by them, or
     *   any review assignment to them (now or before, also as OIC).
     * - Division Chief (L3): documents with any assignment at Level 3.
     * - Super Admin: every document.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        match ($user->roleName()) {
            Role::SUPER_ADMIN => null,
            Role::DIVISION_CHIEF => $query->reachedLevelThree(),
            Role::DOCUMENT_SOURCE => $query->where('submitter_id', $user->id),
            Role::IMMEDIATE_SUPERVISOR, Role::SECTION_HEAD => $query->where(fn (Builder $q) => $q
                ->where('submitter_id', $user->id)
                ->orWhere(fn (Builder $q) => $q->assignedTo($user))),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * Search: the reference number, the document type (including a typed
     * "Other"), the description, or the submitter's name.
     */
    public function scopeMatching(Builder $query, string $term): void
    {
        $like = "%{$term}%";

        $query->where(fn (Builder $q) => $q
            ->where('reference_number', 'like', $like)
            ->orWhereHas('documentType', fn (Builder $t) => $t->where('name', 'like', $like))
            ->orWhere('other_type_name', 'like', $like)
            ->orWhere('description', 'like', $like)
            ->orWhereHas('submitter', fn (Builder $s) => $s->where('full_name', 'like', $like)));
    }

    /**
     * Documents with a review assignment (now or before) to this account.
     */
    public function scopeAssignedTo(Builder $query, User $user): void
    {
        $query->whereHas('versions.reviewAssignments', fn (Builder $a) => $a->where('reviewer_id', $user->id));
    }

    /**
     * Documents that reached Level 3: any review assignment at Level 3.
     */
    public function scopeReachedLevelThree(Builder $query): void
    {
        $query->whereHas('versions.reviewAssignments', fn (Builder $a) => $a->where('review_level', 3));
    }

    /**
     * Whether this account can open the document. Same rule as scopeVisibleTo().
     */
    public function isVisibleTo(User $user): bool
    {
        return static::whereKey($this->id)->visibleTo($user)->exists();
    }

    /**
     * Who returned the document most recently (a reviewer, or the system),
     * when, and why.
     *
     * @return array{reviewer: string, review_level: ?int, remarks: ?string, returned_at: mixed}|null
     */
    public function latestReturnSummary(): ?array
    {
        $review = Review::with('assignment.reviewer:id,full_name')
            ->where('decision', Review::DECISION_RETURNED)
            ->whereHas('assignment.version', fn (Builder $v) => $v->where('document_id', $this->id))
            ->latest('decided_at')
            ->latest('id')
            ->first();
        $system = AuditLog::where('document_id', $this->id)
            ->where('action', AuditLog::DOCUMENT_RETURNED_BY_SYSTEM)
            ->latest('id')
            ->first();

        if ($system && (! $review || $system->created_at->gte($review->decided_at))) {
            return [
                'reviewer' => 'System',
                'review_level' => null,
                'remarks' => $system->details,
                'returned_at' => $system->created_at,
            ];
        }

        return $review ? [
            'reviewer' => $review->assignment->reviewer->full_name,
            'review_level' => $review->assignment->review_level,
            'remarks' => $review->official_remarks,
            'returned_at' => $review->decided_at,
        ] : null;
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitter_id');
    }

    /**
     * Who the document goes to first, at its first review level.
     */
    public function firstReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'first_reviewer_id');
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /**
     * Every version, including cancelled ones that were replaced.
     */
    public function versions(): HasMany
    {
        return $this->hasMany(DocumentVersion::class)->orderBy('version_number')->orderBy('attempt_number');
    }

    /**
     * The latest version that was not replaced.
     */
    public function currentVersion(): HasOne
    {
        return $this->hasOne(DocumentVersion::class)->ofMany(
            ['version_number' => 'max'],
            fn ($q) => $q->whereNull('replaced_at'),
        );
    }

    /**
     * The review assignment not ended yet. A document in review has exactly
     * one, on its current version; other documents have none.
     */
    public function openAssignment(): HasOneThrough
    {
        return $this->hasOneThrough(ReviewAssignment::class, DocumentVersion::class, 'document_id', 'document_version_id')
            ->whereNull('document_versions.replaced_at')
            ->whereNull('review_assignments.ended_at');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }
}
