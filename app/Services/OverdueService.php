<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Carbon;

/**
 * Keeps documents.is_overdue right: a document in review whose open
 * assignment's TAT is more than 5 working days is overdue; every other
 * document is not. Run by the daily check, and right after the Holiday
 * Calendar or the working days change.
 */
class OverdueService
{
    public function __construct(private TatService $tat) {}

    /**
     * @return int How many documents are overdue now.
     */
    public function refreshFlags(?Carbon $at = null): int
    {
        $this->tat->flush();

        $overdueIds = Document::whereIn('status', Document::PENDING_BY_LEVEL)
            ->with('openAssignment')
            ->get()
            ->filter(fn (Document $d) => $d->openAssignment && $this->tat->isOverdueAssignment($d->openAssignment, $at))
            ->modelKeys();

        Document::whereKey($overdueIds)->where('is_overdue', false)->update(['is_overdue' => true]);
        Document::whereKeyNot($overdueIds)->where('is_overdue', true)->update(['is_overdue' => false]);

        return count($overdueIds);
    }
}
