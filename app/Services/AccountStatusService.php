<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * UC-03.4: Disable / Reactivate User Account.
 */
class AccountStatusService
{
    public const DIVISION_CHIEF_CHANGES = 'The Division Chief (L3) changes only when another account is made the Division Chief (L3) or a previous one is reactivated.';

    public const REPLACEMENT_GONE = 'The selected replacement is no longer active. Please select another.';

    public function __construct(
        private ReviewerTransferService $transfers,
        private DivisionChiefService $divisionChief,
        private NotificationService $notifications,
        private AuditService $audit,
    ) {}

    /**
     * Why this account can't be disabled now, or null when it can.
     */
    public function disableBlockedReason(User $user): ?string
    {
        return match (true) {
            $user->isSuperAdmin() => 'Super Admin accounts cannot be disabled.',
            ! $user->isActive() => "{$user->full_name}'s account is already disabled.",
            $user->hasRole(Role::DIVISION_CHIEF) => self::DIVISION_CHIEF_CHANGES,
            $user->currentOic() !== null => "{$user->full_name} has an OIC. End the OIC period first.",
            $user->isOic() => "{$user->full_name} is an OIC. End the OIC period first.",
            default => null,
        };
    }

    /**
     * Disable the account. Documents waiting for its review move to
     * $replacementId (one of the replacement options), or, when nobody can
     * take them, go back to their submitters.
     *
     * @return array{moved: int, returned: int}
     *
     * @throws ValidationException When the reason or the replacement is missing or no longer valid.
     */
    public function disable(User $actor, User $user, string $reason, ?int $replacementId): array
    {
        return DB::transaction(function () use ($actor, $user, $reason, $replacementId) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($blocked = $this->disableBlockedReason($user)) {
                throw ValidationException::withMessages(['reason' => $blocked]);
            }

            $waiting = $this->transfers->waitingFor($user, [1, 2]);
            $options = $this->transfers->replacementOptions($user, $waiting);
            $result = ['moved' => 0, 'returned' => 0];

            $user->update(['status' => User::STATUS_DISABLED]);

            if ($waiting->isNotEmpty() && $options->isNotEmpty()) {
                $replacement = $options->firstWhere('id', $replacementId)
                    ?? throw ValidationException::withMessages(['replacement_id' => $replacementId ? self::REPLACEMENT_GONE : 'Choose who takes the waiting documents.']);
                $result = $this->transfers->move($waiting, $replacement, ReviewAssignment::END_ACCOUNT_DISABLED,
                    ReviewerTransferService::disabledText($replacement), permanent: true, actor: $actor);
            } elseif ($waiting->isNotEmpty()) {
                $result['returned'] = $this->transfers->returnAll($waiting);
            }

            $this->audit->record(AuditLog::ACCOUNT_DISABLED, $actor, target: $user,
                old: ['status' => User::STATUS_ACTIVE], new: ['status' => User::STATUS_DISABLED],
                details: $reason);
            $this->notifications->notify($user, Notification::TYPE_ACCOUNT_DISABLED,
                'Your DocuFlow account was disabled.', channel: Notification::CHANNEL_EMAIL_ONLY);

            return $result;
        });
    }

    /**
     * Reactivate the account with its role (it can't change while
     * disabled). Documents that were moved or returned stay where they are.
     * A previous Division Chief comes back as the Division Chief: the
     * current one is disabled and the Level 3 documents move back.
     *
     * @return array{old: ?User, moved: int, returned: int}|null The handover, for a Division Chief.
     */
    public function reactivate(User $actor, User $user): ?array
    {
        return DB::transaction(function () use ($actor, $user) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($user->isSuperAdmin() || $user->isActive()) {
                throw ValidationException::withMessages(['status' => $user->isSuperAdmin()
                    ? 'Super Admin accounts cannot be reactivated here.'
                    : "{$user->full_name}'s account is already active."]);
            }

            $user->update(['status' => User::STATUS_ACTIVE]);
            $this->audit->record(AuditLog::ACCOUNT_REACTIVATED, $actor, target: $user,
                old: ['status' => User::STATUS_DISABLED], new: ['status' => User::STATUS_ACTIVE]);
            $this->notifications->notify($user, Notification::TYPE_ACCOUNT_REACTIVATED,
                "Your DocuFlow account was reactivated. Your role is {$user->roleLabel()}.",
                channel: Notification::CHANNEL_BOTH);

            return $user->hasRole(Role::DIVISION_CHIEF) ? $this->divisionChief->handover($user, $actor) : null;
        });
    }
}
