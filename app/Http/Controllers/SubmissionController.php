<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\Document;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\DuplicateCheck;
use App\Services\DuplicateCheckService;
use App\Services\WorkflowService;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * UC-02: Submit / Resubmit Document.
 */
class SubmissionController extends Controller
{
    private const CANNOT_SUBMIT = 'Only a Document Source, Immediate Supervisor (L1) or Section Head (L2) can submit documents.';

    private const NOT_BOTH = 'Attach Google Workspace links or files, not both.';

    private const REVIEWER_LABELS = [
        1 => 'Immediate Supervisor (L1)',
        2 => 'Section Head (L2)',
        3 => 'Division Chief (L3)',
    ];

    public function __construct(
        private WorkflowService $workflow,
        private AttachmentService $attachments,
        private DuplicateCheckService $duplicates,
    ) {}

    /**
     * Show the submission form.
     */
    public function create(Request $request): Response
    {
        if (! $request->user()->canSubmitDocuments()) {
            $this->deny(self::CANNOT_SUBMIT);
        }

        $submitter = $request->user();
        $level = $this->workflow->firstLevelFor($submitter);

        return Inertia::render('Documents/Create', [
            ...$this->attachmentProps(),
            'documentTypes' => Document::TYPES,
            // Who the document goes to first. At Level 3 (a Section Head's
            // document) it is the Division Chief, shown but not chosen.
            'firstReview' => [
                'level' => $level,
                'label' => self::REVIEWER_LABELS[$level],
                'reviewers' => $this->workflow->firstReviewerOptionsFor($submitter),
                'noneAvailable' => WorkflowService::NO_AVAILABLE_REVIEWER,
            ],
        ]);
    }

    /**
     * Submit a new document and assign it to the first reviewer at the
     * submitter's first level.
     */
    public function store(Request $request): RedirectResponse
    {
        $submitter = $request->user();
        if (! $submitter->canSubmitDocuments()) {
            $this->deny(self::CANNOT_SUBMIT);
        }

        $level = $this->workflow->firstLevelFor($submitter);
        $options = $this->workflow->firstReviewerOptionsFor($submitter);
        if ($options->isEmpty()) {
            throw ValidationException::withMessages(['first_reviewer_id' => WorkflowService::NO_AVAILABLE_REVIEWER]);
        }
        $validated = $request->validate([
            'description' => ['nullable', 'string', 'max:2000'],
            'document_type' => ['required', Rule::in(Document::TYPES)],
            // "Other" needs the submitter to say what kind of document it is.
            'document_type_other' => ['exclude_unless:document_type,Other', 'required', 'string', 'max:100'],
            ...$this->attachmentRules($request),
            // Level 3 has no choice: the service assigns the Division Chief.
            'first_reviewer_id' => $level === 3 ? ['exclude'] : $this->reviewerRules($submitter, $options),
        ], [
            ...$this->attachmentMessages(),
            ...$this->reviewerMessages($level),
            'document_type_other.required' => 'Type what kind of document this is.',
        ], $this->attachmentAttributes($request));

        // A likely duplicate is only saved once the submitter confirms it.
        $duplicates = $this->duplicateCheck($validated);
        if ($duplicates->needsConfirmation() && ! $request->boolean('confirm_duplicate')) {
            return redirect()->route('documents.create')->with('submissionWarning', $duplicates->warning());
        }

        $document = $this->workflow->submit(
            $submitter,
            $validated['document_type'],
            $validated['document_type_other'] ?? null,
            $validated['description'] ?? null,
            $this->attachmentRowsFrom($validated),
            isset($validated['first_reviewer_id']) ? (int) $validated['first_reviewer_id'] : null,
            $duplicates,
        );

        return redirect()->route('documents.show', $document)->with(
            'success',
            "Document {$document->reference_number} submitted. Status: {$document->statusLabel()}.",
        );
    }

