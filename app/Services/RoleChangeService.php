<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * UC-03.3: Assign User Role.
 */
class RoleChangeService
{
    // The roles an account can be changed to.
    public const ROLES = UserAccountService::ADDABLE_ROLES;

    public function __construct(
        private ReviewerTransferService $transfers,
        private DivisionChiefService $divisionChief,
        private NotificationService $notifications,
        private AuditService $audit,
    ) {}

    /**
     * Why this account's role can't be changed at all now, or null.
     */
    public function blockedReason(User $user): ?string
    {
        return match (true) {
            $user->isSuperAdmin() => 'Super Admin roles cannot be changed here.',
            ! $user->isActive() => "{$user->full_name}'s account is disabled. Reactivate it first.",
            $user->hasRole(Role::DIVISION_CHIEF) => AccountStatusService::DIVISION_CHIEF_CHANGES,
            $user->currentOic() !== null => "{$user->full_name} has an OIC. End the OIC period first.",
            $user->isOic() => "{$user->full_name} is an OIC. End the OIC period first.",
            default => null,
        };
    }

    /**
     * Why this account can't become the Division Chief (L3): its own
     * documents still in review or returned to it.
     */
    public function divisionChiefBlockedReason(User $user): ?string
    {
        $open = Document::where('submitter_id', $user->id)
            ->whereIn('status', [...Document::PENDING_BY_LEVEL, Document::STATUS_RETURNED])
            ->exists();

        return $open
            ? "{$user->full_name} has documents in review or returned to them. They can be made the Division Chief (L3) once those are finished."
            : null;
    }

    /**
     * Change the role. Documents waiting for the holder's review move to
     * $replacementId (one of the replacement options), or go back to their
     * submitters when nobody can take them. Making someone the Division
     * Chief also replaces the current one.
     *
     * @return array{moved: int, returned: int, handover: array{old: ?User, moved: int, returned: int}|null}
     *
     * @throws ValidationException
     */
    public function change(User $actor, User $user, string $roleName, ?int $replacementId): array
    {
        return DB::transaction(function () use ($actor, $user, $roleName, $replacementId) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $blocked = $this->blockedReason($user)
                ?? ($roleName === $user->roleName() ? 'Choose a different role.' : null)
                ?? ($roleName === Role::DIVISION_CHIEF ? $this->divisionChiefBlockedReason($user) : null);
            if ($blocked) {
                throw ValidationException::withMessages(['role' => $blocked]);
            }

            $oldLabel = $user->roleLabel();
            $oldName = $user->roleName();
            $waiting = $this->transfers->waitingFor($user, [1, 2]);
            $options = $this->transfers->replacementOptions($user, $waiting);
            $result = ['moved' => 0, 'returned' => 0, 'handover' => null];

            $replacement = null;
            if ($waiting->isNotEmpty() && $options->isNotEmpty()) {
                $replacement = $options->firstWhere('id', $replacementId)
                    ?? throw ValidationException::withMessages(['replacement_id' => $replacementId
                        ? AccountStatusService::REPLACEMENT_GONE
                        : 'Choose who takes the waiting documents.']);
            }

            $role = Role::where('name', $roleName)->firstOrFail();
            $user->update(['role_id' => $role->id]);

            if ($replacement) {
                $moved = $this->transfers->move($waiting, $replacement, ReviewAssignment::END_ROLE_CHANGED,
                    ReviewerTransferService::roleChangedText($replacement), permanent: true, actor: $actor);
                $result = [...$result, ...$moved];
            } elseif ($waiting->isNotEmpty()) {
                $result['returned'] = $this->transfers->returnAll($waiting);
            }

            $this->audit->record(AuditLog::ROLE_CHANGED, $actor, target: $user,
                old: ['role' => $oldName], new: ['role' => $roleName]);
            $this->notifications->notify($user, Notification::TYPE_ROLE_CHANGED,
                "Your role was changed from {$oldLabel} to {$user->fresh()->roleLabel()}.");

            if ($roleName === Role::DIVISION_CHIEF) {
                $result['handover'] = $this->divisionChief->handover($user, $actor);
            }

            return $result;
        });
    }
}
