<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Moving the documents waiting for one reviewer to another: when a role
 * changes, an account is disabled, the Division Chief is replaced, or an
 * Officer-in-Charge (OIC) period starts or ends. A document the new
 * reviewer may not review (they already reviewed it at another level) is
 * returned to its submitter by the system instead.
 */
class ReviewerTransferService
{
    public const NO_LONGER_AVAILABLE = 'The assigned reviewer is no longer available.';

    public function __construct(
        private AssignmentService $assignments,
        private NotificationService $notifications,
        private AuditService $audit,
    ) {}

    public static function roleChangedText(User $to): string
    {
        return "Moved to {$to->full_name} because the assigned reviewer's role changed.";
    }

    public static function disabledText(User $to): string
    {
        return "Moved to {$to->full_name} because the assigned reviewer's account was disabled.";
    }

    public static function newDivisionChiefText(User $to): string
    {
        return "Moved to {$to->full_name} because the Division Chief (L3) was replaced.";
    }

    public static function oicStartedText(User $oic, User $absent): string
    {
        return "Moved to {$oic->full_name} as Officer-in-Charge for {$absent->full_name}.";
    }

    public static function oicEndedText(User $to): string
    {
        return "Moved back to {$to->full_name} because the OIC period ended.";
    }

    /**
     * Documents whose open assignment is with this reviewer, at these levels.
     *
     * @param  list<int>  $levels
     * @return Collection<int, Document>
     */
    public function waitingFor(User $reviewer, array $levels = [1, 2, 3]): Collection
    {
        return Document::query()
            ->whereIn('status', Document::PENDING_BY_LEVEL)
            ->whereHas('openAssignment', fn ($a) => $a->where('reviewer_id', $reviewer->id)->whereIn('review_level', $levels))
            ->with('openAssignment')
            ->orderBy('id')
            ->get();
    }

    /**
     * Who can take the holder's waiting documents: active accounts with the
     * holder's reviewer role, not the holder, and not anyone who submitted
     * one of the documents (Self-Review Restriction).
     *
     * @param  Collection<int, Document>  $documents
     * @return Collection<int, User>
     */
    public function replacementOptions(User $holder, Collection $documents): Collection
    {
        return User::active()
            ->where('role_id', $holder->role_id)
            ->whereKeyNot($holder->id)
            ->whereNotIn('id', $documents->pluck('submitter_id')->unique()->all())
            ->orderBy('full_name')
            ->get();
    }

    /**
     * Move each document's open assignment to $to. A document $to may not
     * review is returned to its submitter by the system instead. With
     * $permanent (a disable, role change or Division Chief replacement), the
     * new reviewer also becomes the first reviewer where the old one was.
     * One transaction: if anything fails, nothing changes.
     *
     * @param  Collection<int, Document>  $documents
     * @return array{moved: int, returned: int}
     */
    public function move(
        Collection $documents,
        User $to,
        string $endReason,
        string $historyText,
        ?User $covered = null,
        bool $permanent = false,
        ?User $actor = null,
    ): array {
        return DB::transaction(function () use ($documents, $to, $endReason, $historyText, $covered, $permanent, $actor) {
            $moved = 0;
            $returned = 0;

            foreach ($documents as $document) {
                $document = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
                $open = $this->assignments->openAssignmentOf($document, lock: true);
                if ($open === null) {
                    continue;
                }

                if (! $this->assignments->canReview($to, $document)) {
                    $this->assignments->returnBySystem($document, AssignmentService::alreadyReviewedRemark($to));
                    $returned++;

                    continue;
                }

                $from = $open->reviewer;
                $level = $open->review_level;
                $this->assignments->end($open, $endReason);
                $this->assignments->assign($open->version, $level, $to, $covered,
                    message: "{$document->reference_number} was moved to you for Level {$level} review.");

                if ($permanent && $document->first_reviewer_id === $from->id) {
                    $document->update(['first_reviewer_id' => $to->id]);
                }

                $this->audit->record(AuditLog::DOCUMENT_MOVED, $actor, $document, $from,
                    old: ['reviewer_id' => $from->id],
                    new: ['reviewer_id' => $to->id],
                    details: $historyText);

                $hasLinks = $open->version->attachments->contains(fn ($a) => $a->isLink());
                $this->notifications->notify($document->submitter_id, Notification::TYPE_MOVED,
                    "{$historyText} ({$document->reference_number})"
                        .($hasLinks ? " Please give {$to->full_name} Commenter access to the Google Workspace file." : ''),
                    $document);
                $moved++;
            }

            return ['moved' => $moved, 'returned' => $returned];
        });
    }

    /**
     * Return each document to its submitter: nobody else can take it.
     *
     * @param  Collection<int, Document>  $documents
     */
    public function returnAll(Collection $documents): int
    {
        return DB::transaction(function () use ($documents) {
            $returned = 0;
            foreach ($documents as $document) {
                $document = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();
                if ($this->assignments->openAssignmentOf($document, lock: true)) {
                    $this->assignments->returnBySystem($document, self::NO_LONGER_AVAILABLE);
                    $returned++;
                }
            }

            return $returned;
        });
    }
}
