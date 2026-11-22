<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Reminders for reviews overdue by more than 5 working days. Sent at most
 * once a day per person per document, and only on working days.
 */
class OverdueReminderService
{
    private const TIMEZONE = 'Asia/Manila';

    public function __construct(
        private TatService $tat,
        private NotificationService $notifications,
    ) {}

    /**
     * Send today's reminders. Returns how many were sent (0 on a day that
     * isn't a working day).
     */
    public function sendDue(?Carbon $now = null): int
    {
        $now ??= now();
        if (! $this->tat->isWorkingDay($now)) {
            return 0;
        }

        $startOfToday = $now->copy()->setTimezone(self::TIMEZONE)->startOfDay()->utc();
        $sent = 0;

        $pending = Document::whereIn('status', [Document::STATUS_PENDING_L1, Document::STATUS_PENDING_L2, Document::STATUS_PENDING_L3])
            ->whereNotNull('assigned_at')
            ->orderBy('id')
            ->get();

        foreach ($pending as $document) {
            $days = $this->tat->workingDaysSinceAssignment($document, $now);
            if ($days <= TatService::OVERDUE_AFTER_DAYS) {
                continue;
            }

            $message = "{$document->reference_number} is overdue for review ({$days} working days).";

            foreach ($this->recipientsFor($document) as $userId) {
                $alreadyToday = Notification::where('user_id', $userId)
                    ->where('document_id', $document->id)
                    ->where('message', 'like', "{$document->reference_number} is overdue for review%")
                    ->where('created_at', '>=', $startOfToday)
                    ->exists();
                if ($alreadyToday) {
                    continue;
                }

                $this->notifications->notify($userId, $document, $message, email: true);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Level 1: the reviewer and the submitter. Level 2: the reviewer, the
     * submitter and the Division Chief (L3). Level 3: the Division Chief (the
     * reviewer) and the submitter.
     *
     * @return list<int>
     */
    private function recipientsFor(Document $document): array
    {
        $ids = [$document->assigned_reviewer_id, $document->submitted_by];

        if ($document->current_review_level === 2) {
            $ids[] = User::active()->where('role', User::ROLE_L3)->orderBy('id')->value('id');
        }

        return array_values(array_unique(array_filter($ids)));
    }
}
