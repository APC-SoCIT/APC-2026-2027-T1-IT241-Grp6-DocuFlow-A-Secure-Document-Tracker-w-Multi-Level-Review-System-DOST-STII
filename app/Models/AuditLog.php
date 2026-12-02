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
#[Fillable([
    'actor_id',
    'target_user_id',
    'document_id',
    'actor_role_id',
    'action',
    'old_values',
    'new_values',
    'details',
])]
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

    public const DOCUMENT_MOVED = 'document_moved';

    public const DOCUMENT_RETURNED_BY_SYSTEM = 'document_returned_by_system';

    public const AUDIT_TRAIL_EXPORTED = 'audit_trail_exported';

    public const ACCOUNT_ADDED = 'account_added';

    public const ACCOUNT_EDITED = 'account_edited';

    public const ACCOUNT_DISABLED = 'account_disabled';

    public const ACCOUNT_REACTIVATED = 'account_reactivated';

    public const ROLE_CHANGED = 'role_changed';

    public const OIC_ASSIGNED = 'oic_assigned';

    public const OIC_ENDED = 'oic_ended';

    public const HOLIDAY_ADDED = 'holiday_added';

    public const HOLIDAY_EDITED = 'holiday_edited';

    public const HOLIDAY_REMOVED = 'holiday_removed';

    public const WORKING_DAYS_CHANGED = 'working_days_changed';

    public const AI_KNOWLEDGE_APPROVED = 'ai_knowledge_approved';

    public const AI_KNOWLEDGE_REJECTED = 'ai_knowledge_rejected';

    public const AI_KNOWLEDGE_EDITED = 'ai_knowledge_edited';

    public const AI_KNOWLEDGE_DISABLED = 'ai_knowledge_disabled';

    public const AI_KNOWLEDGE_ENABLED = 'ai_knowledge_enabled';

    public const AI_SETTINGS_CHANGED = 'ai_settings_changed';

    // How each action reads in the Audit Trail.
    public const LABELS = [
        self::LOGIN => 'Logged in',
        self::LOGIN_BLOCKED => 'Login blocked',
        self::LOGOUT => 'Logged out',
        self::SESSION_EXPIRED => 'Session expired',
        self::DOCUMENT_SUBMITTED => 'Submitted a document',
        self::DOCUMENT_RESUBMITTED => 'Resubmitted a document',
        self::SUBMISSION_CANCELLED => 'Cancelled a submission',
        self::CHANGES_MARKED_COMPLETED => 'Marked changes completed',
        self::REVIEW_FORWARD => 'Forwarded a document',
        self::REVIEW_ENDORSE => 'Endorsed a document',
        self::REVIEW_APPROVE => 'Approved a document',
        self::REVIEW_RETURN => 'Returned a document',
        self::FILE_DOWNLOADED => 'Downloaded a file',
        self::DOCUMENT_OPENED_BY_SUPER_ADMIN => 'Opened a document',
        self::REFERENCE_NUMBER_CHANGED => 'Reference number changed',
        self::DUPLICATE_WARNING_IGNORED => 'Submitted despite a warning',
        self::DOCUMENT_MOVED => 'Document moved to another reviewer',
        self::DOCUMENT_RETURNED_BY_SYSTEM => 'Document returned by the system',
        self::AUDIT_TRAIL_EXPORTED => 'Exported the audit trail',
        self::ACCOUNT_ADDED => 'Added an account',
        self::ACCOUNT_EDITED => 'Edited an account',
        self::ACCOUNT_DISABLED => 'Disabled an account',
        self::ACCOUNT_REACTIVATED => 'Reactivated an account',
        self::ROLE_CHANGED => 'Changed a role',
        self::OIC_ASSIGNED => 'Assigned an OIC',
        self::OIC_ENDED => 'Ended an OIC period',
        self::HOLIDAY_ADDED => 'Added a non-working day',
        self::HOLIDAY_EDITED => 'Edited a non-working day',
        self::HOLIDAY_REMOVED => 'Removed a non-working day',
        self::WORKING_DAYS_CHANGED => 'Changed the working days',
        self::AI_KNOWLEDGE_APPROVED => 'Approved an AI knowledge entry',
        self::AI_KNOWLEDGE_REJECTED => 'Rejected an AI knowledge entry',
        self::AI_KNOWLEDGE_EDITED => 'Edited an AI knowledge entry',
        self::AI_KNOWLEDGE_DISABLED => 'Disabled an AI knowledge entry',
        self::AI_KNOWLEDGE_ENABLED => 'Enabled an AI knowledge entry',
        self::AI_SETTINGS_CHANGED => 'Changed the AI settings',
    ];

    public function label(): string
    {
        return self::LABELS[$this->action] ?? $this->action;
    }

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
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log rows cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Audit log rows cannot be deleted.'));
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * The account the action was about (e.g. an account that was disabled).
     */
    public function targetUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    /**
     * The actor's role when the action happened.
     */
    public function actorRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'actor_role_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
