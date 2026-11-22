<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One row of the audit trail. It also serves as a document's activity log
 * (the rows with that document_id). Rows are never updated or deleted.
 */
#[Fillable(['user_id', 'document_id', 'action', 'details'])]
class AuditLog extends Model
{
    public const LOGIN = 'login';
    public const LOGIN_BLOCKED = 'login_blocked';
    public const LOGOUT = 'logout';
    public const SESSION_EXPIRED = 'session_expired';
    public const DOCUMENT_SUBMITTED = 'document_submitted';
    public const DOCUMENT_RESUBMITTED = 'document_resubmitted';
    public const SUBMISSION_CANCELLED = 'submission_cancelled';
    public const CHANGES_MARKED_COMPLETED = 'changes_marked_completed';
    public const REVIEW_FORWARD = 'review_forward';
    public const REVIEW_ENDORSE = 'review_endorse';
    public const REVIEW_APPROVE = 'review_approve';
    public const REVIEW_RETURN = 'review_return';
    public const FILE_DOWNLOADED = 'file_downloaded';
    public const DOCUMENT_OPENED_BY_SUPER_ADMIN = 'document_opened_by_super_admin';
    public const REFERENCE_NUMBER_CHANGED = 'reference_number_changed';
    public const DUPLICATE_WARNING_IGNORED = 'duplicate_warning_ignored';

    // Only created_at, set by the server.
    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'details' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log rows cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Audit log rows cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
