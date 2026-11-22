<?php

namespace App\Console\Commands;

use App\Services\OverdueReminderService;
use Illuminate\Console\Command;

/**
 * Runs daily (see routes/console.php). Safe to run by hand: nobody gets a
 * second reminder for the same document on the same day.
 */
class SendOverdueReminders extends Command
{
    protected $signature = 'docuflow:overdue-reminders';

    protected $description = 'Remind reviewers and submitters about reviews overdue by more than 5 working days';

    public function handle(OverdueReminderService $reminders): int
    {
        $sent = $reminders->sendDue();
        $this->info("Sent {$sent} overdue ".($sent === 1 ? 'reminder' : 'reminders').'.');

        return self::SUCCESS;
    }
}
