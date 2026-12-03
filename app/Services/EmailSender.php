<?php

namespace App\Services;

use App\Mail\NotificationMail;
use App\Models\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails notifications. A failed email never reaches the person working in
 * DocuFlow: the in-system notification stays, and the email can be sent
 * again with docuflow:send-pending-emails.
 */
class EmailSender
{
    // Demo addresses can never receive mail.
    private const DEMO_DOMAIN = '@docuflow.test';

    /**
     * Whether emails really go out: not while seeding, and not while the
     * mailer only writes them to the log.
     */
    public function isOn(): bool
    {
        return (bool) config('docuflow.send_emails') && config('mail.default') !== 'log';
    }

    /**
     * Notifications still to be emailed, to addresses that can receive mail.
     *
     * @return Builder<Notification>
     */
    public function waiting(): Builder
    {
        return Notification::query()
            ->whereIn('email_status', [Notification::EMAIL_PENDING, Notification::EMAIL_FAILED])
            ->whereHas('receiver', fn (Builder $q) => $q->whereRaw('lower(email) not like ?', ['%'.self::DEMO_DOMAIN]));
    }

    /**
     * Email this notification, if it needs to be. Never throws.
     *
     * @return bool Whether it was sent.
     */
    public function send(Notification $notification): bool
    {
        if (! $this->isOn()) {
            return false;
        }

        try {
            $notification = $this->waiting()->with(['receiver', 'document'])->find($notification->id);
            if (! $notification) {
                return false;
            }

            Mail::to($notification->receiver->email)->send(new NotificationMail($notification));
            $notification->update(['email_status' => Notification::EMAIL_SENT]);

            return true;
        } catch (Throwable $e) {
            // Not the error's own message: it can hold email addresses.
            Log::warning("Notification {$notification?->id} could not be emailed: ".$e::class." ({$e->getCode()})");
            rescue(fn () => $notification?->update(['email_status' => Notification::EMAIL_FAILED]), report: false);

            return false;
        }
    }
}
