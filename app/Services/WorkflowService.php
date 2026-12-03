<?php

namespace App\Services;

use App\Exceptions\ActionBlocked;
use App\Models\AiKnowledge;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\Notification;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Document routing: submit, resubmit, cancel and correct, and the review
 * decisions at each level. Every change runs in one database transaction,
 * so a failure leaves the document in its previous valid state.
 */
class WorkflowService
{
    // The review actions the review screen sends.
    public const ACTION_RETURN = 'return';

    public const ACTION_FORWARD = 'forward';

    public const ACTION_ENDORSE = 'endorse';

    public const ACTION_APPROVE = 'approve';

    private const ACTIONS_BY_LEVEL = [
        1 => [self::ACTION_RETURN, self::ACTION_FORWARD],
        2 => [self::ACTION_RETURN, self::ACTION_ENDORSE],
        3 => [self::ACTION_RETURN, self::ACTION_APPROVE],
    ];

    private const DECISIONS = [
        self::ACTION_RETURN => Review::DECISION_RETURNED,
        self::ACTION_FORWARD => Review::DECISION_FORWARDED,
        self::ACTION_ENDORSE => Review::DECISION_ENDORSED,
        self::ACTION_APPROVE => Review::DECISION_APPROVED,
    ];

    private const REVIEW_AUDIT_ACTIONS = [
        self::ACTION_RETURN => AuditLog::REVIEW_RETURN,
        self::ACTION_FORWARD => AuditLog::REVIEW_FORWARD,
        self::ACTION_ENDORSE => AuditLog::REVIEW_ENDORSE,
        self::ACTION_APPROVE => AuditLog::REVIEW_APPROVE,
    ];

    /**
     * Who reviews at each level.
     */
    public const ROLE_BY_LEVEL = [
        1 => Role::IMMEDIATE_SUPERVISOR,
        2 => Role::SECTION_HEAD,
        3 => Role::DIVISION_CHIEF,
    ];

    /**
     * Where each submitter's document starts: the level above their own.
     */
    private const FIRST_LEVEL_BY_SUBMITTER_ROLE = [
        Role::DOCUMENT_SOURCE => 1,
        Role::IMMEDIATE_SUPERVISOR => 2,
        Role::SECTION_HEAD => 3,
    ];

    public const NO_AVAILABLE_REVIEWER = 'No available reviewer';

    public const NO_AVAILABLE_L2 = 'No available Section Head (L2)';

    public const NO_AVAILABLE_L3 = 'No available Division Chief (L3)';

    public const NO_LONGER_WAITING = 'This document is no longer waiting for your review.';

    public function __construct(
        private NotificationService $notifications,
        private AttachmentService $attachments,
        private AuditService $audit,
        private AssignmentService $assignments,
        private ReferenceNumberService $references,
        private AiFeedbackService $aiFeedback,
    ) {}

    /**
     * @return list<string>
     */
    public function actionsFor(?int $level): array
    {
        return self::ACTIONS_BY_LEVEL[$level] ?? [];
    }

    /**
     * The level a submitter's document starts at: a Document Source's at
     * Level 1, an Immediate Supervisor's (L1) at Level 2, a Section Head's
     * (L2) at Level 3. Nobody reviews at their own level or below.
     */
    public function firstLevelFor(User $submitter): int
    {
        return self::FIRST_LEVEL_BY_SUBMITTER_ROLE[$submitter->roleName()]
            ?? throw new \InvalidArgumentException("A {$submitter->roleName()} account can't submit documents.");
    }

