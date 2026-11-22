<?php

namespace App\Services;

use App\Exceptions\ActionBlocked;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\Review;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Document routing and reference numbers: submit, resubmit, and the review
 * actions at each level. Every change runs in one database transaction, so a
 * failure leaves the document in its previous valid state.
 */
class WorkflowService
{
    /**
     * Actions each review level may take.
     */
    private const ACTIONS_BY_LEVEL = [
        1 => [Review::ACTION_RETURN, Review::ACTION_FORWARD],
        2 => [Review::ACTION_RETURN, Review::ACTION_ENDORSE],
        3 => [Review::ACTION_RETURN, Review::ACTION_APPROVE],
    ];

    /**
     * Status a document has while waiting at each level.
     */
    private const PENDING_STATUS_BY_LEVEL = [
        1 => Document::STATUS_PENDING_L1,
        2 => Document::STATUS_PENDING_L2,
        3 => Document::STATUS_PENDING_L3,
    ];

    /**
     * Who reviews at each level.
     */
    private const ROLE_BY_LEVEL = [
        1 => User::ROLE_L1,
        2 => User::ROLE_L2,
        3 => User::ROLE_L3,
    ];

    /**
     * Where each submitter's document starts: the level above their own.
     */
    private const FIRST_LEVEL_BY_SUBMITTER_ROLE = [
        User::ROLE_DOCUMENT_SOURCE => 1,
        User::ROLE_L1 => 2,
        User::ROLE_L2 => 3,
    ];

    public const NO_AVAILABLE_REVIEWER = 'No available reviewer';

    public const NO_AVAILABLE_L2 = 'No available Section Head (L2)';

    public const NO_AVAILABLE_L3 = 'No available Division Chief (L3)';

    public const NO_LONGER_WAITING = 'This document is no longer waiting for your review.';

    /**
     * The audit log action for each review action.
     */
    private const REVIEW_AUDIT_ACTIONS = [
        Review::ACTION_RETURN => AuditLog::REVIEW_RETURN,
        Review::ACTION_FORWARD => AuditLog::REVIEW_FORWARD,
        Review::ACTION_ENDORSE => AuditLog::REVIEW_ENDORSE,
        Review::ACTION_APPROVE => AuditLog::REVIEW_APPROVE,
    ];

    public function __construct(
        private TatService $tat,
        private NotificationService $notifications,
        private AttachmentService $attachments,
        private AuditService $audit,
    ) {}

    /**
     * @return list<string>
     */
    public function actionsFor(int $level): array
    {
        return self::ACTIONS_BY_LEVEL[$level] ?? [];
    }

    public function pendingStatusFor(int $level): ?string
    {
        return self::PENDING_STATUS_BY_LEVEL[$level] ?? null;
    }

    /**
     * The level a submitter's document starts at: a Document Source's at
     * Level 1, an Immediate Supervisor's (L1) at Level 2, a Section Head's
     * (L2) at Level 3. Nobody reviews at their own level or below.
     */
    public function firstLevelFor(User $submitter): int
    {
        return self::FIRST_LEVEL_BY_SUBMITTER_ROLE[$submitter->role]
            ?? throw new \InvalidArgumentException("A {$submitter->role} account can't submit documents.");
    }

    /**
     * Who the submitter can send the document to first: the active reviewers
     * at their first level, never the submitter (Self-Review Restriction).
     * For a Section Head (L2) it is the Division Chief (L3), picked for them.
     *
     * @return Collection<int, User>
     */
    public function firstReviewerOptionsFor(User $submitter): Collection
    {
        return $this->reviewerOptionsAt($this->firstLevelFor($submitter), $submitter);
    }

    /**
     * The active reviewers at a level, never the submitter (Self-Review Restriction).
     *
     * @return Collection<int, User>
     */
    private function reviewerOptionsAt(int $level, User $submitter): Collection
    {
        return User::active()
            ->where('role', self::ROLE_BY_LEVEL[$level])
            ->whereKeyNot($submitter->id)
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
    }