    /**
     * Show the resubmission form for a returned document.
     */
    public function editResubmission(Request $request, Document $document): Response
    {
        $this->authorizeResubmission($request, $document);
        $latest = $document->latestAttachments();
        $level = $document->first_review_level;
        $goesBackTo = $this->workflow->resubmissionReviewerFor($document);

        return Inertia::render('Documents/Resubmit', [
            ...$this->attachmentProps(),
            'document' => [
                'id' => $document->id,
                'reference_number' => $document->reference_number,
                // An edited Google Doc keeps its link, so the last links are
                // filled in again. Uploaded files need a new upload.
                'source_type' => $latest->first()?->kind ?? Attachment::KIND_LINK,
                'links' => $latest->where('kind', Attachment::KIND_LINK)->pluck('url')->values(),
            ],
            // Back to the first reviewer, or a picker when they are no longer available.
            'resubmitTo' => [
                'level' => $level,
                'label' => self::REVIEWER_LABELS[$level],
                'reviewer' => $goesBackTo?->only(['id', 'name', 'email']),
                'previousReviewer' => $document->firstReviewer?->name,
                'reviewers' => $goesBackTo ? [] : $this->workflow->resubmissionOptionsFor($document),
                'noneAvailable' => WorkflowService::NO_AVAILABLE_REVIEWER,
            ],
            // Shown above the form so the changes can be made against them.
            'lastReturn' => $document->latestReturnSummary(),
        ]);
    }

    /**
     * Resubmit a returned document: same reference number, new revision,
     * back to its first review level and first reviewer. If that reviewer is
     * no longer available, the submitter picks another one at that level.
     */
    public function resubmit(Request $request, Document $document): RedirectResponse
    {
        $this->authorizeResubmission($request, $document);

        $submitter = $request->user();
        $needsReplacement = $this->workflow->resubmissionReviewerFor($document) === null;
        $options = $this->workflow->resubmissionOptionsFor($document);
        if ($needsReplacement && $options->isEmpty()) {
            throw ValidationException::withMessages(['first_reviewer_id' => WorkflowService::NO_AVAILABLE_REVIEWER]);
        }

        $validated = $request->validate([
            ...$this->attachmentRules($request),
            'change_note' => ['required', 'string', 'max:2000'],
            'first_reviewer_id' => $needsReplacement ? $this->reviewerRules($submitter, $options) : ['exclude'],
        ], [
            ...$this->attachmentMessages(),
            ...$this->reviewerMessages($document->first_review_level),
            'change_note.required' => 'Describe what you changed in this revision.',
        ], $this->attachmentAttributes($request));

        // Nothing changed, or a likely duplicate of another document: only
        // saved once the submitter confirms it.
        $duplicates = $this->duplicateCheck($validated, $document);
        if ($duplicates->needsConfirmation() && ! $request->boolean('confirm_duplicate')) {
            return redirect()->route('documents.resubmit.edit', $document)->with('submissionWarning', $duplicates->warning());
        }

        // Earlier attachments stay: the original and each revision keep their own.
        $this->workflow->resubmit(
            $document,
            $submitter,
            $this->attachmentRowsFrom($validated),
            $validated['change_note'],
            isset($validated['first_reviewer_id']) ? (int) $validated['first_reviewer_id'] : null,
            $duplicates,
        );

        return redirect()->route('documents.show', $document)->with(
            'success',
            "Document {$document->reference_number} resubmitted. Status: {$document->statusLabel()}.",
        );
    }

    private function authorizeResubmission(Request $request, Document $document): void
    {
        if ($document->submitted_by !== $request->user()->id) {
            $this->deny("Only the Document Source who submitted {$document->reference_number} can resubmit it.");
        }

        if ($document->status !== Document::STATUS_RETURNED) {
            $this->deny("{$document->reference_number} can only be resubmitted after it is returned. Its status is {$document->statusLabel()}.");
        }
    }

    /**
     * The chosen reviewer must be one of the options, and never the
     * submitter (Self-Review Restriction).
     *
     * @param  Collection<int, User>  $options
     * @return list<mixed>
     */
    private function reviewerRules(User $submitter, Collection $options): array
    {
        return ['bail', 'required', Rule::notIn([$submitter->id]), Rule::in($options->modelKeys())];
    }

    /**
     * @return array<string, string>
     */
    private function reviewerMessages(int $level): array
    {
        $label = self::REVIEWER_LABELS[$level];

        return [
            'first_reviewer_id.required' => "Select the {$label}.",
            'first_reviewer_id.in' => "Select a valid {$label}.",
            'first_reviewer_id.not_in' => 'Self-Review Restriction: you cannot select yourself as reviewer.',
        ];
    }

    /**
     * What the submit and resubmit forms need to check attachments the same
     * way the server does.
     *
     * @return array<string, mixed>
     */
    private function attachmentProps(): array
    {
        return [
            'googleAccountEmail' => config('docuflow.google_account_email'),
            'attachmentLimits' => [
                'maxLinks' => AttachmentService::MAX_LINKS,
                'maxFiles' => AttachmentService::MAX_FILES,
                'maxFileBytes' => AttachmentService::MAX_FILE_KB * 1024,
            ],
        ];
    }

