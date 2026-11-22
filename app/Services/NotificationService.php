<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Notification;
use Illuminate\Support\Str;

/**
 * In-system notifications. No email is sent yet.
 */
class NotificationService
{
    // The notifications.message column holds 255 characters.
    private const MAX_LENGTH = 255;

    /**
     * Long messages (e.g. quoting a reviewer's remarks) are shortened; the
     * full text is on the document.
     *
     * @param  bool  $email  Whether this notification should also go out by
     *                       email. Recorded at each call site for when email
     *                       sending is added; nothing is emailed yet.
     */
    public function notify(int $userId, Document $document, string $message, bool $email = false): Notification
    {
        return $document->notifications()->create([
            'user_id' => $userId,
            'message' => Str::limit($message, self::MAX_LENGTH - 3),
        ]);
    }
}
