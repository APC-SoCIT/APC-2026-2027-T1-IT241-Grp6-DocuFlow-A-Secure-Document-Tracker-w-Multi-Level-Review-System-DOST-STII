<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\OicPeriod;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * There is one active Division Chief (L3). Making another account the
 * Division Chief (by adding it, changing its role, or reactivating a
 * previous one) disables the current one and moves every document waiting
 * for Level 3 review to the new one.
 */
class DivisionChiefService
{
    public function __construct(
        private ReviewerTransferService $transfers,
        private NotificationService $notifications,
        private AuditService $audit,
    ) {}

    /**
     * Documents waiting at Level 3 (with the Division Chief or their OIC).
     */
    public function waitingAtLevelThree(): int
    {
        return Document::where('status', Document::STATUS_PENDING_L3)->count();
    }

    /**
     * Hand the Division Chief's work to $new, who already has the Division
     * Chief role and is active. One transaction.
     *
     * @return array{old: ?User, moved: int, returned: int}
     */
    public function handover(User $new, User $actor): array
    {
        return DB::transaction(function () use ($new, $actor) {
            $old = User::active()->withRole(Role::DIVISION_CHIEF)->whereKeyNot($new->id)->first();

            if ($old) {
                $old->update(['status' => User::STATUS_DISABLED]);
                $this->audit->record(AuditLog::ACCOUNT_DISABLED, $actor, target: $old,
                    old: ['status' => User::STATUS_ACTIVE], new: ['status' => User::STATUS_DISABLED],
                    details: "Replaced as Division Chief (L3) by {$new->full_name}.");
                $this->notifications->notify($old, Notification::TYPE_ACCOUNT_DISABLED,
                    "Your DocuFlow account was disabled: {$new->full_name} is now the Division Chief (L3).",
                    channel: Notification::CHANNEL_EMAIL_ONLY);

                $this->endOicPeriodOf($old, $actor);
            }

            $documents = Document::where('status', Document::STATUS_PENDING_L3)->orderBy('id')->get();
            $result = $this->transfers->move($documents, $new, ReviewAssignment::END_NEW_DIVISION_CHIEF,
                ReviewerTransferService::newDivisionChiefText($new), permanent: true, actor: $actor);

            return ['old' => $old, ...$result];
        });
    }

    /**
     * The old Division Chief's open OIC period ends today; the OIC is told
     * that the documents they held moved.
     */
    private function endOicPeriodOf(User $old, User $actor): void
    {
        $period = $old->absences()->whereNull('end_date')->with('oic')->first();
        if (! $period instanceof OicPeriod) {
            return;
        }

        $period->update(['end_date' => today(TatService::TIMEZONE)->toDateString()]);
        $this->audit->record(AuditLog::OIC_ENDED, $actor, target: $old,
            new: ['oic_id' => $period->oic_id, 'end_date' => $period->end_date->toDateString()],
            details: "Ended because {$old->full_name} was replaced as Division Chief (L3).");
        $this->notifications->notify($period->oic, Notification::TYPE_MOVED,
            "Your OIC period for {$old->full_name} ended: the Division Chief (L3) was replaced, and the documents you held moved to the new Division Chief.");
    }
}