    /**
     * Attachment rules, the same for submit and resubmit: 1 to 5 Google
     * Workspace links, OR 1 to 5 .pdf/.docx/.xlsx files of up to 10 MB
     * each. Never both.
     *
     * @return array<string, mixed>
     */
    private function attachmentRules(Request $request): array
    {
        return [
            'source_type' => [
                'required',
                Rule::in([Attachment::KIND_LINK, Attachment::KIND_FILE]),
                function (string $attribute, mixed $value, Closure $fail) use ($request) {
                    if (array_filter((array) $request->input('links', [])) && $request->hasFile('files')) {
                        $fail(self::NOT_BOTH);
                    }
                },
            ],
            'links' => ['exclude_unless:source_type,link', 'required', 'array', 'max:'.AttachmentService::MAX_LINKS],
            'links.*' => [
                'exclude_unless:source_type,link',
                'bail',
                'required',
                'string',
                'max:2000',
                'url',
                function (string $attribute, mixed $value, Closure $fail) {
                    if (! AttachmentService::isGoogleWorkspaceUrl($value)) {
                        $fail('Use a Google Workspace link from docs.google.com or drive.google.com.');
                    }
                },
                'distinct',
            ],
            'files' => ['exclude_unless:source_type,file', 'required', 'array', 'max:'.AttachmentService::MAX_FILES],
            'files.*' => [
                'exclude_unless:source_type,file',
                'bail',
                'required',
                'file',
                'extensions:pdf,docx,xlsx',
                // .docx/.xlsx are zip archives; some exporters are only detected as zip.
                'mimetypes:application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/zip',
                'max:'.AttachmentService::MAX_FILE_KB,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function attachmentMessages(): array
    {
        return [
            'source_type.required' => 'Attach Google Workspace links or files.',
            'links.required' => 'Add at least one Google Workspace link.',
            'links.max' => 'You can attach up to '.AttachmentService::MAX_LINKS.' links.',
            'links.*.required' => 'Enter a link, or remove this row.',
            'links.*.url' => 'Enter a valid link, starting with https://',
            'links.*.max' => 'This link is too long.',
            'links.*.distinct' => 'This link is already in the list.',
            'files.required' => 'Choose at least one file to upload.',
            'files.max' => 'You can upload up to '.AttachmentService::MAX_FILES.' files.',
            'files.*.required' => 'Choose a file to upload.',
            'files.*.file' => ':attribute could not be uploaded. Each file must be 10 MB or smaller.',
            // PHP rejected the upload before Laravel saw it (over the server's upload limit).
            'files.*.uploaded' => ':attribute could not be uploaded. Each file must be 10 MB or smaller.',
            'files.*.extensions' => ':attribute must be a PDF, DOCX or XLSX file.',
            'files.*.mimetypes' => ':attribute must be a PDF, DOCX or XLSX file.',
            'files.*.max' => ':attribute must be 10 MB or smaller.',
        ];
    }

    /**
     * Name each file in its messages, e.g. "notes.txt must be a PDF, DOCX or XLSX file."
     *
     * @return array<string, string>
     */
    private function attachmentAttributes(Request $request): array
    {
        return collect((array) $request->file('files', []))
            ->mapWithKeys(fn ($file, $i) => ["files.{$i}" => $file instanceof UploadedFile ? $file->getClientOriginalName() : 'This file'])
            ->all();
    }

    /**
     * Attachment rows for the validated links, or the stored uploads.
     *
     * @param  array<string, mixed>  $validated
     * @return list<array<string, mixed>>
     */
    private function attachmentRowsFrom(array $validated): array
    {
        return $validated['source_type'] === Attachment::KIND_LINK
            ? $this->attachments->linkRows($validated['links'])
            : $this->attachments->storeUploads($validated['files']);
    }

    /**
     * Check the validated links or files for duplicates (and, when
     * resubmitting, for "nothing changed").
     *
     * @param  array<string, mixed>  $validated
     */
    private function duplicateCheck(array $validated, ?Document $document = null): DuplicateCheck
    {
        return $this->duplicates->check(
            $validated['source_type'],
            $validated['links'] ?? [],
            $validated['files'] ?? [],
            $document,
        );
    }
}
