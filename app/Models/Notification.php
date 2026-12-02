<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The app's own notification (not Laravel's database notification channel).
 * Unread while read_at is null.
 */
#[Fillable([
    'receiver_id',
    'document_id',
    'type',
    'message',
    'channel',
    'email_status',
    'read_at',
])]
class Notification extends Model
{
    public const TYPE_NEW_ASSIGNMENT = 'New assignment';

    public const TYPE_PROGRESS = 'Progress';

    public const TYPE_APPROVED = 'Approved';

    public const TYPE_RETURNED = 'Returned';

    public const TYPE_RETURN_NOTICE = 'Return notice';

    public const TYPE_CHANGES_COMPLETED = 'Changes completed';

    public const TYPE_OVERDUE = 'Overdue';

    public const TYPE_MOVED = 'Moved';

    public const TYPE_RETURNED_BY_SYSTEM = 'Returned by system';

    public const TYPE_ROLE_CHANGED = 'Role changed';

    public const TYPE_ACCOUNT_DISABLED = 'Account disabled';

    public const TYPE_ACCOUNT_REACTIVATED = 'Account reactivated';

    public const CHANNEL_BOTH = 'Both';

    public const CHANNEL_IN_SYSTEM_ONLY = 'In-system only';

    public const CHANNEL_EMAIL_ONLY = 'Email only';

    public const EMAIL_NOT_NEEDED = 'Not needed';

    public const EMAIL_PENDING = 'Pending';

    public const EMAIL_SENT = 'Sent';

    public const EMAIL_FAILED = 'Failed';

    // Only created_at.
    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
        ];
    }

    /**
     * Notifications the bell and the Notifications page show: not the
     * email-only ones.
     */
    public function scopeShownInSystem(Builder $query): void
    {
        $query->whereIn('channel', [self::CHANNEL_BOTH, self::CHANNEL_IN_SYSTEM_ONLY]);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'receiver_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
