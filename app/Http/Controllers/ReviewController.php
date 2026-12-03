<?php

namespace App\Http\Controllers;

use App\Exceptions\ActionBlocked;
use App\Models\Document;
use App\Services\AssignmentService;
use App\Services\WorkflowService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * UC-03: Review Document. L1 = Return or Forward, L2 = Return or Endorse,
 * L3 = Return or Approve.
 */
class ReviewController extends Controller
{
    public function __construct(
        private WorkflowService $workflow,
        private AssignmentService $assignments,
    ) {}

    /**
     * Record the assigned reviewer's decision on a document.
     */
    public function store(Request $request, Document $document): RedirectResponse
    {
        $reviewer = $request->user();

        // Self-Review Restriction: never review your own submission.
        if ($document->submitter_id === $reviewer->id) {
            $this->deny("Self-Review Restriction: you can't review {$document->reference_number} because you submitted it.");
        }

        // Already acted on (e.g. in another tab), returned, cancelled, moved, or never theirs.
        if (! $this->workflow->isAwaitingReviewBy($document, $reviewer)) {
            $this->deny(WorkflowService::NO_LONGER_WAITING);
        }

        $level = $this->assignments->openAssignmentOf($document)->review_level;
        $validated = $request->validate([
            'action' => ['required', Rule::in($this->workflow->actionsFor($level))],
            // Every action needs the reviewer's official remarks.
            'remarks' => ['required', 'string', 'max:5000'],
            'l2_reviewer_id' => [
                'exclude_unless:action,'.WorkflowService::ACTION_FORWARD,
                'bail',
                'required',
                'integer',
                Rule::notIn([$reviewer->id, $document->submitter_id]),
            ],
            'mark_for_ai' => ['boolean'],
        ], [
            'action.in' => 'That action is not available at this review level.',
            'remarks.required' => 'Add your official remarks. When you return a document, they tell the Document Source what to change.',
            'l2_reviewer_id.required' => 'Select a Section Head (L2) to forward to.',
            'l2_reviewer_id.not_in' => 'Self-Review Restriction: you cannot forward a document to yourself or its submitter.',
        ]);

        // The service checks again with the document locked, and that the
        // next reviewer is still active and allowed.
        try {
            $message = $this->workflow->review(
                $document,
                $reviewer,
                $validated['action'],
                $validated['remarks'],
                isset($validated['l2_reviewer_id']) ? (int) $validated['l2_reviewer_id'] : null,
                (bool) ($validated['mark_for_ai'] ?? false),
            );
        } catch (ActionBlocked $blocked) {
            $this->deny($blocked->getMessage());
        }

        // A returned document (by the reviewer or, on Endorse, by the system) is not good news.
        $status = $document->refresh()->status;
        [$title, $reason] = [...explode(': ', rtrim($message, '.'), 2), null];

        return redirect()->route('reviews.index')->with(
            $status === Document::STATUS_RETURNED ? 'info' : 'success',
            "{$title}\n".($reason ? "{$reason}. " : '')."Now {$status}",
        );
    }
}
