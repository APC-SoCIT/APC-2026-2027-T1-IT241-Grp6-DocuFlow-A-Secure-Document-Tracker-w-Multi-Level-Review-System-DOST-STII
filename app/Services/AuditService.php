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
     * @param  array<string, mixed>  $details
     */
    public function record(string $action, ?User $user, ?Document $document = null, array $details = []): AuditLog
    {
        return AuditLog::create([
            'user_id' => $user?->id,
            'document_id' => $document?->id,
            'action' => $action,
            'details' => $details ?: null,
        ]);
    }
}
