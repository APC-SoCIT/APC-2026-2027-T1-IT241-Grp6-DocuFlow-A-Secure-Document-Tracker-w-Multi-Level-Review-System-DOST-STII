<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\User;

/**
 * Writes the audit trail. Called inside the same transaction as the change it
 * records, so a failed action leaves no audit row behind.
 */
class AuditService
{
    /**
     * @param  string  $action  One of the AuditLog constants.
     * @param  User|null  $actor  Who did it; null for the system or an unknown account.
     * @param  User|null  $target  The account the action was about.
     * @param  array<string, mixed>|null  $old  Values before the change.
     * @param  array<string, mixed>|null  $new  Values after the change.
     * @param  string|null  $details  A reason, a note, or what happened, in words.
     */
    public function record(
        string $action,
        ?User $actor,
        ?Document $document = null,
        ?User $target = null,
        ?array $old = null,
        ?array $new = null,
        ?string $details = null,
    ): AuditLog {
        return AuditLog::create([
            'actor_id' => $actor?->id,
            // The actor's role at this moment: it stays right after a role change.
            'actor_role_id' => $actor?->role_id,
            'target_user_id' => $target?->id,
            'document_id' => $document?->id,
            'action' => $action,
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'details' => filled($details) ? $details : null,
        ]);
    }
}
