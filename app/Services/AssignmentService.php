<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Notification;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Models\User;

/**
 * Giving a document to a reviewer and taking it back. Everything that
 * assigns a reviewer goes through assign(), and canReview() is the one place
 * for "who may review": never the submitter, and never someone who already
 * reviewed the current version at another level.
 */
class AssignmentService
{
    public function __construct(
        private TatService $tat,
        private NotificationService $notifications,
        private AuditService $audit,
    ) {}

    /**
     * The remark when a document can only go to someone who already
     * reviewed it at another level.
     */
    public static function alreadyReviewedRemark(User $reviewer): string
    {
        return "Returned by the system because {$reviewer->full_name} already reviewed this document at another level.";
    }

    /**
     * Give the version to a reviewer at a level: a new open assignment
     * (state New; TAT counts from the next working day), and the document
     * waits at that level. With a message, the reviewer is notified.
     */
    public function assign(
        DocumentVersion $version,
        int $level,
        User $reviewer,
        ?User $covered = null,
        ?string $message = null,
    ): ReviewAssignment {
        // While the reviewer has an OIC, it goes to the OIC instead, unless
        // the OIC may not review it (then it stays with the reviewer).
        if ($covered === null && ($oic = $reviewer->currentOic()) && $this->canReview($oic, $version->document)) {
            $covered = $reviewer;
            $reviewer = $oic;
        }

        $assignment = $version->reviewAssignments()->create([
            'reviewer_id' => $reviewer->id,
            'covered_reviewer_id' => $covered?->id,
            'review_level' => $level,
            'assigned_at' => now(),
        ]);

        $document = $version->document;
        $document->update(['status' => Document::PENDING_BY_LEVEL[$level], 'is_overdue' => false]);

        if ($message !== null) {
            $this->notifications->notify($reviewer, Notification::TYPE_NEW_ASSIGNMENT, $message, $document, Notification::CHANNEL_BOTH);
        }

        return $assignment;
    }

    /**
     * End an assignment, saving its TAT. The saved TAT never changes after this.
     */
    public function end(ReviewAssignment $assignment, string $reason): void
    {
        $now = now();
        $assignment->update([
            'ended_at' => $now,
            'end_reason' => $reason,
            'tat_working_days' => $this->tat->workingDaysBetween($assignment->assigned_at, $now),
        ]);
    }

    /**
     * Whether this account may review the document's current version: not
     * its submitter (Self-Review Restriction), and no decision of theirs on
     * this version yet. A resubmission starts fresh.
     */
    public function canReview(User $user, Document $document): bool
    {
        if ($document->submitter_id === $user->id) {
            return false;
        }

        $version = $this->currentVersionOf($document);

        return $version === null || ! Review::whereHas('assignment', fn ($q) => $q
            ->where('document_version_id', $version->id)
            ->where('reviewer_id', $user->id))->exists();
    }

    /**
     * The document's latest version that was not replaced, read fresh.
     */
    public function currentVersionOf(Document $document): ?DocumentVersion
    {
        return $document->versions()->getQuery()
            ->reorder()
            ->whereNull('replaced_at')
            ->orderByDesc('version_number')
            ->first();
    }

    /**
     * The document's open assignment, read fresh (and locked when asked).
     */
    public function openAssignmentOf(Document $document, bool $lock = false): ?ReviewAssignment
    {
        return ReviewAssignment::query()
            ->whereIn('document_version_id', DocumentVersion::where('document_id', $document->id)->whereNull('replaced_at')->select('id'))
            ->whereNull('ended_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    /**
     * The first time the assigned reviewer opens the document, New becomes Ongoing.
     */
    public function markOpened(Document $document, User $user): void
    {
        $open = $this->openAssignmentOf($document);
        if ($open && $open->reviewer_id === $user->id && $open->opened_at === null) {
            $open->update(['opened_at' => now()]);
        }
    }

    /**
     * Return the document to its submitter because nobody allowed can take
     * it: the open assignment (if any) ends, the status becomes Returned to
     * Source, and the submitter is told why.
     */
    public function returnBySystem(Document $document, string $remark): void
    {
        if ($open = $this->openAssignmentOf($document)) {
            $this->end($open, ReviewAssignment::END_RETURNED_BY_SYSTEM);
        }

        $document->update(['status' => Document::STATUS_RETURNED, 'is_overdue' => false]);

        $this->audit->record(AuditLog::DOCUMENT_RETURNED_BY_SYSTEM, null, $document, details: $remark);
        $this->notifications->notify(
            $document->submitter_id,
            Notification::TYPE_RETURNED_BY_SYSTEM,
            "{$document->reference_number} was returned to you. {$remark}",
            $document,
            Notification::CHANNEL_BOTH,
        );
    }
}