    /**
     * Who a resubmission goes back to: the document's first reviewer, at its
     * first level, whichever level returned it. If that reviewer is disabled
     * or no longer has that role, a Level 3 document goes to the active
     * Division Chief (L3); at Level 1 or 2 the submitter must pick another
     * reviewer (null here, see resubmissionOptionsFor).
     */
    public function resubmissionReviewerFor(Document $document): ?User
    {
        $options = $this->resubmissionOptionsFor($document);

        return $options->firstWhere('id', $document->first_reviewer_id)
            ?? ($document->first_review_level === 3 ? $options->first() : null);
    }

    /**
     * Who the submitter can pick when the first reviewer is no longer available.
     *
     * @return Collection<int, User>
     */
    public function resubmissionOptionsFor(Document $document): Collection
    {
        return $this->reviewerOptionsAt($document->first_review_level, $document->submitter);
    }

    /**
     * Whether this account is the one the document is waiting on right now.
     */
    public function isAwaitingReviewBy(Document $document, User $user): bool
    {
        return $document->assigned_reviewer_id === $user->id
            && $document->status === $this->pendingStatusFor($document->current_review_level)
            && $document->submitted_by !== $user->id;
    }

    /**
     * Next reference number for a type: DOCTYPE-YYYY-NNNNN, counting up per
     * type per year. Call inside a transaction so the lock holds until the insert.
     * A number a document gave up (its type changed after a cancelled
     * submission) is never given out again; the audit log keeps those.
     */
    public function nextReferenceNumber(string $documentType): string
    {
        $prefix = Document::TYPE_CODES[$documentType].'-'.now()->year.'-';

        $inUse = Document::where('reference_number', 'like', $prefix.'%')
            ->lockForUpdate()
            ->orderByDesc('reference_number')
            ->value('reference_number');
        $givenUp = AuditLog::where('action', AuditLog::REFERENCE_NUMBER_CHANGED)
            ->get(['details'])
            ->pluck('details.old')
            ->filter(fn ($old) => is_string($old) && str_starts_with($old, $prefix))
            ->max();

        // Zero-padded, so the larger string is the larger number.
        $last = max((string) $inUse, (string) $givenUp);
        $next = $last !== '' ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /**
     * The active Division Chief (L3). Endorse picks it automatically (no
     * dropdown). Never the reviewer or the submitter.
     */
    public function divisionChiefFor(Document $document, User $reviewer): ?User
    {
        return User::active()->where('role', User::ROLE_L3)
            ->whereKeyNot([$reviewer->id, $document->submitted_by])
            ->orderBy('id')
            ->first(['id', 'name', 'email']);
    }

    /**
     * Story #27: the first time the assigned reviewer opens the review
     * screen, New becomes Ongoing.
     */
    public function markOpenedBy(Document $document, User $user): void
    {
        if ($this->isAwaitingReviewBy($document, $user) && $document->review_state === Document::REVIEW_STATE_NEW) {
            $document->update(['review_state' => Document::REVIEW_STATE_ONGOING]);
        }
    }

    /**
     * First submission: new reference number, assigned to the first reviewer
     * at the submitter's first level (see firstLevelFor). A Section Head's
     * (L2) document goes to the active Division Chief (L3), so they pass no
     * reviewer. The links or files are the original submission's
     * attachments; no revision is made until the document is resubmitted.
     *
     * @param  list<array<string, mixed>>  $attachments  Rows from AttachmentService.
     *
     * @throws ValidationException When the reviewer isn't one of the options.
     */
    public function submit(
        User $submitter,
        string $documentType,
        ?string $otherType,
        ?string $description,
        array $attachments,
        ?int $firstReviewerId,
        DuplicateCheck $duplicates = new DuplicateCheck,
    ): Document {
        return $this->savingAttachments($attachments, function () use ($submitter, $documentType, $otherType, $description, $attachments, $firstReviewerId, $duplicates) {
            $level = $this->firstLevelFor($submitter);
            $reviewer = $this->firstReviewer($submitter, $level, $firstReviewerId);

            return DB::transaction(function () use ($submitter, $documentType, $otherType, $description, $attachments, $level, $reviewer, $duplicates) {
                $document = Document::create([
                    'reference_number' => $this->nextReferenceNumber($documentType),
                    'description' => $description,
                    'document_type' => $documentType,
                    'document_type_other' => $documentType === 'Other' ? $otherType : null,
                    'submitted_at' => now(),
                    'status' => $this->pendingStatusFor($level),
                    'review_state' => Document::REVIEW_STATE_NEW,
                    'duplicate_warning' => $duplicates->documentWarning(),
                    'current_review_level' => $level,
                    'first_review_level' => $level,
                    'first_reviewer_id' => $reviewer->id,
                    'submitted_by' => $submitter->id,
                    'assigned_reviewer_id' => $reviewer->id,
                    'assigned_at' => now(),
                ]);

                foreach ($attachments as $attachment) {
                    $document->attachments()->create($attachment);
                }

                $this->recordSubmission(AuditLog::DOCUMENT_SUBMITTED, $submitter, $document, $duplicates, [
                    'attachments' => count($attachments),
                ]);

                $this->notifications->notify(
                    $reviewer->id,
                    $document,
                    "{$submitter->name} submitted {$document->reference_number} for your review.",
                );

                return $document;
            });
        });
    }

    /**
     * The chosen first reviewer, checked against the options. At Level 3
     * there is no choice: it is the active Division Chief (L3).
     *
     * @throws ValidationException
     */
    private function firstReviewer(User $submitter, int $level, ?int $chosenId): User
    {
        $options = $this->firstReviewerOptionsFor($submitter);
        if ($options->isEmpty()) {
            throw ValidationException::withMessages(['first_reviewer_id' => self::NO_AVAILABLE_REVIEWER]);
        }

        return ($level === 3 ? $options->first() : $options->firstWhere('id', $chosenId))
            ?? throw ValidationException::withMessages(['first_reviewer_id' => 'Select a valid reviewer.']);
    }

    /**
     * Resubmission: same reference number, new revision (1, 2, 3...) with its
     * own links or files. It restarts at the document's first review level
     * with its first reviewer, whichever level returned it (see
     * resubmissionReviewerFor). When that reviewer is no longer available at
     * Level 1 or 2, $chosenReviewerId is the replacement the submitter picked;
     * it becomes the new first reviewer. The original submission, its
     * attachments and the Date Submitted don't change.
     *
     * @param  list<array<string, mixed>>  $attachments  Rows from AttachmentService.
     *
     * @throws ValidationException When a replacement is needed but missing or not an option.
     */
    public function resubmit(
        Document $document,
        User $submitter,
        array $attachments,
        string $changeNote,
        ?int $chosenReviewerId = null,
        DuplicateCheck $duplicates = new DuplicateCheck,
    ): void {
        $this->savingAttachments($attachments, fn () => DB::transaction(function () use ($document, $submitter, $attachments, $changeNote, $chosenReviewerId, $duplicates) {
            $level = $document->first_review_level;
            $reviewer = $this->resubmissionReviewerFor($document) ?? $this->replacementReviewer($document, $chosenReviewerId);

            $revisionNumber = $document->revisions()->count() + 1;
            $revision = $document->revisions()->create([
                'revision_number' => $revisionNumber,
                'change_note' => $changeNote,
                'submitted_by' => $submitter->id,
            ]);

            foreach ($attachments as $attachment) {
                $revision->attachments()->create([...$attachment, 'document_id' => $document->id]);
            }

            $document->update([
                'status' => $this->pendingStatusFor($level),
                'review_state' => Document::REVIEW_STATE_NEW,
                'current_review_level' => $level,
                // Unchanged, unless a replacement was picked or a new Division Chief took over.
                'first_reviewer_id' => $reviewer->id,
                'assigned_reviewer_id' => $reviewer->id,
                'assigned_at' => now(),
                // The warning is about the submission under review: this one.
                // Unchanged files keep whatever warning they had.
                'duplicate_warning' => $duplicates->unchanged ? $document->duplicate_warning : $duplicates->documentWarning(),
            ]);

            $this->recordSubmission(AuditLog::DOCUMENT_RESUBMITTED, $submitter, $document, $duplicates, [
                'revision_number' => $revisionNumber,
                'attachments' => count($attachments),
            ]);

            $this->notifications->notify(
                $reviewer->id,
                $document,
                "{$submitter->name} resubmitted {$document->reference_number} (revision {$revisionNumber}) for your review.",
            );
        }));
    }

    /**
     * Why this person can't cancel the submission now, or null when they can.
     * Only the submitter, only while the document waits for its first
     * reviewer at its first level (after a submission or a resubmission),
     * and only until that reviewer opens it.
     */
    public function cancelBlockedReason(Document $document, User $user): ?string
    {
        $ref = $document->reference_number;

        return match (true) {
            $document->submitted_by !== $user->id => "Only the submitter can cancel {$ref}.",
            $document->status !== $this->pendingStatusFor($document->first_review_level)
                || $document->current_review_level !== $document->first_review_level
                || $document->assigned_reviewer_id !== $document->first_reviewer_id => "{$ref} can only be cancelled while it waits for its first reviewer.",
            $document->review_state !== Document::REVIEW_STATE_NEW => "{$ref} can no longer be cancelled: the reviewer has already opened it.",
            default => null,
        };
    }

    public function canCancel(Document $document, User $user): bool
    {
        return $this->cancelBlockedReason($document, $user) === null;
    }

    /**
     * Cancel Submission: withdrawn before the first reviewer opened it, so
     * it can be corrected and sent again. The document stops waiting (no
     * reviewer, TAT stopped). Nobody is notified. Checked again on the
     * locked row: the reviewer may have opened it a moment ago.
     *
     * @return string|null Why it couldn't be cancelled, or null when it was.
     */
    public function cancel(Document $document, User $submitter, string $reason): ?string
    {
        return DB::transaction(function () use ($document, $submitter, $reason) {
            $locked = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($blocked = $this->cancelBlockedReason($locked, $submitter)) {
                return $blocked;
            }

            $cancelledFrom = $locked->revisions()->exists()
                ? Document::CANCELLED_FROM_RESUBMISSION
                : Document::CANCELLED_FROM_SUBMISSION;
            $locked->update([
                'status' => Document::STATUS_CANCELLED,
                'cancelled_from' => $cancelledFrom,
                'review_state' => null,
                'assigned_reviewer_id' => null,
                'assigned_at' => null,
            ]);
            $document->setRawAttributes($locked->getAttributes(), true);

            $this->audit->record(AuditLog::SUBMISSION_CANCELLED, $submitter, $locked, [
                'reason' => $reason,
                'cancelled_from' => $cancelledFrom,
            ]);

            return null;
        });
    }

    /**
     * Why this person can't mark the changes as completed now, or null when
     * they can. Only the submitter of a document with Google Workspace links
     * (edited in place, so there is nothing to resubmit), while it is in review.
     */
    public function changesCompletedBlockedReason(Document $document, User $user): ?string
    {
        $ref = $document->reference_number;
        $latest = $document->latestAttachments();

        return match (true) {
            $document->submitted_by !== $user->id => "Only the submitter can mark the changes on {$ref} as completed.",
            ! in_array($document->status, self::PENDING_STATUS_BY_LEVEL, true) => "{$ref} is no longer in review. Its status is {$document->statusLabel()}.",
            $latest->isEmpty() || $latest->contains(fn (Attachment $a) => $a->kind !== Attachment::KIND_LINK) => "Mark Changes Completed is only for documents with Google Workspace links.",
            default => null,
        };
    }

    public function canMarkChangesCompleted(Document $document, User $user): bool
    {
        return $this->changesCompletedBlockedReason($document, $user) === null;
    }

    /**
     * Mark Changes Completed: the submitter edited the Google Workspace files
     * in place and tells the current reviewer. Nothing else changes: status,
     * reviewer, TAT and revision count stay the same. Checked again on the
     * locked row, in case it was returned or approved a moment ago.
     *
     * @return string|null Why it couldn't be marked, or null when it was.
     */
    public function markChangesCompleted(Document $document, User $submitter, ?string $note): ?string
    {
        return DB::transaction(function () use ($document, $submitter, $note) {
            $locked = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($blocked = $this->changesCompletedBlockedReason($locked, $submitter)) {
                return $blocked;
            }

            $this->audit->record(AuditLog::CHANGES_MARKED_COMPLETED, $submitter, $locked, array_filter(['note' => $note]));
            $this->notifications->notify(
                $locked->assigned_reviewer_id,
                $locked,
                "{$submitter->name} marked the changes on {$locked->reference_number} as completed.",
            );

            return null;
        });
    }

    /**
     * Send a cancelled first submission again, corrected. Any field may have
     * changed. The reference number stays unless the type changed: then it
     * gets a new one for the new type (the old one is never used again). New
     * attachments replace the cancelled ones (null keeps them); this is still
     * the original submission, not a revision. Date Submitted is now.
     *
     * @param  list<array<string, mixed>>|null  $attachments  Rows from AttachmentService, or null to keep the current ones.
     *
     * @throws ValidationException When the reviewer isn't one of the options.
     */
    public function resendCancelledSubmission(
        Document $document,
        User $submitter,
        string $documentType,
        ?string $otherType,
        ?string $description,
        ?array $attachments,
        ?int $firstReviewerId,
        DuplicateCheck $duplicates = new DuplicateCheck,
    ): void {
        $this->savingAttachments($attachments ?? [], function () use ($document, $submitter, $documentType, $otherType, $description, $attachments, $firstReviewerId, $duplicates) {
            $level = $this->firstLevelFor($submitter);
            $reviewer = $this->firstReviewer($submitter, $level, $firstReviewerId);

            DB::transaction(function () use ($document, $submitter, $documentType, $otherType, $description, $attachments, $level, $reviewer, $duplicates) {
                $oldReference = $document->reference_number;
                $typeChanged = Document::TYPE_CODES[$documentType] !== Document::TYPE_CODES[$document->document_type];
                $kept = $attachments === null;

                if (! $kept) {
                    $this->replaceAttachments($document->attachments()->get(), fn (array $row) => $document->attachments()->create($row), $attachments);
                }

                $document->update([
                    'reference_number' => $typeChanged ? $this->nextReferenceNumber($documentType) : $oldReference,
                    'description' => $description,
                    'document_type' => $documentType,
                    'document_type_other' => $documentType === 'Other' ? $otherType : null,
                    'submitted_at' => now(),
                    'status' => $this->pendingStatusFor($level),
                    'cancelled_from' => null,
                    'review_state' => Document::REVIEW_STATE_NEW,
                    'duplicate_warning' => $duplicates->documentWarning(),
                    'current_review_level' => $level,
                    'first_review_level' => $level,
                    'first_reviewer_id' => $reviewer->id,
                    'assigned_reviewer_id' => $reviewer->id,
                    'assigned_at' => now(),
                ]);

                if ($typeChanged) {
                    $this->audit->record(AuditLog::REFERENCE_NUMBER_CHANGED, $submitter, $document, [
                        'old' => $oldReference,
                        'new' => $document->reference_number,
                    ]);
                }
                $this->recordSubmission(AuditLog::DOCUMENT_SUBMITTED, $submitter, $document, $duplicates, [
                    'attachments' => $kept ? $document->attachments()->count() : count($attachments),
                    'after_cancelling' => true,
                ]);

                $this->notifications->notify(
                    $reviewer->id,
                    $document,
                    "{$submitter->name} submitted {$document->reference_number} for your review.",
                );
            });
        });
    }

    /**
     * Send a cancelled resubmission again, corrected: the change note and the
     * attachments may change (null keeps them), the type and first reviewer
     * don't. It replaces the cancelled revision instead of adding one, so the
     * revision count stays the same. Date Submitted doesn't change.
     *
     * @param  list<array<string, mixed>>|null  $attachments  Rows from AttachmentService, or null to keep the current ones.
     *
     * @throws ValidationException When a replacement reviewer is needed but missing or not an option.
     */
    public function resendCancelledResubmission(
        Document $document,
        User $submitter,
        ?array $attachments,
        string $changeNote,
        ?int $chosenReviewerId = null,
        DuplicateCheck $duplicates = new DuplicateCheck,
    ): void {
        $this->savingAttachments($attachments ?? [], fn () => DB::transaction(function () use ($document, $submitter, $attachments, $changeNote, $chosenReviewerId, $duplicates) {
            $level = $document->first_review_level;
            $reviewer = $this->resubmissionReviewerFor($document) ?? $this->replacementReviewer($document, $chosenReviewerId);
            $revision = $document->latestRevision();

            $revision->update(['change_note' => $changeNote]);
            if ($attachments !== null) {
                $this->replaceAttachments(
                    $revision->attachments()->get(),
                    fn (array $row) => $revision->attachments()->create([...$row, 'document_id' => $document->id]),
                    $attachments,
                );
            }

            $document->update([
                'status' => $this->pendingStatusFor($level),
                'cancelled_from' => null,
                'review_state' => Document::REVIEW_STATE_NEW,
                'current_review_level' => $level,
                'first_reviewer_id' => $reviewer->id,
                'assigned_reviewer_id' => $reviewer->id,
                'assigned_at' => now(),
                'duplicate_warning' => $duplicates->unchanged ? $document->duplicate_warning : $duplicates->documentWarning(),
            ]);

            $this->recordSubmission(AuditLog::DOCUMENT_RESUBMITTED, $submitter, $document, $duplicates, [
                'revision_number' => $revision->revision_number,
                'attachments' => $attachments === null ? $revision->attachments()->count() : count($attachments),
                'after_cancelling' => true,
            ]);

            $this->notifications->notify(
                $reviewer->id,
                $document,
                "{$submitter->name} resubmitted {$document->reference_number} (revision {$revision->revision_number}) for your review.",
            );
        }));
    }

    /**
     * Swap a submission's attachments for new ones. The old rows go now; their
     * stored files once the transaction has committed, so a failed save
     * leaves them in place.
     *
     * @param  Collection<int, Attachment>  $old
     * @param  \Closure(array<string, mixed>): mixed  $create
     * @param  list<array<string, mixed>>  $rows
     */
    private function replaceAttachments(Collection $old, \Closure $create, array $rows): void
    {
        Attachment::whereKey($old->modelKeys())->delete();
        foreach ($rows as $row) {
            $create($row);
        }

        $paths = $old->pluck('file_path')->filter()->values()->all();
        DB::afterCommit(fn () => Storage::delete($paths));
    }

    /**
     * Audit rows for a submission: the submission itself (noting any file
     * the duplicate check had to skip), and a warning the submitter saw and
     * submitted anyway.
     *
     * @param  array<string, mixed>  $details
     */
    private function recordSubmission(string $action, User $submitter, Document $document, DuplicateCheck $duplicates, array $details): void
    {
        if ($duplicates->unchecked !== []) {
            $details['files_not_checked_for_duplicates'] = $duplicates->unchecked;
        }
        $this->audit->record($action, $submitter, $document, $details);

        if ($duplicates->needsConfirmation()) {
            $this->audit->record(AuditLog::DUPLICATE_WARNING_IGNORED, $submitter, $document, $duplicates->unchanged
                ? ['warning' => 'nothing_changed']
                : ['warning' => 'duplicate', 'duplicate_of' => $duplicates->duplicateOf->reference_number]);
        }
    }

    /**
     * The reviewer the submitter picked instead of an unavailable first reviewer.
     *
     * @throws ValidationException
     */
    private function replacementReviewer(Document $document, ?int $chosenId): User
    {
        $options = $this->resubmissionOptionsFor($document);
        if ($options->isEmpty()) {
            throw ValidationException::withMessages(['first_reviewer_id' => self::NO_AVAILABLE_REVIEWER]);
        }

        return $options->firstWhere('id', $chosenId)
            ?? throw ValidationException::withMessages(['first_reviewer_id' => 'Select a valid reviewer.']);
    }

    /**
     * Run a submission. If it fails, the files already stored for it are
     * deleted too, so nothing of the failed submission is left behind.
     *
     * @template T
     *
     * @param  list<array<string, mixed>>  $attachments
     * @param  \Closure(): T  $save
     * @return T
     */
    private function savingAttachments(array $attachments, \Closure $save): mixed
    {
        try {
            return $save();
        } catch (\Throwable $e) {
            $this->attachments->discard($attachments);

            throw $e;
        }
    }

    /**
     * Record a review action with its TAT, move the document on, and notify
     * whoever is next. Returns the confirmation message.
     *
     * The document is locked and checked again first: another tab, or
     * another person, may have acted on it a moment ago.
     *
     * @throws ActionBlocked When the document is no longer waiting for this reviewer.
     * @throws ValidationException When the next reviewer is no longer available.
     */
    public function review(Document $document, User $reviewer, string $action, string $remarks, ?int $l2ReviewerId = null): string
    {
        return DB::transaction(function () use ($document, $reviewer, $action, $remarks, $l2ReviewerId) {
            $locked = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
            if (! $this->isAwaitingReviewBy($locked, $reviewer)) {
                throw new ActionBlocked(self::NO_LONGER_WAITING);
            }
            $document->setRawAttributes($locked->getAttributes(), true);

            $level = $document->current_review_level;
            if (! in_array($action, $this->actionsFor($level), true)) {
                throw ValidationException::withMessages(['action' => 'That action is not available at this review level.']);
            }

            // Who it goes to next, checked now: they may have been disabled meanwhile.
            $next = match ($action) {
                Review::ACTION_FORWARD => $this->forwardOptionsFor($document, $reviewer)->firstWhere('id', $l2ReviewerId)
                    ?? throw ValidationException::withMessages(['l2_reviewer_id' => $this->forwardOptionsFor($document, $reviewer)->isEmpty()
                        ? self::NO_AVAILABLE_L2
                        : 'The selected Section Head (L2) is no longer active. Please select another.']),
                Review::ACTION_ENDORSE => $this->divisionChiefFor($document, $reviewer)
                    ?? throw ValidationException::withMessages(['action' => self::NO_AVAILABLE_L3]),
                default => null,
            };

            // The review is of the latest submission: the original until the
            // document is resubmitted, then its latest revision. Never both.
            $revision = $document->latestRevision();
            Review::create([
                'document_id' => $revision ? null : $document->id,
                'revision_id' => $revision?->id,
                'reviewer_id' => $reviewer->id,
                'review_level' => $level,
                'remarks' => $remarks,
                'action' => $action,
                'tat_days' => $this->tat->workingDaysSinceAssignment($document),
            ]);

            $this->audit->record(self::REVIEW_AUDIT_ACTIONS[$action], $reviewer, $document, array_filter([
                'review_level' => $level,
                'revision_number' => $revision?->revision_number,
                'next_reviewer_id' => $next?->id,
            ], fn ($value) => $value !== null));

            return match ($action) {
                Review::ACTION_RETURN => $this->returnToSource($document, $reviewer, $level, $remarks, $revision),
                Review::ACTION_FORWARD => $this->assignNextLevel($document, $reviewer, $next, 'forwarded'),
                Review::ACTION_ENDORSE => $this->assignNextLevel($document, $reviewer, $next, 'endorsed'),
                Review::ACTION_APPROVE => $this->approve($document, $reviewer),
            };
        });
    }

    /**
     * Who a Level 1 reviewer can forward to: the active Section Heads (L2),
     * never the reviewer or the submitter (Self-Review Restriction).
     *
     * @return Collection<int, User>
     */
    public function forwardOptionsFor(Document $document, User $reviewer): Collection
    {
        return User::active()->where('role', User::ROLE_L2)
            ->whereKeyNot([$reviewer->id, $document->submitted_by])
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
    }

    private function approve(Document $document, User $reviewer): string
    {
        $document->update([
            'status' => Document::STATUS_APPROVED,
            'review_state' => null,
            'assigned_reviewer_id' => null,
            'assigned_at' => null,
        ]);

        // In-system only.
        $this->notifications->notify(
            $document->submitted_by,
            $document,
            "{$reviewer->name} approved {$document->reference_number}. Review is complete.",
        );

        return "{$document->reference_number} approved.";
    }

    /**
     * Back to the submitter, with the remarks. The reviewers who already
     * passed this submission on are told too (in-system only).
     */
    private function returnToSource(Document $document, User $reviewer, int $level, string $remarks, ?DocumentRevision $revision): string
    {
        $document->update([
            'status' => Document::STATUS_RETURNED,
            'review_state' => null,
            'assigned_reviewer_id' => null,
            'assigned_at' => null,
        ]);

        $ref = $document->reference_number;
        $this->notifications->notify(
            $document->submitted_by,
            $document,
            "{$reviewer->name} returned {$ref} at Level {$level}: {$remarks}",
            email: true,
        );

        // The reviews of this submission (since it was last submitted).
        $earlierReviewers = Review::query()
            ->when($revision, fn ($q) => $q->where('revision_id', $revision->id), fn ($q) => $q->where('document_id', $document->id))
            ->where('reviewer_id', '!=', $reviewer->id)
            ->whereIn('action', [Review::ACTION_FORWARD, Review::ACTION_ENDORSE])
            ->distinct()
            ->pluck('reviewer_id');
        foreach ($earlierReviewers as $earlierReviewerId) {
            $this->notifications->notify($earlierReviewerId, $document, "{$ref} was returned by {$reviewer->name}: {$remarks}");
        }

        return "{$ref} returned to the Document Source.";
    }

    /**
     * Forward or Endorse: the next reviewer gets it (and an email later);
     * the submitter is told in-system, with a reminder to share a Google
     * Workspace file with the new reviewer.
     */
    private function assignNextLevel(Document $document, User $reviewer, User $nextReviewer, string $verb): string
    {
        $nextLevel = $document->current_review_level + 1;
        $ref = $document->reference_number;

        $document->update([
            'status' => $this->pendingStatusFor($nextLevel),
            'review_state' => Document::REVIEW_STATE_NEW,
            'current_review_level' => $nextLevel,
            'assigned_reviewer_id' => $nextReviewer->id,
            'assigned_at' => now(),
        ]);

        $this->notifications->notify(
            $nextReviewer->id,
            $document,
            "{$reviewer->name} {$verb} {$ref} to you for Level {$nextLevel} review.",
            email: true,
        );

        $hasLinks = $document->latestAttachments()->contains(fn (Attachment $a) => $a->isLink());
        $this->notifications->notify(
            $document->submitted_by,
            $document,
            "{$reviewer->name} {$verb} {$ref} to {$nextReviewer->name} for Level {$nextLevel} review."
                .($hasLinks ? " Please give {$nextReviewer->name} Commenter access to the Google Workspace file." : ''),
        );

        return "{$ref} {$verb} to {$nextReviewer->name}.";
    }
}
