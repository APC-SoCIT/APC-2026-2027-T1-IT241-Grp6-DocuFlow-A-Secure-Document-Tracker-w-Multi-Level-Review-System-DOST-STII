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
    public function __construct(
        private TatService $tat,
        private NotificationService $notifications,
        private OverdueService $overdue,
    ) {}

    /**
     * Mark which documents are overdue, then send today's reminders.
     * Returns how many reminders were sent (0 on a day that isn't a working day).
     */
    public function sendDue(?Carbon $now = null): int
    {
        $now ??= now();
        $this->overdue->refreshFlags($now);
        if (! $this->tat->isWorkingDay($now)) {
            return 0;
        }

        $startOfToday = $now->copy()->setTimezone(TatService::TIMEZONE)->startOfDay()->utc();
        $sent = 0;

        $overdue = Document::where('is_overdue', true)->with('openAssignment')->orderBy('id')->get();
        foreach ($overdue as $document) {
            $assignment = $document->openAssignment;
            $days = $this->tat->tatFor($assignment, $now);
            $message = "{$document->reference_number} is overdue for review ({$days} working days).";

            foreach ($this->recipientsFor($document) as $userId) {
                $alreadyToday = Notification::where('receiver_id', $userId)
                    ->where('document_id', $document->id)
                    ->where('type', Notification::TYPE_OVERDUE)
                    ->where('created_at', '>=', $startOfToday)
                    ->exists();
                if ($alreadyToday) {
                    continue;
                }

                $this->notifications->notify($userId, Notification::TYPE_OVERDUE, $message, $document, Notification::CHANNEL_BOTH);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * The reviewer holding it and the submitter. At Level 2 also the
     * Division Chief (L3), or their OIC while an OIC period is open.
     *
     * @return list<int>
     */
    private function recipientsFor(Document $document): array
    {
        $assignment = $document->openAssignment;
        $ids = [$assignment->reviewer_id, $document->submitter_id];

        if ($assignment->review_level === 2 && ($chief = User::activeDivisionChief())) {
            $ids[] = $chief->currentOic()?->id ?? $chief->id;
        }

        return array_values(array_unique(array_filter($ids)));
    }
}