    /**
     * The active reviewers at a level, never the submitter (Self-Review
     * Restriction). At Level 3 it is the active Division Chief.
     *
     * @return Collection<int, User>
     */
    public function reviewersAt(int $level, User $submitter): Collection
    {
        return User::active()
            ->withRole(self::ROLE_BY_LEVEL[$level])
            ->whereKeyNot($submitter->id)
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'email']);
    }

    /**
     * Who the submitter can send the document to first.
     *
     * @return Collection<int, User>
     */
    public function firstReviewerOptionsFor(User $submitter): Collection
    {
        return $this->reviewersAt($this->firstLevelFor($submitter), $submitter);
    }

    /**
     * Who a resubmission goes back to: the document's first reviewer, at its
     * first level, whichever level returned it. If that person is disabled
     * or no longer has the matching role, a Level 3 document goes to the
     * active Division Chief; at Level 1 or 2 the submitter must pick another
     * reviewer (null here, see resubmissionOptionsFor).
     */
    public function resubmissionReviewerFor(Document $document): ?User
    {
        $level = $document->first_review_level;
        $first = $document->firstReviewer;

        if ($first && $first->isActive() && $first->hasRole(self::ROLE_BY_LEVEL[$level]) && $first->id !== $document->submitter_id) {
            return $first;
        }

        return $level === 3 ? $this->resubmissionOptionsFor($document)->first() : null;
    }

    /**
     * Who the submitter can pick when the first reviewer is no longer available.
     *
     * @return Collection<int, User>
     */
    public function resubmissionOptionsFor(Document $document): Collection
    {
        return $this->reviewersAt($document->first_review_level, $document->submitter);
    }

    /**
     * Whether this account is the one the document is waiting on right now.
     */
    public function isAwaitingReviewBy(Document $document, User $user): bool
    {
        $open = $this->assignments->openAssignmentOf($document);

        return $open !== null && $open->reviewer_id === $user->id && $document->submitter_id !== $user->id;
    }

    /**
     * The first time the assigned reviewer opens the review screen, New becomes Ongoing.
     */
    public function markOpenedBy(Document $document, User $user): void
    {
        if ($document->submitter_id !== $user->id) {
            $this->assignments->markOpened($document, $user);
        }
    }

    /**
     * First submission: a new reference number, version 1, its links or
     * files, and the first review assignment. A Section Head's (L2) document
     * goes to the active Division Chief (L3), so they pass no reviewer.
     *
     * @param  list<array<string, mixed>>  $attachments  Rows from AttachmentService.
     *
     * @throws ValidationException When the reviewer isn't one of the options.
     */
    public function submit(
        User $submitter,
        DocumentType $type,
        ?string $otherType,
        ?string $description,
        array $attachments,
        ?int $firstReviewerId,
        DuplicateCheck $duplicates = new DuplicateCheck,
    ): Document {
        return $this->savingAttachments($attachments, function () use ($submitter, $type, $otherType, $description, $attachments, $firstReviewerId, $duplicates) {
            $level = $this->firstLevelFor($submitter);
            $reviewer = $this->firstReviewer($submitter, $level, $firstReviewerId);

            return DB::transaction(function () use ($submitter, $type, $otherType, $description, $attachments, $level, $reviewer, $duplicates) {
                $document = Document::create([
                    'submitter_id' => $submitter->id,
                    'first_reviewer_id' => $reviewer->id,
                    'document_type_id' => $type->id,
                    'reference_number' => $this->references->next($type),
                    'other_type_name' => $type->isOther() ? $otherType : null,
                    'description' => $description,
                    'first_review_level' => $level,
                    'status' => Document::PENDING_BY_LEVEL[$level],
                    'date_submitted' => now(),
                ]);

                $version = $document->versions()->create([
                    'version_number' => 1,
                    'attempt_number' => 1,
                    'submitted_at' => now(),
                ]);
                $this->saveAttachments($version, $attachments, $duplicates);

                $this->assignments->assign($version, $level, $reviewer,
                    message: "{$submitter->full_name} submitted {$document->reference_number} for your review.");

                $this->recordSubmission(AuditLog::DOCUMENT_SUBMITTED, $submitter, $document, $duplicates, [
                    'version' => 1,
                    'attachments' => count($attachments),
                    ...$this->recordAiFeedback($version),
                ]);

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
     * Resubmission: same reference number and Date Submitted, a new version
     * with its own links or files and a change note. It restarts at the
     * document's first review level with its first reviewer, whichever level
     * returned it (see resubmissionReviewerFor). When that reviewer is no
     * longer available at Level 1 or 2, $chosenReviewerId is the replacement
     * the submitter picked; it becomes the new first reviewer.
     *
     * @param  list<array<string, mixed>>  $attachments  Rows from AttachmentService.
     *
     * @throws ValidationException When a replacement is needed but missing or not an option.
     * @throws ActionBlocked When the document is no longer Returned to Source.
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
            $locked = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== Document::STATUS_RETURNED) {
                throw new ActionBlocked("{$locked->reference_number} can only be resubmitted after it is returned. Its status is {$locked->status}.");
            }

            $level = $locked->first_review_level;
            $reviewer = $this->resubmissionReviewerFor($locked) ?? $this->replacementReviewer($locked, $chosenReviewerId);
            $number = (int) $locked->versions()->max('version_number') + 1;

            $version = $locked->versions()->create([
                'version_number' => $number,
                'attempt_number' => 1,
                'change_note' => $changeNote,
                'unchanged_warning' => $duplicates->unchanged,
                'submitted_at' => now(),
            ]);
            $this->saveAttachments($version, $attachments, $duplicates);

            // Unchanged, unless a replacement was picked or a new Division Chief took over.
            $locked->update(['first_reviewer_id' => $reviewer->id]);
            $revision = $number - 1;
            $this->assignments->assign($version, $level, $reviewer,
                message: "{$submitter->full_name} resubmitted {$locked->reference_number} (Revision {$revision}) for your review.");

            $this->recordSubmission(AuditLog::DOCUMENT_RESUBMITTED, $submitter, $locked, $duplicates, [
                'version' => $number,
                'attachments' => count($attachments),
                ...$this->recordAiFeedback($version),
            ]);
            $document->setRawAttributes($locked->fresh()->getAttributes(), true);
        }));
    }

    /**
     * Why this person can't cancel the submission now, or null when they
     * can. Only the submitter, only while the document waits at its first
     * review level, and only while nobody has opened the current version.
     */
    public function cancelBlockedReason(Document $document, User $user): ?string
    {
        $ref = $document->reference_number;
        $open = $this->assignments->openAssignmentOf($document);
        $version = $this->assignments->currentVersionOf($document);

        return match (true) {
            $document->submitter_id !== $user->id => "Only the submitter can cancel {$ref}.",
            $open === null || $open->review_level !== $document->first_review_level => "{$ref} can only be cancelled while it waits for its first reviewer.",
            $version->reviewAssignments()->whereNotNull('opened_at')->exists() => "{$ref} can no longer be cancelled: the reviewer has already opened it.",
            default => null,
        };
    }

    public function canCancel(Document $document, User $user): bool
    {
        return $this->cancelBlockedReason($document, $user) === null;
    }

    /**
     * Cancel Submission: withdrawn before anyone opened it, so it can be
     * corrected and sent again. The open assignment ends (its TAT saved) and
     * nobody is notified. Checked again on the locked row: the reviewer may
     * have opened it a moment ago.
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

            $this->assignments->end($this->assignments->openAssignmentOf($locked, lock: true), ReviewAssignment::END_CANCELLED);
            $locked->update(['status' => Document::STATUS_CANCELLED, 'is_overdue' => false]);
            $document->setRawAttributes($locked->getAttributes(), true);

            $version = $this->assignments->currentVersionOf($locked);
            $this->audit->record(AuditLog::SUBMISSION_CANCELLED, $submitter, $locked,
                new: ['version' => $version->version_number, 'attempt' => $version->attempt_number],
                details: $reason);

            return null;
        });
    }

    /**
     * Why this person can't mark the changes as completed now, or null when
     * they can. Only the submitter of a document whose current version has
     * Google Workspace links (edited in place), while it is in review.
     */
    public function changesCompletedBlockedReason(Document $document, User $user): ?string
    {
        $ref = $document->reference_number;
        $current = $this->assignments->currentVersionOf($document)?->attachments ?? collect();

        return match (true) {
            $document->submitter_id !== $user->id => "Only the submitter can mark the changes on {$ref} as completed.",
            ! in_array($document->status, Document::PENDING_BY_LEVEL, true) => "{$ref} is no longer in review. Its status is {$document->status}.",
            $current->isEmpty() || $current->contains(fn (Attachment $a) => ! $a->isLink()) => 'Mark Changes Completed is only for documents with Google Workspace links.',
            default => null,
        };
    }

    public function canMarkChangesCompleted(Document $document, User $user): bool
    {
        return $this->changesCompletedBlockedReason($document, $user) === null;
    }

    /**
     * Mark Changes Completed: the submitter edited the Google Workspace files
     * in place and tells the current reviewer. No new version: status,
     * reviewer, TAT and revision count stay the same.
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

            $this->audit->record(AuditLog::CHANGES_MARKED_COMPLETED, $submitter, $locked, details: $note);
            $this->notifications->notify(
                $this->assignments->openAssignmentOf($locked)->reviewer_id,
                Notification::TYPE_CHANGES_COMPLETED,
                "{$submitter->full_name} marked the changes on {$locked->reference_number} as completed.",
                $locked,
            );

            return null;
        });
    }

    /**
     * Send a cancelled first submission again, corrected. Any field may
     * change. The cancelled version is replaced by version 1, next attempt.
     * The reference number stays unless the type changed: then it gets a new
     * one from the counter (the old one is never used again). Date
     * Submitted is now.
     *
     * @param  list<array<string, mixed>>|null  $attachments  Rows from AttachmentService, or null to keep the current ones.
     *
     * @throws ValidationException When the reviewer isn't one of the options.
     */
    public function resendCancelledSubmission(
        Document $document,
        User $submitter,
        DocumentType $type,
        ?string $otherType,
        ?string $description,
        ?array $attachments,
        ?int $firstReviewerId,
        DuplicateCheck $duplicates = new DuplicateCheck,
    ): void {
        $this->savingAttachments($attachments ?? [], function () use ($document, $submitter, $type, $otherType, $description, $attachments, $firstReviewerId, $duplicates) {
            $level = $this->firstLevelFor($submitter);
            $reviewer = $this->firstReviewer($submitter, $level, $firstReviewerId);

            DB::transaction(function () use ($document, $submitter, $type, $otherType, $description, $attachments, $level, $reviewer, $duplicates) {
                $locked = $this->lockedCancelled($document);
                $oldReference = $locked->reference_number;
                $typeChanged = $type->id !== $locked->document_type_id;

                $locked->update([
                    'reference_number' => $typeChanged ? $this->references->next($type) : $oldReference,
                    'document_type_id' => $type->id,
                    'other_type_name' => $type->isOther() ? $otherType : null,
                    'description' => $description,
                    'date_submitted' => now(),
                    'first_review_level' => $level,
                    'first_reviewer_id' => $reviewer->id,
                ]);

                $version = $this->replaceCancelledVersion($locked, $attachments, $duplicates, null);
                $this->assignments->assign($version, $level, $reviewer,
                    message: "{$submitter->full_name} submitted {$locked->reference_number} for your review.");

                if ($typeChanged) {
                    $this->audit->record(AuditLog::REFERENCE_NUMBER_CHANGED, $submitter, $locked,
                        old: ['reference_number' => $oldReference],
                        new: ['reference_number' => $locked->reference_number]);
                }
                $this->recordSubmission(AuditLog::DOCUMENT_SUBMITTED, $submitter, $locked, $duplicates, [
                    'version' => $version->version_number,
                    'attempt' => $version->attempt_number,
                    'attachments' => $version->attachments()->count(),
                    ...$this->recordAiFeedback($version),
                ], 'Corrected and submitted again after cancelling.');
                $document->setRawAttributes($locked->fresh()->getAttributes(), true);
            });
        });
    }

    /**
     * Send a cancelled resubmission again, corrected: the change note and
     * the attachments may change (null keeps them); the type and first
     * reviewer don't. It replaces the cancelled version (same number, next
     * attempt), so the revision count stays the same. Date Submitted doesn't
     * change.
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
            $locked = $this->lockedCancelled($document);
            $level = $locked->first_review_level;
            $reviewer = $this->resubmissionReviewerFor($locked) ?? $this->replacementReviewer($locked, $chosenReviewerId);

            $locked->update(['first_reviewer_id' => $reviewer->id]);
            $version = $this->replaceCancelledVersion($locked, $attachments, $duplicates, $changeNote);
            $revision = $version->version_number - 1;
            $this->assignments->assign($version, $level, $reviewer,
                message: "{$submitter->full_name} resubmitted {$locked->reference_number} (Revision {$revision}) for your review.");

            $this->recordSubmission(AuditLog::DOCUMENT_RESUBMITTED, $submitter, $locked, $duplicates, [
                'version' => $version->version_number,
                'attempt' => $version->attempt_number,
                'attachments' => $version->attachments()->count(),
                ...$this->recordAiFeedback($version),
            ], 'Corrected and submitted again after cancelling.');
            $document->setRawAttributes($locked->fresh()->getAttributes(), true);
        }));
    }

    /**
     * The cancelled document, locked, checked to still be cancelled.
     */
    private function lockedCancelled(Document $document): Document
    {
        $locked = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== Document::STATUS_CANCELLED) {
            throw new ActionBlocked("{$locked->reference_number} is not cancelled. Its status is {$locked->status}.");
        }

        return $locked;
    }

    /**
     * The cancelled version gets replaced_at; a new row with the same
     * version number and the next attempt takes its place, with new
     * attachments or copies of the cancelled ones.
     *
     * @param  list<array<string, mixed>>|null  $attachments
     */
    private function replaceCancelledVersion(Document $document, ?array $attachments, DuplicateCheck $duplicates, ?string $changeNote): DocumentVersion
    {
        $cancelled = $this->assignments->currentVersionOf($document);
        $cancelled->update(['replaced_at' => now()]);

        $version = $document->versions()->create([
            'version_number' => $cancelled->version_number,
            'attempt_number' => $cancelled->attempt_number + 1,
            'change_note' => $cancelled->version_number > 1 ? $changeNote : null,
            'unchanged_warning' => $duplicates->unchanged,
            'submitted_at' => now(),
        ]);
        $this->saveAttachments($version, $attachments ?? $this->attachments->copyRows($cancelled->attachments), $duplicates);

        return $version;
    }

    /**
     * Save the attachment rows on a version. An attachment matching another
     * document (the submitter submitted anyway) keeps that document's
     * reference number in duplicate_reference.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function saveAttachments(DocumentVersion $version, array $rows, DuplicateCheck $duplicates): void
    {
        foreach ($rows as $row) {
            unset($row['kept']);
            $row['duplicate_reference'] = $duplicates->referenceFor((new Attachment)->duplicateKeys($row));
            $version->attachments()->create($row);
        }
    }

    /**
     * Record the version's AI feedback. When that fails the submission goes
     * on, and its audit row says so.
     *
     * @return array<string, bool>
     */
    private function recordAiFeedback(DocumentVersion $version): array
    {
        return $this->aiFeedback->recordFor($version) ? [] : ['ai_feedback_not_recorded' => true];
    }

    /**
     * Audit rows for a submission (noting any file the duplicate check had
     * to skip), and a warning the submitter saw and submitted anyway.
     *
     * @param  array<string, mixed>  $values
     */
    private function recordSubmission(string $action, User $submitter, Document $document, DuplicateCheck $duplicates, array $values, ?string $details = null): void
    {
        if ($duplicates->unchecked !== []) {
            $values['files_not_checked_for_duplicates'] = count($duplicates->unchecked);
        }
        $this->audit->record($action, $submitter, $document, new: $values, details: $details);

        if ($duplicates->needsConfirmation()) {
            $this->audit->record(AuditLog::DUPLICATE_WARNING_IGNORED, $submitter, $document, details: $duplicates->unchanged
                ? 'Nothing changed since the last submission.'
                : "Possible duplicate of {$duplicates->duplicateOf->reference_number}.");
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
     * Record a decision on the open assignment, move the document on, and
     * notify whoever is next. Returns the confirmation message.
     *
     * The document is locked and checked again first: another tab, or
     * another person, may have acted on it a moment ago.
     *
     * @throws ActionBlocked When the document is no longer waiting for this reviewer.
     * @throws ValidationException When the next reviewer is no longer available.
     */
    public function review(Document $document, User $reviewer, string $action, string $remarks, ?int $l2ReviewerId = null, bool $markForAi = false): string
    {
        return DB::transaction(function () use ($document, $reviewer, $action, $remarks, $l2ReviewerId, $markForAi) {
            $locked = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
            $open = $this->assignments->openAssignmentOf($locked, lock: true);
            if ($open === null || $open->reviewer_id !== $reviewer->id || $locked->submitter_id === $reviewer->id) {
                throw new ActionBlocked(self::NO_LONGER_WAITING);
            }
            $document->setRawAttributes($locked->getAttributes(), true);

            $level = $open->review_level;
            if (! in_array($action, $this->actionsFor($level), true)) {
                throw ValidationException::withMessages(['action' => 'That action is not available at this review level.']);
            }

            // One decision per version per level.
            $decided = Review::whereHas('assignment', fn ($q) => $q
                ->where('document_version_id', $open->document_version_id)
                ->where('review_level', $level))->exists();
            if ($decided) {
                throw new ActionBlocked(self::NO_LONGER_WAITING);
            }

            // Who it goes to next, checked now: they may have been disabled meanwhile.
            $next = match ($action) {
                self::ACTION_FORWARD => $this->forwardOptionsFor($locked, $reviewer)->firstWhere('id', $l2ReviewerId)
                    ?? throw ValidationException::withMessages(['l2_reviewer_id' => $this->forwardOptionsFor($locked, $reviewer)->isEmpty()
                        ? self::NO_AVAILABLE_L2
                        : 'The selected Section Head (L2) is no longer active. Please select another.']),
                self::ACTION_ENDORSE => $this->divisionChiefFor($locked, $reviewer)
                    ?? throw ValidationException::withMessages(['action' => self::NO_AVAILABLE_L3]),
                default => null,
            };

            $version = $open->version;
            $review = $open->review()->create([
                'decision' => self::DECISIONS[$action],
                'official_remarks' => $remarks,
                'marked_for_ai' => $markForAi && ! $locked->documentType->isOther(),
                'decided_at' => now(),
            ]);
            $this->assignments->end($open, ReviewAssignment::END_DECIDED);

            if ($review->marked_for_ai) {
                $review->aiKnowledge()->create([
                    'document_type_id' => $locked->document_type_id,
                    'review_level' => $level,
                    'entry_type' => AiKnowledge::ENTRY_MARKED_REMARK,
                    'knowledge_text' => $remarks,
                    'status' => AiKnowledge::STATUS_PENDING,
                ]);
            }

            $this->audit->record(self::REVIEW_AUDIT_ACTIONS[$action], $reviewer, $locked, new: array_filter([
                'review_level' => $level,
                'version' => $version->version_number,
                'next_reviewer_id' => $next?->id,
            ], fn ($value) => $value !== null));

            return match ($action) {
                self::ACTION_RETURN => $this->returnToSource($locked, $version, $reviewer, $level, $remarks),
                self::ACTION_FORWARD => $this->assignNextLevel($locked, $version, $reviewer, $next, 2, 'forwarded'),
                self::ACTION_ENDORSE => $this->endorse($locked, $version, $reviewer, $next),
                self::ACTION_APPROVE => $this->approve($locked, $reviewer),
            };
        });
    }

    /**
     * Who a Level 1 reviewer can forward to: the active Section Heads (L2)
     * who may review this document (never the reviewer, the submitter, or
     * someone who already reviewed this version at another level).
     *
     * @return Collection<int, User>
     */
    public function forwardOptionsFor(Document $document, User $reviewer): Collection
    {
        return User::active()
            ->withRole(Role::SECTION_HEAD)
            ->whereKeyNot($reviewer->id)
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'email'])
            // Judged by who would get it: the Section Head's OIC while one is
            // open (if the OIC may review it), otherwise the Section Head.
            ->filter(function (User $u) use ($document) {
                $oic = $u->currentOic();

                return ($oic && $this->assignments->canReview($oic, $document)) || $this->assignments->canReview($u, $document);
            })
            ->values();
    }

    /**
     * Endorse goes to the active Division Chief (L3), picked automatically.
     */
    public function divisionChiefFor(Document $document, User $reviewer): ?User
    {
        $chief = User::activeDivisionChief();

        return $chief && $chief->id !== $reviewer->id ? $chief : null;
    }

    private function approve(Document $document, User $reviewer): string
    {
        $document->update(['status' => Document::STATUS_APPROVED, 'is_overdue' => false]);

        $this->notifications->notify(
            $document->submitter_id,
            Notification::TYPE_APPROVED,
            "{$reviewer->full_name} approved {$document->reference_number}. Review is complete.",
            $document,
        );

        return "{$document->reference_number} approved.";
    }

    /**
     * Back to the submitter, with the remarks. The reviewers who already
     * passed this version on are told too (in-system only).
     */
    private function returnToSource(Document $document, DocumentVersion $version, User $reviewer, int $level, string $remarks): string
    {
        $document->update(['status' => Document::STATUS_RETURNED, 'is_overdue' => false]);

        $ref = $document->reference_number;
        $this->notifications->notify(
            $document->submitter_id,
            Notification::TYPE_RETURNED,
            "{$reviewer->full_name} returned {$ref} at Level {$level}: {$remarks}",
            $document,
            Notification::CHANNEL_BOTH,
        );

        $earlierReviewers = ReviewAssignment::where('document_version_id', $version->id)
            ->where('reviewer_id', '!=', $reviewer->id)
            ->whereHas('review', fn ($q) => $q->whereIn('decision', [Review::DECISION_FORWARDED, Review::DECISION_ENDORSED]))
            ->distinct()
            ->pluck('reviewer_id');
        foreach ($earlierReviewers as $earlierReviewerId) {
            $this->notifications->notify($earlierReviewerId, Notification::TYPE_RETURN_NOTICE,
                "{$ref} was returned by {$reviewer->full_name}: {$remarks}", $document);
        }

        return "{$ref} returned to the Document Source.";
    }

    /**
     * Endorse to the Division Chief, unless they already reviewed this
     * version at another level: then the system returns it to the submitter.
     */
    private function endorse(Document $document, DocumentVersion $version, User $reviewer, User $chief): string
    {
        if (! $this->assignments->canReview($chief, $document)) {
            $this->assignments->returnBySystem($document, AssignmentService::alreadyReviewedRemark($chief));

            return "{$document->reference_number} was returned to the submitter by the system: {$chief->full_name} already reviewed it at another level.";
        }

        return $this->assignNextLevel($document, $version, $reviewer, $chief, 3, 'endorsed');
    }

    /**
     * Forward or Endorse: the next reviewer gets it; the submitter is told
     * in-system, with a reminder to share a Google Workspace file with the
     * new reviewer.
     */
    private function assignNextLevel(Document $document, DocumentVersion $version, User $reviewer, User $next, int $nextLevel, string $verb): string
    {
        $ref = $document->reference_number;
        $assignment = $this->assignments->assign($version, $nextLevel, $next,
            message: "{$reviewer->full_name} {$verb} {$ref} to you for Level {$nextLevel} review.");
        $holder = $assignment->reviewer;

        $hasLinks = $version->attachments->contains(fn (Attachment $a) => $a->isLink());
        $this->notifications->notify(
            $document->submitter_id,
            Notification::TYPE_PROGRESS,
            "{$reviewer->full_name} {$verb} {$ref} to {$holder->full_name} for Level {$nextLevel} review."
                .($hasLinks ? " Please give {$holder->full_name} Commenter access to the Google Workspace file." : ''),
            $document,
        );

        return "{$ref} {$verb} to {$holder->full_name}.";
    }
}
