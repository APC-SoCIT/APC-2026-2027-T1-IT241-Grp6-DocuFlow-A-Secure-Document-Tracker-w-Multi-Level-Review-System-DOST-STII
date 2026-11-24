<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\User;
use App\Services\AuditService;
use App\Services\DashboardService;
use App\Services\TatService;
use App\Services\WorkflowService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Document lists, the document (review) screen, and access to uploaded files.
 */
class DocumentController extends Controller
{
    /**
     * Activity log rows the history shows as system records. A submission
     * row only counts when it sent a cancelled document again.
     */
    private const SYSTEM_RECORDS = [
        AuditLog::SUBMISSION_CANCELLED,
        AuditLog::REFERENCE_NUMBER_CHANGED,
        AuditLog::DOCUMENT_SUBMITTED,
        AuditLog::DOCUMENT_RESUBMITTED,
        AuditLog::CHANGES_MARKED_COMPLETED,
    ];

    public function __construct(
        private WorkflowService $workflow,
        private TatService $tat,
        private AuditService $audit,
        private DashboardService $dashboard,
    ) {}

    /**
     * My documents: what this account submitted, or what is assigned to it
     * or was reviewed by it, newest Date Submitted first, under a summary.
     * The Super Admin has no documents of their own: All Documents instead.
     */
    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        if ($user->isSuperAdmin()) {
            return redirect()->route('documents.all', $request->query());
        }
        $filters = $this->filtersFrom($request);

        $documents = $this->filteredDocuments($user, $filters, mineOnly: true)
            ->with('assignedReviewer:id,name')
            ->latest('submitted_at')
            ->get();

