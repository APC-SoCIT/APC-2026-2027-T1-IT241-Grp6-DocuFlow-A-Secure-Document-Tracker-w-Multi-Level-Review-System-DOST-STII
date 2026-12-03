<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use App\Services\AssignmentService;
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
        AuditLog::DOCUMENT_MOVED,
        AuditLog::DOCUMENT_RETURNED_BY_SYSTEM,
    ];

    /**
     * What a list row needs, loaded with the documents.
     */
    private const LIST_WITH = ['documentType', 'openAssignment.reviewer:id,full_name', 'openAssignment.coveredReviewer:id,full_name'];

    public function __construct(
        private WorkflowService $workflow,
        private AssignmentService $assignments,
        private TatService $tat,
        private AuditService $audit,
        private DashboardService $dashboard,
    ) {}

    /**
     * My documents: what this account submitted, or what is or was assigned
     * to it, newest Date Submitted first, under a summary. The Super Admin
     * has no documents of their own: All Documents instead.
     */
    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        if ($user->isSuperAdmin()) {
            return redirect()->route('documents.all', $request->query());
        }
        $filters = $this->filtersFrom($request);

        $documents = $this->filteredDocuments($user, $filters)
            ->with(self::LIST_WITH)
            ->latest('date_submitted')
            ->get();

        return Inertia::render('Documents/Index', [
            'summary' => $this->dashboard->myDocuments($user),
            'documents' => $documents->map(fn (Document $d) => $this->listRow($d)),
            'filters' => (object) $filters,
            'statusOptions' => Document::STATUSES,
        ]);
    }

    /**
     * Quick results for the search box in the header, within what this
     * account can see, newest first, a handful at a time. With nothing typed
     * or picked, the account's recent documents instead.
     */
    public function search(Request $request): JsonResponse
    {
        $user = $request->user();
        $filters = $this->filtersFrom($request);

        if ($filters === []) {
            ['title' => $title, 'documents' => $documents] = $this->dashboard->recentDocuments($user);
        } else {
            $title = 'Documents';
            $documents = $this->filteredDocuments($user, $filters)->with('documentType')->latest('date_submitted')->limit(6)->get();
        }

        return response()->json([
            'title' => $title,
            'documents' => $documents->map(fn (Document $d) => [
                'id' => $d->id,
                'reference_number' => $d->reference_number,
                'document_type' => $d->typeLabel(),
                'status' => $d->status,
                'submitted_at' => $d->date_submitted,
            ])->values(),
        ]);
    }

    /**
     * The list filters from the query string, without empty values.
     *
     * @return array<string, string>
     */
    private function filtersFrom(Request $request): array
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Document::STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return array_filter($filters, fn ($value) => $value !== null && $value !== '');
    }

    /**
     * Documents this account may see, narrowed by the filters (see
     * Document::scopeMatching for what a search term matches).
     *
     * @param  array<string, string>  $filters
     */
    private function filteredDocuments(User $user, array $filters): Builder
    {
        return Document::query()
            ->visibleTo($user)
            ->when($filters['search'] ?? null, fn (Builder $q, string $search) => $q->matching($search))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            // Date Submitted range, whole days in Philippine time.
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q
                ->where('date_submitted', '>=', Carbon::parse($from, TatService::TIMEZONE)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q
                ->where('date_submitted', '<=', Carbon::parse($to, TatService::TIMEZONE)->endOfDay()->utc()));
    }

    /**
     * Review queue: documents waiting for this reviewer, oldest assignment
     * first (TAT counts from assignment).
     */
    public function reviewQueue(Request $request): Response
    {
        $user = $request->user();
        if (! $user->isReviewer() && ! $user->isOic()) {
            $this->deny($user->isSuperAdmin()
                ? 'Only reviewers have a Review queue.'
                : 'Only reviewers have a Review queue. Your submissions are in My documents.');
        }

        $waiting = ReviewAssignment::where('reviewer_id', $user->id)
            ->whereNull('ended_at')
            ->orderBy('assigned_at')
            ->pluck('document_version_id');
        $documents = Document::with(self::LIST_WITH)
            ->whereHas('versions', fn (Builder $v) => $v->whereKey($waiting))
            ->get()
            ->sortBy(fn (Document $d) => $d->openAssignment?->assigned_at)
            ->values();

        return Inertia::render('Reviews/Index', [
            'summary' => $this->dashboard->reviewQueue($user),
            // The Division Chief also sees how much each L1 and L2 has waiting.
            'workload' => $user->hasRole(Role::DIVISION_CHIEF) ? $this->dashboard->workload() : null,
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
        if (! $user->hasRole(Role::DIVISION_CHIEF) && ! $user->isSuperAdmin()) {
            $this->deny('Only the Division Chief (L3) and the Super Admin can open All Documents.');
        }

        $filters = $this->allDocumentsFiltersFrom($request);
        $matching = $this->allDocumentsQuery($filters);

        $documents = $matching->clone()
            ->visibleTo($user)
            ->with(self::LIST_WITH)
            ->latest('date_submitted')
            ->get();

        return Inertia::render('Documents/All', [
            'summary' => $this->dashboard->allDocuments($user, $matching),
            'documents' => $documents->map(fn (Document $d) => $this->listRow($d)),
            'filters' => (object) $filters,
            'statusOptions' => Document::STATUSES,
            'typeOptions' => DocumentType::orderBy('id')->pluck('name'),
            'monthOptions' => $this->monthOptions(),
        ]);
    }

    /**
     * All Documents' filters: Date Submitted range or a month (YYYY-MM),
     * document type, status, and a search term (from the search box). A
     * month replaces the range.
     *
     * @return array<string, string>
     */
    private function allDocumentsFiltersFrom(Request $request): array
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'month' => ['nullable', 'date_format:Y-m'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', Rule::exists('document_types', 'name')],
            'status' => ['nullable', Rule::in(Document::STATUSES)],
        ]);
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
            ? [Carbon::parse($filters['month'].'-01', TatService::TIMEZONE)->startOfMonth(), Carbon::parse($filters['month'].'-01', TatService::TIMEZONE)->endOfMonth()]
            : [
                isset($filters['from']) ? Carbon::parse($filters['from'], TatService::TIMEZONE)->startOfDay() : null,
                isset($filters['to']) ? Carbon::parse($filters['to'], TatService::TIMEZONE)->endOfDay() : null,
            ];

        return Document::query()
            // Date Submitted, whole days in Philippine time.
            ->when($from, fn (Builder $q) => $q->where('date_submitted', '>=', $from->copy()->utc()))
            ->when($to, fn (Builder $q) => $q->where('date_submitted', '<=', $to->copy()->utc()))
            ->when($filters['search'] ?? null, fn (Builder $q, string $search) => $q->matching($search))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->whereHas('documentType', fn (Builder $t) => $t->where('name', $type)))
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
        $month = now(TatService::TIMEZONE)->startOfMonth();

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

        if ($document->status === Document::STATUS_CANCELLED && $document->submitter_id === $user->id) {
            return redirect()->route('documents.cancelled.edit', $document);
        }

        if ($user->isSuperAdmin()) {
            $this->audit->record(AuditLog::DOCUMENT_OPENED_BY_SUPER_ADMIN, $user, $document);
        }

        $this->workflow->markOpenedBy($document, $user);
        $document->load(['documentType', 'submitter:id,full_name', 'openAssignment.reviewer:id,full_name', 'openAssignment.coveredReviewer:id,full_name']);
        $open = $document->openAssignment;
        $original = $document->versions()->where('version_number', 1)->whereNull('replaced_at')->with('attachments')->first();

        return Inertia::render('Documents/Show', [
            'document' => [
                'id' => $document->id,
                'reference_number' => $document->reference_number,
                'description' => $document->description,
                'document_type' => $document->typeLabel(),
                'submitted_by' => $document->submitter->full_name,
                'submitted_at' => $document->date_submitted,
                'status' => $document->status,
                'review_state' => $document->review_state,
                // Resubmissions only: 0 until the document is resubmitted.
                'revision_count' => $document->revision_count,
                'review_level' => $open?->review_level,
                'assigned_reviewer' => $open ? $this->reviewerName($open) : null,
                'tat_days' => $this->tat->currentTat($document),
                'tat_is_final' => $open === null,
                'is_overdue' => $document->is_overdue,
            ],
            ...$this->historyFor($document),
            // The original submission's links or files. Each revision carries its own.
            'originalAttachments' => $original?->attachments->map(fn (Attachment $a) => $this->attachmentRow($a))->all() ?? [],
            'lastReturn' => $document->status === Document::STATUS_RETURNED
                ? $document->latestReturnSummary()
                : null,
            'canResubmit' => $document->submitter_id === $user->id
                && $document->status === Document::STATUS_RETURNED,
            // Cancel Submission: only until anyone opens it.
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

        $this->audit->record(AuditLog::FILE_DOWNLOADED, $request->user(), $attachment->version->document, new: [
            'attachment_id' => $attachment->id,
            'version' => $attachment->version->version_number,
        ]);

        return Storage::download($attachment->file_path, $attachment->file_name);
    }

    /**
     * Same access as View Document. The files of a cancelled (replaced)
     * version are only for the submitter. Links have nothing to serve, and a
     * missing upload is a 404.
     */
    private function authorizeAttachment(Request $request, Attachment $attachment): void
    {
        $version = $attachment->version;
        abort_unless($version->document->isVisibleTo($request->user()), 403);
        abort_if($version->replaced_at !== null && $version->document->submitter_id !== $request->user()->id, 404);
        abort_if($attachment->isLink() || ! Storage::exists((string) $attachment->file_path), 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function listRow(Document $document): array
    {
        $open = $document->openAssignment;

        return [
            'id' => $document->id,
            'reference_number' => $document->reference_number,
            'document_type' => $document->typeLabel(),
            'submitted_at' => $document->date_submitted,
            'status' => $document->status,
            'review_state' => $open?->reviewState(),
            'review_level' => $open?->review_level,
            'assigned_reviewer' => $open ? $this->reviewerName($open) : null,
            'oic_for' => $open?->coveredReviewer?->full_name,
            'tat_days' => $this->tat->currentTat($document),
            'tat_is_final' => $open === null,
            'is_overdue' => $document->is_overdue,
        ];
    }

    /**
     * The reviewer of an assignment, "{OIC} (OIC for {absent})" when an OIC holds it.
     */
    private function reviewerName(ReviewAssignment $assignment): string
    {
        return $assignment->coveredReviewer
            ? "{$assignment->reviewer->full_name} (OIC for {$assignment->coveredReviewer->full_name})"
            : $assignment->reviewer->full_name;
    }

    /**
     * Revision history, review remarks history and system records, oldest
     * first. All read-only. Version 1 is the original submission; version n
     * is "Revision n−1". Each review names what it reviewed: a revision
     * number, or null for the original submission. A cancelled and replaced
     * version shows only as the system record of its cancellation.
     *
     * @return array{revisions: list<array<string, mixed>>, reviews: list<array<string, mixed>>, systemRecords: list<array<string, mixed>>}
     */
    private function historyFor(Document $document): array
    {
        $versions = $document->versions()->whereNull('replaced_at')->where('version_number', '>', 1)->with('attachments')->get();
        $reviews = Review::with(['assignment.reviewer:id,full_name', 'assignment.coveredReviewer:id,full_name', 'assignment.version:id,version_number'])
            ->whereHas('assignment.version', fn (Builder $v) => $v->where('document_id', $document->id))
            ->orderBy('decided_at')
            ->orderBy('id')
            ->get();
        $systemRecords = AuditLog::with('actor:id,full_name')
            ->where('document_id', $document->id)
            ->whereIn('action', self::SYSTEM_RECORDS)
            ->orderBy('id')
            ->get()
            ->map(fn (AuditLog $record) => $this->systemRecord($record))
            ->filter()
            ->values();

        return [
            'revisions' => $versions->map(fn (DocumentVersion $version) => [
                'id' => $version->id,
                'revision_number' => $version->version_number - 1,
                'submitted_at' => $version->submitted_at,
                'submitted_by' => $document->submitter->full_name,
                'change_note' => $version->change_note,
                'attachments' => $version->attachments->map(fn (Attachment $a) => $this->attachmentRow($a))->all(),
            ])->all(),
            'reviews' => $reviews->map(fn (Review $review) => [
                'id' => $review->id,
                'revision_number' => $review->assignment->version->version_number > 1 ? $review->assignment->version->version_number - 1 : null,
                'review_level' => $review->assignment->review_level,
                'reviewer' => $review->assignment->coveredReviewer
                    ? "{$review->assignment->reviewer->full_name} as OIC for {$review->assignment->coveredReviewer->full_name}"
                    : $review->assignment->reviewer->full_name,
                'action' => $review->decision,
                'reviewed_at' => $review->decided_at,
                'tat_days' => $review->assignment->tat_working_days,
                'remarks' => $review->official_remarks,
            ])->all(),
            'systemRecords' => $systemRecords->all(),
        ];
    }

    /**
     * One activity log row as a "System" entry in the history: a title and,
     * when there is one, a note (with what that note is). Null for a row
     * the history doesn't show (an ordinary submission).
     *
     * @return array<string, mixed>|null
     */
    private function systemRecord(AuditLog $record): ?array
    {
        [$title, $noteLabel, $note] = match ($record->action) {
            AuditLog::SUBMISSION_CANCELLED => [
                ($record->new_values['version'] ?? 1) > 1
                    ? 'Resubmission cancelled by the submitter'
                    : 'Submission cancelled by the submitter',
                'Reason',
                $record->details,
            ],
            AuditLog::REFERENCE_NUMBER_CHANGED => [
                'Reference number changed',
                'Reference number',
                isset($record->old_values['reference_number'], $record->new_values['reference_number'])
                    ? "{$record->old_values['reference_number']} → {$record->new_values['reference_number']}"
                    : null,
            ],
            AuditLog::DOCUMENT_SUBMITTED, AuditLog::DOCUMENT_RESUBMITTED => ($record->new_values['attempt'] ?? 1) > 1
                ? ['Corrected and submitted again', null, null]
                : [null, null, null],
            AuditLog::CHANGES_MARKED_COMPLETED => ['Changes marked completed by the submitter', 'Note', $record->details],
            AuditLog::DOCUMENT_MOVED => ['Moved to another reviewer', 'Details', $record->details],
            AuditLog::DOCUMENT_RETURNED_BY_SYSTEM => ['Returned by the system', 'Reason', $record->details],
            default => [null, null, null],
        };

        return $title === null ? null : [
            'id' => $record->id,
            'action' => $record->action,
            'title' => $title,
            'by' => $record->actor?->full_name,
            'at' => $record->created_at,
            'noteLabel' => $noteLabel,
            'note' => $note,
        ];
    }

    /**
     * One link or file as the preview panel and history show it. A link
     * embeds through its Google /preview URL; a PDF through the view route.
     *
     * @return array<string, mixed>
     */
    private function attachmentRow(Attachment $attachment): array
    {
        if ($attachment->isLink()) {
            return [
                'id' => $attachment->id,
                'kind' => 'link',
                // Its title in Google, when it could be checked.
                'name' => $attachment->file_name,
                'not_shared' => $attachment->check_result === Attachment::CHECK_NOT_SHARED,
                'url' => $attachment->link_url,
                'embed_url' => $attachment->googlePreviewUrl(),
            ];
        }

        // The record, remarks and history stay usable even if an upload is gone.
        $exists = Storage::exists((string) $attachment->file_path);
        $extension = $attachment->extension();

        return [
            'id' => $attachment->id,
            'kind' => 'file',
            'name' => $attachment->file_name,
            'extension' => $extension,
            'size' => $attachment->size_bytes,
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
        $open = $this->assignments->openAssignmentOf($document);
        $level = $open->review_level;
        $forwardOptions = $level === 1 ? $this->workflow->forwardOptionsFor($document, $user) : collect();
        $l3 = $level === 2 ? $this->workflow->divisionChiefFor($document, $user) : null;

        return [
            'level' => $level,
            // A duplicate warning the submitter saw and submitted anyway.
            'duplicateWarning' => $document->duplicate_warning,
            // Links of the version under review that could not be checked.
            'linkChecks' => [
                'notShared' => $open->version->attachments->where('check_result', Attachment::CHECK_NOT_SHARED)->count(),
                'unreachable' => $open->version->attachments->where('check_result', Attachment::CHECK_GOOGLE_UNREACHABLE)->count(),
            ],
            // Named in the Return confirmation.
            'submitterName' => $document->submitter->full_name,
            // Active Section Heads who may review it (Self-Review Restriction, one level each).
            'l2Reviewers' => $forwardOptions->map(fn (User $u) => $this->person($u, $u->full_name))->values(),
            // Endorse goes to the active Division Chief; shown so the L2 knows who.
            'l3Reviewer' => $l3 ? $this->person($l3, 'the Division Chief (L3)') : null,
            // Why Forward or Endorse can't be used now (Return still can).
            'unavailable' => match (true) {
                $level === 1 && $forwardOptions->isEmpty() => WorkflowService::NO_AVAILABLE_L2,
                $level === 2 && $l3 === null => WorkflowService::NO_AVAILABLE_L3,
                default => null,
            },
            // Remarks on an "Other" document can't be marked for AI knowledge.
            'canMarkForAi' => ! $document->documentType->isOther(),
            // Of the version and level under review; null when there is no row.
            'aiFeedbackStatus' => $open->version->aiFeedback()->where('review_level', $level)->value('status'),
        ];
    }

    /**
     * A reviewer to pick or be shown. While they have an OIC, the OIC is
     * shown: "{OIC} (OIC for {absent})". The id stays the reviewer's; the
     * document goes to the OIC when it is assigned.
     *
     * @return array{id: int, name: string, email: string}
     */
    private function person(User $user, string $coveredLabel): array
    {
        $oic = $user->currentOic();

        return $oic
            ? ['id' => $user->id, 'name' => "{$oic->full_name} (OIC for {$coveredLabel})", 'email' => $oic->email]
            : ['id' => $user->id, 'name' => $user->full_name, 'email' => $user->email];
    }
}
