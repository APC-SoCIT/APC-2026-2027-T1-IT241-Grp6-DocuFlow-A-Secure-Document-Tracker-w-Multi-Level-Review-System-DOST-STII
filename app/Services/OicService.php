<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\OicPeriod;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * UC-03.3 A4 and A5: Officer-in-Charge (OIC) periods. While a reviewer's OIC
 * period is open, the documents waiting for them, and new ones, go to the
 * OIC, except a document the OIC already reviewed at a lower level: that
 * one stays with the absent reviewer, so that each level is reviewed by a
 * different person.
 */
class OicService
{
    public const NO_AVAILABLE_OIC = 'No available OIC';

    public function __construct(
        private ReviewerTransferService $transfers,
        private AssignmentService $assignments,
        private NotificationService $notifications,
        private AuditService $audit,
    ) {}

    /**
     * Why this account can't get an OIC now, or null when it can.
     */
    public function assignBlockedReason(User $absent): ?string
    {
        return match (true) {
            ! $absent->isActive() || ! $absent->isReviewer() => 'Only an active Immediate Supervisor (L1), Section Head (L2) or Division Chief (L3) can have an OIC.',
            $absent->currentOic() !== null => "{$absent->full_name} already has an OIC.",
            $absent->isOic() => "{$absent->full_name} is an OIC. End that OIC period first.",
            default => null,
        };
    }

    /**
     * The documents waiting for the absent reviewer, at any level.
     *
     * @return Collection<int, Document>
     */
    public function waitingFor(User $absent): Collection
    {
        return $this->transfers->waitingFor($absent);
    }

    /**
     * Who can be the OIC: active Immediate Supervisors and Section Heads
     * (never the Division Chief), not the absent reviewer, not anyone who
     * submitted one of the waiting documents, not anyone who has an OIC.
     *
     * @param  Collection<int, Document>  $waiting
     * @return Collection<int, User>
     */
    public function oicOptions(User $absent, Collection $waiting): Collection
    {
        return User::active()
            ->whereHas('role', fn ($r) => $r->whereIn('name', [Role::IMMEDIATE_SUPERVISOR, Role::SECTION_HEAD]))
            ->whereKeyNot($absent->id)
            ->whereNotIn('id', $waiting->pluck('submitter_id')->unique()->all())
            ->whereDoesntHave('absences', fn ($a) => $a->whereNull('end_date'))
            ->orderBy('full_name')
            ->get();
    }

    /**
     * How many of the waiting documents this OIC may not take (they
     * already reviewed them at a lower level).
     *
     * @param  Collection<int, Document>  $waiting
     */
    public function staying(User $oic, Collection $waiting): int
    {
        return $waiting->reject(fn (Document $d) => $this->assignments->canReview($oic, $d))->count();
    }

    /**
     * Start the OIC period today and move the waiting documents the OIC
     * may review.
     *
     * @return array{period: OicPeriod, moved: int, stayed: int}
     *
     * @throws ValidationException
     */
    public function assign(User $actor, User $absent, ?int $oicId, string $reason): array
    {
        return DB::transaction(function () use ($actor, $absent, $oicId, $reason) {
            $absent = User::whereKey($absent->id)->lockForUpdate()->firstOrFail();
            if ($blocked = $this->assignBlockedReason($absent)) {
                throw ValidationException::withMessages(['oic_id' => $blocked]);
            }

            $waiting = $this->waitingFor($absent);
            $options = $this->oicOptions($absent, $waiting);
            if ($options->isEmpty()) {
                throw ValidationException::withMessages(['oic_id' => self::NO_AVAILABLE_OIC]);
            }
            $oic = $options->firstWhere('id', $oicId)
                ?? throw ValidationException::withMessages(['oic_id' => $oicId
                    ? 'The selected OIC is no longer available. Please select another.'
                    : 'Choose the OIC.']);

            $period = $absent->absences()->create([
                'oic_id' => $oic->id,
                'reason' => $reason,
                'start_date' => today(TatService::TIMEZONE)->toDateString(),
            ]);

            $movable = $waiting->filter(fn (Document $d) => $this->assignments->canReview($oic, $d));
            $result = $this->transfers->move($movable, $oic, ReviewAssignment::END_OIC_STARTED,
                ReviewerTransferService::oicStartedText($oic, $absent), covered: $absent, actor: $actor);

            $this->audit->record(AuditLog::OIC_ASSIGNED, $actor, target: $absent,
                new: ['oic_id' => $oic->id, 'oic' => $oic->full_name, 'start_date' => $period->start_date->toDateString()],
                details: $reason);
            $this->notifications->notify($oic, Notification::TYPE_NEW_ASSIGNMENT,
                "You are now the OIC for {$absent->full_name} until the OIC period ends.", channel: Notification::CHANNEL_BOTH);
            $this->notifications->notify($absent, Notification::TYPE_MOVED,
                "{$oic->full_name} is your OIC. {$result['moved']} waiting ".($result['moved'] === 1 ? 'document' : 'documents').' moved to them.');

            return ['period' => $period, 'moved' => $result['moved'], 'stayed' => $waiting->count() - $result['moved']];
        });
    }

    /**
     * The documents the OIC still holds for the absent reviewer.
     *
     * @return Collection<int, Document>
     */
    public function heldByOic(OicPeriod $period): Collection
    {
        return Document::query()
            ->whereIn('status', Document::PENDING_BY_LEVEL)
            ->whereHas('openAssignment', fn ($a) => $a
                ->where('reviewer_id', $period->oic_id)
                ->where('covered_reviewer_id', $period->absent_reviewer_id))
            ->orderBy('id')
            ->get();
    }

    /**
     * End the OIC period today; the documents the OIC still holds for the
     * absent reviewer go back to them. The OIC's past decisions stay.
     *
     * @return array{moved: int, returned: int}
     */
    public function end(User $actor, User $absent): array
    {
        return DB::transaction(function () use ($actor, $absent) {
            $period = $absent->absences()->whereNull('end_date')->with('oic')->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['oic_id' => "{$absent->full_name} has no open OIC period."]);

            $period->update(['end_date' => today(TatService::TIMEZONE)->toDateString()]);
            $held = $this->heldByOic($period);
            $result = $this->transfers->move($held, $absent, ReviewAssignment::END_OIC_ENDED,
                ReviewerTransferService::oicEndedText($absent), actor: $actor);

            $this->audit->record(AuditLog::OIC_ENDED, $actor, target: $absent,
                new: ['oic_id' => $period->oic_id, 'oic' => $period->oic->full_name, 'end_date' => $period->end_date->toDateString()]);
            $this->notifications->notify($period->oic, Notification::TYPE_MOVED,
                "Your OIC period for {$absent->full_name} ended. {$result['moved']} waiting ".($result['moved'] === 1 ? 'document' : 'documents')." went back to {$absent->full_name}.");

            return $result;
        });
    }
}
