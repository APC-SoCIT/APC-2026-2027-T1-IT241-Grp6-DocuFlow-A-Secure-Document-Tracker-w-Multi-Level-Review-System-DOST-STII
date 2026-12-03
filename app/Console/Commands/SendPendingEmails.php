<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Services\EmailSender;
use Illuminate\Console\Command;

/**
 * Run by hand, e.g. after the mail server was down or its settings were wrong.
 */
class SendPendingEmails extends Command
{
    private const DAYS = 7;

    protected $signature = 'docuflow:send-pending-emails {--force : Send without asking}';

    protected $description = 'Send the emails of the last 7 days that are still pending or failed';

    public function handle(EmailSender $emails): int
    {
        if (! $emails->isOn()) {
            $this->error('Emails are turned off. Check DOCUFLOW_SEND_EMAILS and MAIL_MAILER.');

            return self::FAILURE;
        }

        $waiting = $emails->waiting()->where('created_at', '>=', now()->subDays(self::DAYS))->orderBy('id')->get();
        $count = $waiting->count();
        $this->info($count.($count === 1 ? ' email' : ' emails').' to send.');

        if ($count === 0 || (! $this->option('force') && ! $this->confirm('Send now?'))) {
            return self::SUCCESS;
        }

        $sent = $waiting->filter(fn (Notification $notification) => $emails->send($notification))->count();
        $this->info("Sent {$sent}, failed ".($count - $sent).'.');

        return $sent === $count ? self::SUCCESS : self::FAILURE;
    }
}
