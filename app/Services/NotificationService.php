<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Notification;
use App\Models\User;

/**
 * Notifications. In-system ones show in the bell; email is not sent yet, so
 * a notification that needs email waits with email_status "Pending" until
 * the email sender is added.
 */
class NotificationService
{
    /**
     * @param  string  $type  One of the Notification::TYPE_ constants.
     * @param  string  $channel  One of the Notification::CHANNEL_ constants.
     */
    public function notify(
        User|int $receiver,
        string $type,
        string $message,
        ?Document $document = null,
        string $channel = Notification::CHANNEL_IN_SYSTEM_ONLY,
    ): Notification {
        return Notification::create([
            'receiver_id' => $receiver instanceof User ? $receiver->id : $receiver,
            'document_id' => $document?->id,
            'type' => $type,
            'message' => $message,
            'channel' => $channel,
            'email_status' => $channel === Notification::CHANNEL_IN_SYSTEM_ONLY
                ? Notification::EMAIL_NOT_NEEDED
                : Notification::EMAIL_PENDING,
        ]);
    }
}