        return Inertia::render('Documents/Index', [
            'summary' => $this->dashboard->myDocuments($user),
            'documents' => $documents->map(fn (Document $d) => $this->listRow($d)),
            'filters' => (object) $filters,
            'statusOptions' => Document::STATUS_LABELS,
            'canFilterByRole' => $this->canFilterByRole($user),
        ]);
    }

    /**
     * Quick results for the search box in the header: the same filters and
     * access rules as My documents, newest first, a handful at a time.
     */
    public function search(Request $request): JsonResponse
    {
        $user = $request->user();

        $documents = $this->filteredDocuments($user, $this->filtersFrom($request))
            ->latest('submitted_at')
            ->limit(6)
            ->get();

        return response()->json([
            'documents' => $documents->map(fn (Document $d) => [
                'id' => $d->id,
                'reference_number' => $d->reference_number,
                'document_type' => $d->typeLabel(),
                'status' => $d->status,
                'submitted_at' => $d->submitted_at,
            ]),
        ]);
    }

    private function canFilterByRole(User $user): bool
    {
        return in_array($user->role, [User::ROLE_L1, User::ROLE_L2], true);
    }

    /**
     * The list filters from the query string, without empty values. The role
     * filter only applies to L1 and L2.
     *
     * @return array<string, string>
     */
    private function filtersFrom(Request $request): array
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(array_keys(Document::STATUS_LABELS))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'role' => ['nullable', Rule::in(['submitted', 'assigned'])],
        ]);
        if (! $this->canFilterByRole($request->user())) {
            unset($filters['role']);
        }

        return array_filter($filters, fn ($value) => $value !== null && $value !== '');
    }

    /**
     * Documents this account may see (or, with $mineOnly, only its own: My
     * documents), narrowed by the filters. Search looks at the reference
     * number and the document type (including a typed "Other").
     *
     * @param  array<string, string>  $filters
     */
    private function filteredDocuments(User $user, array $filters, bool $mineOnly = false): Builder
    {
        return Document::query()
            ->when($mineOnly, fn (Builder $q) => $q->mine($user), fn (Builder $q) => $q->visibleTo($user))
            ->when($filters['search'] ?? null, fn (Builder $q, string $search) => $q->where(fn (Builder $q) => $q
                ->where('reference_number', 'like', "%{$search}%")
                ->orWhere('document_type', 'like', "%{$search}%")
                ->orWhere('document_type_other', 'like', "%{$search}%")))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            // Date Submitted range, whole days in Philippine time.
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q
                ->where('submitted_at', '>=', Carbon::parse($from, 'Asia/Manila')->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q
                ->where('submitted_at', '<=', Carbon::parse($to, 'Asia/Manila')->endOfDay()->utc()))
            ->when(($filters['role'] ?? null) === 'submitted', fn (Builder $q) => $q->where('submitted_by', $user->id))
            ->when(($filters['role'] ?? null) === 'assigned', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('assigned_reviewer_id', $user->id)
                ->orWhere(fn (Builder $q) => $q->reviewedBy($user))));
    }

    /**
     * Review queue: documents assigned to this reviewer and waiting for
     * their review, oldest assignment first (TAT counts from assignment).
     */
    public function reviewQueue(Request $request): Response
    {
        $user = $request->user();
        if (! $user->isReviewer()) {
            $this->deny($user->isSuperAdmin()
                ? 'Only reviewers have a Review queue.'
                : 'Only reviewers have a Review queue. Your submissions are in My documents.');
        }

        $documents = Document::with('assignedReviewer:id,name')
            ->where('assigned_reviewer_id', $request->user()->id)
            ->whereIn('status', [Document::STATUS_PENDING_L1, Document::STATUS_PENDING_L2, Document::STATUS_PENDING_L3])
            ->orderBy('assigned_at')
            ->get();

        return Inertia::render('Reviews/Index', [
            'summary' => $this->dashboard->reviewQueue($user),
            // The Division Chief also sees how much each L1 and L2 has waiting.
            'workload' => $user->role === User::ROLE_L3 ? $this->dashboard->workload() : null,
            'documents' => $documents->map(fn (Document $d) => $this->listRow($d)),
        ]);
    }

    /**
     * All Documents, for the Division Chief (L3) and the Super Admin. The
     * counts cover every document that matches the filters; the list shows
     * what this account can open (for the L3, documents that reached Level 3).
     */
    public function all(Request $request): Response
    {
        $user = $request->user();
        if (! in_array($user->role, [User::ROLE_L3, User::ROLE_SUPER_ADMIN], true)) {
            $this->deny('Only the Division Chief (L3) and the Super Admin can open All Documents.');
        }

        $filters = $this->allDocumentsFiltersFrom($request);
        $matching = $this->allDocumentsQuery($filters);

        $documents = $matching->clone()
            ->visibleTo($user)
            ->with('assignedReviewer:id,name')
            ->latest('submitted_at')
            ->get();

        return Inertia::render('Documents/All', [
            'summary' => $this->dashboard->allDocuments($user, $matching),
            'documents' => $documents->map(fn (Document $d) => $this->listRow($d)),
            'filters' => (object) $filters,
            'canFilterByStatus' => $user->isSuperAdmin(),
            'statusOptions' => Document::STATUS_LABELS,
            'typeOptions' => Document::TYPES,
            'monthOptions' => $this->monthOptions(),
        ]);
    }

    /**
     * All Documents' filters: Date Submitted range or a month (YYYY-MM),
     * document type, and (Super Admin) status. A month replaces the range.
     *
     * @return array<string, string>
     */
    private function allDocumentsFiltersFrom(Request $request): array
    {
        $filters = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', Rule::in(Document::TYPES)],
            'status' => ['nullable', Rule::in(array_keys(Document::STATUS_LABELS))],
        ]);
        if (! $request->user()->isSuperAdmin()) {
            unset($filters['status']);
        }
        if (! empty($filters['month'])) {
            unset($filters['from'], $filters['to']);
        }

        return array_filter($filters, fn ($value) => $value !== null && $value !== '');
    }

    /**
     * Every document matching All Documents' filters, before access rules.
     *
     * @param  array<string, string>  $filters
     */
    private function allDocumentsQuery(array $filters): Builder
    {
        [$from, $to] = isset($filters['month'])
            ? [Carbon::parse($filters['month'].'-01', 'Asia/Manila')->startOfMonth(), Carbon::parse($filters['month'].'-01', 'Asia/Manila')->endOfMonth()]
            : [
                isset($filters['from']) ? Carbon::parse($filters['from'], 'Asia/Manila')->startOfDay() : null,
                isset($filters['to']) ? Carbon::parse($filters['to'], 'Asia/Manila')->endOfDay() : null,
            ];

        return Document::query()
            // Date Submitted, whole days in Philippine time.
            ->when($from, fn (Builder $q) => $q->where('submitted_at', '>=', $from->copy()->utc()))
            ->when($to, fn (Builder $q) => $q->where('submitted_at', '<=', $to->copy()->utc()))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('document_type', $type))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status));
    }

    /**
     * Month presets for the Date Submitted filter: this month and the 11
     * before it, newest first, e.g. ['2026-10' => 'October 2026'].
     *
     * @return array<string, string>
     */
    private function monthOptions(): array
    {
        $month = now('Asia/Manila')->startOfMonth();

        return collect(range(0, 11))
            ->mapWithKeys(function (int $back) use ($month) {
                $m = $month->copy()->subMonthsNoOverflow($back);

                return [$m->format('Y-m') => $m->format('F Y')];
            })
            ->all();
    }

    /**
     * The document screen: preview beside details, and the review actions
     * for the assigned reviewer. A cancelled document opens its filled-in
     * form for the submitter; anyone else sees that it was cancelled.
     */
    public function show(Request $request, Document $document): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $document->isVisibleTo($user)) {
            $this->deny("You don't have permission to view this document.");
        }

        if ($document->status === Document::STATUS_CANCELLED && $document->submitted_by === $user->id) {
            return redirect()->route('documents.cancelled.edit', $document);
        }

        if ($user->isSuperAdmin()) {
            $this->audit->record(AuditLog::DOCUMENT_OPENED_BY_SUPER_ADMIN, $user, $document);
        }

        $this->workflow->markOpenedBy($document, $user);

        $isPending = $this->workflow->pendingStatusFor($document->current_review_level) === $document->status;

        return Inertia::render('Documents/Show', [
            'document' => [
                'id' => $document->id,
                'reference_number' => $document->reference_number,
                'description' => $document->description,
                'document_type' => $document->typeLabel(),
                'submitted_by' => $document->submitter->name,
                'submitted_at' => $document->submitted_at,
                'status' => $document->status,
                'review_state' => $document->review_state,
                // Resubmissions only: 0 until the document is resubmitted.
                'revision_count' => $document->revisions()->count(),
                'review_level' => $isPending ? $document->current_review_level : null,
                'assigned_reviewer' => $document->assignedReviewer?->name,
                'tat_days' => $this->tat->currentTat($document),
                'tat_is_final' => ! $isPending,
                'is_overdue' => $this->tat->isOverdue($document),
            ],
            ...$this->historyFor($document),
            // The original submission's links or files. Each revision carries its own.
            'originalAttachments' => $document->attachments->map(fn (Attachment $a) => $this->attachmentRow($a))->all(),
            'lastReturn' => $document->status === Document::STATUS_RETURNED
                ? $document->latestReturnSummary()
                : null,
            'canResubmit' => $document->submitted_by === $user->id
                && $document->status === Document::STATUS_RETURNED,
            // Cancel Submission: only until the first reviewer opens it.
            'canCancel' => $this->workflow->canCancel($document, $user),
            // Mark Changes Completed: the submitter of a link document in review.
            'canMarkChangesCompleted' => $this->workflow->canMarkChangesCompleted($document, $user),
            'cancelledBySubmitter' => $document->status === Document::STATUS_CANCELLED,
            'review' => $this->reviewPanelFor($user, $document),
        ]);
    }

    /**
     * Show an uploaded PDF inline, for the preview panel. Not recorded as a
     * download: the Download button is.
     */
    public function viewAttachment(Request $request, Attachment $attachment): StreamedResponse
    {
        $this->authorizeAttachment($request, $attachment);
        abort_unless($attachment->extension() === 'pdf', 404);

        return Storage::response($attachment->file_path, $attachment->file_name, [], 'inline');
    }

    /**
     * Download an uploaded file. Every download is recorded in the audit log.
     */
    public function downloadAttachment(Request $request, Attachment $attachment): StreamedResponse
    {
        $this->authorizeAttachment($request, $attachment);

        $this->audit->record(AuditLog::FILE_DOWNLOADED, $request->user(), $attachment->document, [
            'attachment_id' => $attachment->id,
            'file_name' => $attachment->file_name,
            'revision_number' => $attachment->revision?->revision_number,
        ]);

        return Storage::download($attachment->file_path, $attachment->file_name);
    }

    /**
     * Same access as View Document. Links have nothing to serve, and a
     * missing upload is a 404.
     */
    private function authorizeAttachment(Request $request, Attachment $attachment): void
    {
        abort_unless($attachment->document->isVisibleTo($request->user()), 403);
        abort_if($attachment->isLink() || ! Storage::exists((string) $attachment->file_path), 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function listRow(Document $document): array
    {
        $isPending = $this->workflow->pendingStatusFor($document->current_review_level) === $document->status;

        return [
            'id' => $document->id,
            'reference_number' => $document->reference_number,
            'document_type' => $document->typeLabel(),
            'submitted_at' => $document->submitted_at,
            'status' => $document->status,
            'review_state' => $document->review_state,
            'review_level' => $isPending ? $document->current_review_level : null,
            'assigned_reviewer' => $document->assignedReviewer?->name,
            'tat_days' => $this->tat->currentTat($document),
            'tat_is_final' => ! $isPending,
            'is_overdue' => $this->tat->isOverdue($document),
        ];
    }

    /**
     * Revision history, review remarks history and system records, oldest
     * first. All read-only. Each review names what it reviewed: a revision
     * number, or null for the original submission. System records come from
     * the document's activity log (audit_logs).
     *
     * @return array{revisions: list<array<string, mixed>>, reviews: list<array<string, mixed>>, systemRecords: list<array<string, mixed>>}
     */
    private function historyFor(Document $document): array
    {
        $revisions = $document->revisions()->with(['submitter:id,name', 'attachments'])->orderBy('revision_number')->get();
        $reviews = $document->reviews()->with(['reviewer:id,name', 'revision:id,revision_number'])->orderBy('id')->get();
        $systemRecords = AuditLog::with('user:id,name')
            ->where('document_id', $document->id)
            ->whereIn('action', self::SYSTEM_RECORDS)
            ->orderBy('id')
            ->get()
            ->map(fn (AuditLog $record) => $this->systemRecord($record))
            ->filter()
            ->values();

        return [
            'revisions' => $revisions->map(fn ($revision) => [
                'id' => $revision->id,
                'revision_number' => $revision->revision_number,
                'submitted_at' => $revision->created_at,
                'submitted_by' => $revision->submitter->name,
                'change_note' => $revision->change_note,
                'attachments' => $revision->attachments->map(fn (Attachment $a) => $this->attachmentRow($a))->all(),
            ])->all(),
            'reviews' => $reviews->map(fn ($review) => [
                'id' => $review->id,
                'revision_number' => $review->revision?->revision_number,
                'review_level' => $review->review_level,
                'reviewer' => $review->reviewer->name,
                'action' => $review->action,
                'reviewed_at' => $review->created_at,
                'tat_days' => $review->tat_days,
                'remarks' => $review->remarks,
            ])->all(),
            'systemRecords' => $systemRecords->all(),
        ];
    }

    /**
     * One activity log row as a "System" entry in the history: a title and,
     * when there is one, a note (with what that note is: a reason, a note,
     * or the old and new reference numbers). Null for a row the history
     * doesn't show (an ordinary submission).
     *
     * @return array<string, mixed>|null
     */
    private function systemRecord(AuditLog $record): ?array
    {
        $details = $record->details ?? [];
        [$title, $noteLabel, $note] = match ($record->action) {
            AuditLog::SUBMISSION_CANCELLED => [
                ($details['cancelled_from'] ?? null) === Document::CANCELLED_FROM_RESUBMISSION
                    ? 'Resubmission cancelled by the submitter'
                    : 'Submission cancelled by the submitter',
                'Reason',
                $details['reason'] ?? null,
            ],
            AuditLog::REFERENCE_NUMBER_CHANGED => [
                'Reference number changed',
                'Reference number',
                isset($details['old'], $details['new']) ? "{$details['old']} → {$details['new']}" : null,
            ],
            AuditLog::DOCUMENT_SUBMITTED, AuditLog::DOCUMENT_RESUBMITTED => empty($details['after_cancelling'])
                ? [null, null, null]
                : ['Corrected and submitted again', null, null],
            AuditLog::CHANGES_MARKED_COMPLETED => ['Changes marked completed by the submitter', 'Note', $details['note'] ?? null],
            default => [null, null, null],
        };

        return $title === null ? null : [
            'id' => $record->id,
            'action' => $record->action,
            'title' => $title,
            'by' => $record->user?->name,
            'at' => $record->created_at,
            'noteLabel' => $noteLabel,
            'note' => $note,
        ];
    }

    /**
     * One link or file as the preview panel and history show it. A link
     * embeds through its Google /preview URL; a PDF through the view route.
     * Word and Excel files can only be downloaded.
     *
     * @return array<string, mixed>
     */
    private function attachmentRow(Attachment $attachment): array
    {
        if ($attachment->isLink()) {
            return [
                'id' => $attachment->id,
                'kind' => Attachment::KIND_LINK,
                'name' => $attachment->url,
                'url' => $attachment->url,
                'embed_url' => $attachment->googlePreviewUrl(),
            ];
        }

        // The record, remarks and history stay usable even if an upload is gone.
        $exists = Storage::exists((string) $attachment->file_path);
        $extension = $attachment->extension();

        return [
            'id' => $attachment->id,
            'kind' => Attachment::KIND_FILE,
            'name' => $attachment->file_name,
            'extension' => $extension,
            'size' => $attachment->file_size,
            'missing' => ! $exists,
            'embed_url' => $exists && $extension === 'pdf' ? route('attachments.view', $attachment) : null,
            'download_url' => $exists ? route('attachments.download', $attachment) : null,
        ];
    }

    /**
     * Review actions for the assigned reviewer, or null when they can't act.
     *
     * @return array<string, mixed>|null
     */
    private function reviewPanelFor(User $user, Document $document): ?array
    {
        if (! $this->workflow->isAwaitingReviewBy($document, $user)) {
            return null;
        }
        $level = $document->current_review_level;
        $l3 = $level === 2 ? $this->workflow->divisionChiefFor($document, $user) : null;

        return [
            'level' => $level,
            // A duplicate warning the submitter saw and submitted anyway.
            'duplicateWarning' => $document->duplicate_warning,
            // Named in the Return confirmation.
            'submitterName' => $document->submitter->name,
            // Every active L2, minus this reviewer and the submitter (Self-Review Restriction).
            'l2Reviewers' => $level === 1 ? $this->workflow->forwardOptionsFor($document, $user) : [],
            // Endorse goes to the active Division Chief; shown so the L2 knows who.
            'l3Reviewer' => $level === 2 ? $l3?->only(['id', 'name', 'email']) : null,
            // Why Forward or Endorse can't be used now (Return still can).
            'unavailable' => match (true) {
                $level === 1 && $this->workflow->forwardOptionsFor($document, $user)->isEmpty() => WorkflowService::NO_AVAILABLE_L2,
                $level === 2 && $l3 === null => WorkflowService::NO_AVAILABLE_L3,
                default => null,
            },
        ];
    }
}
