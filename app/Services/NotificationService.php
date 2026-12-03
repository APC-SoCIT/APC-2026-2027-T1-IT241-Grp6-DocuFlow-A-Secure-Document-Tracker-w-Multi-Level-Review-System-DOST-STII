<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

/**
 * Notifications. In-system ones show in the bell; the ones that need email
 * are emailed right away.
 */
class NotificationService
{
    public function __construct(private EmailSender $emails) {}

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
        $notification = Notification::create([
            'receiver_id' => $receiver instanceof User ? $receiver->id : $receiver,
            'document_id' => $document?->id,
            'type' => $type,
            'message' => $message,
            'channel' => $channel,
            'email_status' => $channel === Notification::CHANNEL_IN_SYSTEM_ONLY
                ? Notification::EMAIL_NOT_NEEDED
                : Notification::EMAIL_PENDING,
        ]);

        // Only once everything is saved, and after the page has been sent, so
        // nobody waits for the mail server.
        if ($channel !== Notification::CHANNEL_IN_SYSTEM_ONLY && $this->emails->isOn()) {
            DB::afterCommit(fn () => defer(fn () => $this->emails->send($notification))->always());
        }

        return $notification;
    }
}
