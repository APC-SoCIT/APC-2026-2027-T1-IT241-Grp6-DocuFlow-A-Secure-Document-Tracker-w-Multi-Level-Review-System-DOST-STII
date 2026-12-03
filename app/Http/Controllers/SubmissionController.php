<?php

namespace App\Http\Controllers;

use App\Exceptions\ActionBlocked;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\AssignmentService;
use App\Services\AttachmentService;
use App\Services\DuplicateCheck;
use App\Services\DuplicateCheckService;
use App\Services\GoogleDriveService;
use App\Services\LinkCheck;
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
 * UC-02: Submit / Resubmit Document, and Cancel Submission.
 */
class SubmissionController extends Controller
{
    private const CANNOT_SUBMIT = 'Only a Document Source, Immediate Supervisor (L1) or Section Head (L2) can submit documents.';

    private const NOT_BOTH = 'Attach Google Workspace links or files, not both.';

    // The form's choice between links and files.
    private const SOURCE_LINK = 'link';

    private const SOURCE_FILE = 'file';

    private const REVIEWER_LABELS = [
        1 => 'Immediate Supervisor (L1)',
        2 => 'Section Head (L2)',
        3 => 'Division Chief (L3)',
    ];

    public function __construct(
        private WorkflowService $workflow,
        private AttachmentService $attachments,
        private DuplicateCheckService $duplicates,
        private AssignmentService $assignments,
        private GoogleDriveService $drive,
    ) {}

    /**
     * Show the submission form.
     */
    public function create(Request $request): Response
    {
        if (! $request->user()->canSubmitDocuments()) {
            $this->deny(self::CANNOT_SUBMIT);
        }

        return Inertia::render('Documents/Create', [
            ...$this->attachmentProps(),
            'documentTypes' => $this->documentTypeNames(),
            'firstReview' => $this->firstReviewProps($request->user()),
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

        $validated = $this->validateSubmission($request, $submitter);

        // Links that can't be read, or a likely duplicate, are only saved once
        // the submitter confirms it.
        $checks = $this->checkLinks($validated);
        if ($warning = $this->linkWarning($request, $validated, $checks)) {
            return redirect()->route('documents.create')->with('submissionWarning', $warning);
        }
        $duplicates = $this->duplicateCheck($validated, $checks);
        if ($duplicates->needsConfirmation() && ! $request->boolean('confirm_duplicate')) {
            return redirect()->route('documents.create')->with('submissionWarning', $duplicates->warning());
        }

        $document = $this->workflow->submit(
            $submitter,
            DocumentType::where('name', $validated['document_type'])->firstOrFail(),
            $validated['document_type_other'] ?? null,
            $validated['description'] ?? null,
            $this->attachmentRowsFrom($validated, $checks),
            isset($validated['first_reviewer_id']) ? (int) $validated['first_reviewer_id'] : null,
            $duplicates,
        );

        return redirect()->route('documents.show', $document)->with(
            'success',
            $this->sentMessage($document, 'submitted'),
        );
    }

    /**
     * Show the resubmission form for a returned document.
     */
    public function editResubmission(Request $request, Document $document): Response
    {
        $this->authorizeResubmission($request, $document);

        return Inertia::render('Documents/Resubmit', [
            ...$this->attachmentProps(),
            'document' => $this->resubmissionDocumentProps($document),
            'resubmitTo' => $this->resubmitToProps($document),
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

        $validated = $this->validateResubmission($request, $document);

        // Links that can't be read, nothing changed, or a likely duplicate of
        // another document: only saved once the submitter confirms it.
        $checks = $this->checkLinks($validated);
        if ($warning = $this->linkWarning($request, $validated, $checks)) {
            return redirect()->route('documents.resubmit.edit', $document)->with('submissionWarning', $warning);
        }
        $duplicates = $this->duplicateCheck($validated, $checks, $document, $this->assignments->currentVersionOf($document)->attachments);
        if ($duplicates->needsConfirmation() && ! $request->boolean('confirm_duplicate')) {
            return redirect()->route('documents.resubmit.edit', $document)->with('submissionWarning', $duplicates->warning());
        }

        // Earlier attachments stay: the original and each revision keep their own.
        try {
            $this->workflow->resubmit(
                $document,
                $request->user(),
                $this->attachmentRowsFrom($validated, $checks),
                $validated['change_note'],
                isset($validated['first_reviewer_id']) ? (int) $validated['first_reviewer_id'] : null,
                $duplicates,
            );
        } catch (ActionBlocked $blocked) {
            $this->deny($blocked->getMessage());
        }

        return redirect()->route('documents.show', $document)->with(
            'success',
            $this->sentMessage($document, 'resubmitted'),
        );
    }

    /**
     * Cancel Submission, before the first reviewer opens it. The submitter
     * goes straight to the filled-in form to correct it.
     */
    public function cancel(Request $request, Document $document): RedirectResponse
    {
        $validated = $request->validate(
            ['reason' => ['required', 'string', 'max:500']],
            ['reason.required' => 'Give a reason for cancelling.'],
        );

        if ($blocked = $this->workflow->cancel($document, $request->user(), $validated['reason'])) {
            $this->deny($blocked);
        }

        return redirect()->route('documents.cancelled.edit', $document)->with(
            'info',
            "Submission of {$document->reference_number} cancelled\nMake your corrections and submit it again.",
        );
    }

    /**
     * Mark Changes Completed: tell the current reviewer that the Google
     * Workspace files were edited, with an optional note.
     */
    public function markChangesCompleted(Request $request, Document $document): RedirectResponse
    {
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        if ($blocked = $this->workflow->markChangesCompleted($document, $request->user(), $validated['note'] ?? null)) {
            $this->deny($blocked);
        }

        return redirect()->route('documents.show', $document)->with('success', 'The current reviewer was notified');
    }

    /**
     * The filled-in form for a cancelled document: the submission form
     * (every field can change) for a cancelled first submission, or the
     * resubmission form (type and first reviewer locked) for a cancelled
     * resubmission.
     */
    public function editCancelled(Request $request, Document $document): Response
    {
        $this->authorizeCancelled($request, $document);
        $current = $this->assignments->currentVersionOf($document)->attachments;

        // What the form shows about the cancelled submission.
        $correcting = [
            'reason' => AuditLog::where('document_id', $document->id)
                ->where('action', AuditLog::SUBMISSION_CANCELLED)
                ->latest('id')
                ->value('details'),
            // Uploaded files can be kept instead of choosing them again.
            'files' => $current->where('kind', Attachment::KIND_FILE)
                ->map(fn (Attachment $a) => ['name' => $a->file_name, 'size' => $a->size_bytes])
                ->values(),
        ];

        if ($document->cancelled_from === Document::CANCELLED_FROM_SUBMISSION) {
            return Inertia::render('Documents/Create', [
                ...$this->attachmentProps(),
                'documentTypes' => $this->documentTypeNames(),
                'firstReview' => $this->firstReviewProps($request->user()),
                'document' => [
                    'id' => $document->id,
                    'reference_number' => $document->reference_number,
                    'document_type' => $document->documentType->name,
                    'document_type_other' => $document->other_type_name,
                    'description' => $document->description,
                    'source_type' => $this->sourceTypeOf($current),
                    'links' => $current->where('kind', Attachment::KIND_LINK)->pluck('link_url')->values(),
                    'first_reviewer_id' => $document->first_reviewer_id,
                ],
                'correcting' => $correcting,
            ]);
        }

        return Inertia::render('Documents/Resubmit', [
            ...$this->attachmentProps(),
            'document' => $this->resubmissionDocumentProps($document),
            'resubmitTo' => $this->resubmitToProps($document),
            'lastReturn' => $document->latestReturnSummary(),
            'correcting' => [...$correcting, 'change_note' => $this->assignments->currentVersionOf($document)->change_note],
        ]);
    }

    /**
     * Send a cancelled document again, corrected, with the same checks as a
     * submission or resubmission (validation, duplicate check, assign,
     * notify).
     */
    public function updateCancelled(Request $request, Document $document): RedirectResponse
    {
        $this->authorizeCancelled($request, $document);
        $submitter = $request->user();

        // Keep the uploaded files instead of choosing them again.
        $current = $this->assignments->currentVersionOf($document)->attachments;
        $keepingFiles = $request->boolean('keep_files')
            && $request->input('source_type') === self::SOURCE_FILE
            && ! $request->hasFile('files')
            && $current->isNotEmpty()
            && $current->every(fn (Attachment $a) => $a->kind === Attachment::KIND_FILE);

        $back = fn (?array $warning) => redirect()
            ->route('documents.cancelled.edit', $document)
            ->with('submissionWarning', $warning);

        if ($document->cancelled_from === Document::CANCELLED_FROM_SUBMISSION) {
            $validated = $this->validateSubmission($request, $submitter, $keepingFiles);
            $checks = $this->checkLinks($validated);
            if ($warning = $this->linkWarning($request, $validated, $checks)) {
                return $back($warning);
            }
            $duplicates = $keepingFiles
                ? $this->duplicates->checkKept($current, $document)
                : $this->duplicateCheck($validated, $checks, $document);
            if ($duplicates->needsConfirmation() && ! $request->boolean('confirm_duplicate')) {
                return $back($duplicates->warning());
            }

            $this->workflow->resendCancelledSubmission(
                $document,
                $submitter,
                DocumentType::where('name', $validated['document_type'])->firstOrFail(),
                $validated['document_type_other'] ?? null,
                $validated['description'] ?? null,
                $keepingFiles ? null : $this->attachmentRowsFrom($validated, $checks),
                isset($validated['first_reviewer_id']) ? (int) $validated['first_reviewer_id'] : null,
                $duplicates,
            );
            $done = 'submitted';
        } else {
            $validated = $this->validateResubmission($request, $document, $keepingFiles);
            $checks = $this->checkLinks($validated);
            if ($warning = $this->linkWarning($request, $validated, $checks)) {
                return $back($warning);
            }
            // "Nothing changed" compares with the submission before the cancelled one.
            $previous = $this->submissionBeforeTheCancelledOne($document);
            $duplicates = $keepingFiles
                ? $this->duplicates->checkKept($current, $document, $previous)
                : $this->duplicateCheck($validated, $checks, $document, $previous);
            if ($duplicates->needsConfirmation() && ! $request->boolean('confirm_duplicate')) {
                return $back($duplicates->warning());
            }

            $this->workflow->resendCancelledResubmission(
                $document,
                $submitter,
                $keepingFiles ? null : $this->attachmentRowsFrom($validated, $checks),
                $validated['change_note'],
                isset($validated['first_reviewer_id']) ? (int) $validated['first_reviewer_id'] : null,
                $duplicates,
            );
            $done = 'resubmitted';
        }

        return redirect()->route('documents.show', $document)->with(
            'success',
            $this->sentMessage($document, $done),
        );
    }

    /**
     * After a submission or resubmission: the reference number, then the
     * status and who it was assigned to.
     */
    private function sentMessage(Document $document, string $done): string
    {
        $reviewer = $this->assignments->openAssignmentOf($document)?->reviewer;

        return "{$document->reference_number} {$done}\n".implode(' · ', array_filter([$document->status, $reviewer?->full_name]));
    }

    private function authorizeResubmission(Request $request, Document $document): void
    {
        if ($document->submitter_id !== $request->user()->id) {
            $this->deny("Only the Document Source who submitted {$document->reference_number} can resubmit it.");
        }

        if ($document->status !== Document::STATUS_RETURNED) {
            $this->deny("{$document->reference_number} can only be resubmitted after it is returned. Its status is {$document->status}.");
        }
    }

    private function authorizeCancelled(Request $request, Document $document): void
    {
        if ($document->submitter_id !== $request->user()->id) {
            $this->deny("Only the submitter can correct {$document->reference_number}.");
        }

        if ($document->status !== Document::STATUS_CANCELLED) {
            $this->deny("{$document->reference_number} is not cancelled. Its status is {$document->status}.");
        }
    }

    /**
     * Fields of a (first) submission.
     *
     * @return array<string, mixed>
     */
    private function validateSubmission(Request $request, User $submitter, bool $keepingFiles = false): array
    {
        $level = $this->workflow->firstLevelFor($submitter);
        $options = $this->workflow->firstReviewerOptionsFor($submitter);
        if ($options->isEmpty()) {
            throw ValidationException::withMessages(['first_reviewer_id' => WorkflowService::NO_AVAILABLE_REVIEWER]);
        }

        return $request->validate([
            'description' => ['nullable', 'string', 'max:2000'],
            'document_type' => ['required', Rule::in($this->documentTypeNames())],
            // "Other" needs the submitter to say what kind of document it is.
            'document_type_other' => ['exclude_unless:document_type,Other', 'required', 'string', 'max:100'],
            ...$this->attachmentRules($request, $keepingFiles),
            // Level 3 has no choice: the service assigns the Division Chief.
            'first_reviewer_id' => $level === 3 ? ['exclude'] : $this->reviewerRules($submitter, $options),
        ], [
            ...$this->attachmentMessages(),
            ...$this->reviewerMessages($level),
            'document_type_other.required' => 'Type what kind of document this is.',
        ], $this->attachmentAttributes($request));
    }

    /**
     * Fields of a resubmission. The reviewer is only asked for when the
     * first reviewer is no longer available.
     *
     * @return array<string, mixed>
     */
    private function validateResubmission(Request $request, Document $document, bool $keepingFiles = false): array
    {
        $needsReplacement = $this->workflow->resubmissionReviewerFor($document) === null;
        $options = $this->workflow->resubmissionOptionsFor($document);
        if ($needsReplacement && $options->isEmpty()) {
            throw ValidationException::withMessages(['first_reviewer_id' => WorkflowService::NO_AVAILABLE_REVIEWER]);
        }

        return $request->validate([
            ...$this->attachmentRules($request, $keepingFiles),
            'change_note' => ['required', 'string', 'max:2000'],
            'first_reviewer_id' => $needsReplacement ? $this->reviewerRules($request->user(), $options) : ['exclude'],
        ], [
            ...$this->attachmentMessages(),
            ...$this->reviewerMessages($document->first_review_level),
            'change_note.required' => 'Describe what you changed in this revision.',
        ], $this->attachmentAttributes($request));
    }

    /**
     * The attachments of the submission before the cancelled resubmission:
     * the version before it (the previous revision, or the original).
     *
     * @return Collection<int, Attachment>
     */
    private function submissionBeforeTheCancelledOne(Document $document): Collection
    {
        $cancelled = $this->assignments->currentVersionOf($document);

        return $document->versions()
            ->whereNull('replaced_at')
            ->where('version_number', $cancelled->version_number - 1)
            ->first()
            ?->attachments ?? new Collection;
    }

    /**
     * Who the document goes to first. At Level 3 (a Section Head's document)
     * it is the Division Chief, shown but not chosen.
     *
     * @return array<string, mixed>
     */
    private function firstReviewProps(User $submitter): array
    {
        $level = $this->workflow->firstLevelFor($submitter);

        return [
            'level' => $level,
            'label' => self::REVIEWER_LABELS[$level],
            'reviewers' => $this->people($this->workflow->firstReviewerOptionsFor($submitter)),
            'noneAvailable' => WorkflowService::NO_AVAILABLE_REVIEWER,
        ];
    }

    /**
     * The resubmission form's document: an edited Google Doc keeps its link,
     * so the last links are filled in again. Uploaded files need a new
     * upload (or, when correcting a cancelled resubmission, can be kept).
     *
     * @return array<string, mixed>
     */
    private function resubmissionDocumentProps(Document $document): array
    {
        $latest = $this->assignments->currentVersionOf($document)->attachments;

        return [
            'id' => $document->id,
            'reference_number' => $document->reference_number,
            'document_type' => $document->typeLabel(),
            'source_type' => $this->sourceTypeOf($latest),
            'links' => $latest->where('kind', Attachment::KIND_LINK)->pluck('link_url')->values(),
        ];
    }

    /**
     * Back to the first reviewer, or a picker when they are no longer available.
     *
     * @return array<string, mixed>
     */
    private function resubmitToProps(Document $document): array
    {
        $level = $document->first_review_level;
        $goesBackTo = $this->workflow->resubmissionReviewerFor($document);

        return [
            'level' => $level,
            'label' => self::REVIEWER_LABELS[$level],
            'reviewer' => $goesBackTo ? $this->people(collect([$goesBackTo]))[0] : null,
            'previousReviewer' => $document->firstReviewer?->full_name,
            'reviewers' => $goesBackTo ? [] : $this->people($this->workflow->resubmissionOptionsFor($document)),
            'noneAvailable' => WorkflowService::NO_AVAILABLE_REVIEWER,
        ];
    }

    /**
     * Reviewer options as the forms show them.
     *
     * @param  iterable<User>  $users
     * @return list<array{id: int, name: string, email: string}>
     */
    private function people(iterable $users): array
    {
        return collect($users)->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name, 'email' => $u->email])->values()->all();
    }

    /**
     * The document types for the dropdown, in their fixed order.
     *
     * @return list<string>
     */
    private function documentTypeNames(): array
    {
        return DocumentType::orderBy('id')->pluck('name')->all();
    }

    /**
     * The form's "link" or "file" for a version's attachments.
     *
     * @param  Collection<int, Attachment>  $attachments
     */
    private function sourceTypeOf(Collection $attachments): string
    {
        return $attachments->first()?->kind === Attachment::KIND_FILE ? self::SOURCE_FILE : self::SOURCE_LINK;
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
            'googleAccountEmail' => $this->drive->accountEmail(),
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
     * each. Never both. When correcting a cancelled document, its uploaded
     * files may be kept instead ($keepingFiles).
     *
     * @return array<string, mixed>
     */
    private function attachmentRules(Request $request, bool $keepingFiles = false): array
    {
        return [
            'source_type' => [
                'required',
                Rule::in([self::SOURCE_LINK, self::SOURCE_FILE]),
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
                        $fail(AttachmentService::LINK_RULE_MESSAGE);
                    }
                },
                'distinct',
            ],
            'files' => $keepingFiles ? ['exclude'] : ['exclude_unless:source_type,file', 'required', 'array', 'max:'.AttachmentService::MAX_FILES],
            'files.*' => $keepingFiles ? ['exclude'] : [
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
     * @param  array<int, LinkCheck>  $checks
     * @return list<array<string, mixed>>
     */
    private function attachmentRowsFrom(array $validated, array $checks): array
    {
        return $validated['source_type'] === self::SOURCE_LINK
            ? $this->attachments->linkRows($validated['links'], $checks)
            : $this->attachments->storeUploads($validated['files']);
    }

    /**
     * Check the validated links or files for duplicates of other documents
     * and, when $previous is given, for "nothing changed" since it.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<int, LinkCheck>  $checks
     * @param  Collection<int, Attachment>|null  $previous
     */
    private function duplicateCheck(array $validated, array $checks, ?Document $document = null, ?Collection $previous = null): DuplicateCheck
    {
        return $this->duplicates->check(
            $validated['source_type'],
            $validated['links'] ?? [],
            $validated['files'] ?? [],
            $document,
            $previous,
            $checks,
        );
    }

    /**
     * Check every submitted link with Google Drive. A link that can't be used
     * is an error on its row. A Drive file link has to be read: without that
     * nobody knows what kind of file it is.
     *
     * @param  array<string, mixed>  $validated
     * @return array<int, LinkCheck>
     *
     * @throws ValidationException
     */
    private function checkLinks(array $validated): array
    {
        if ($validated['source_type'] !== self::SOURCE_LINK) {
            return [];
        }

        $checks = $this->drive->checkAll($validated['links']);

        $errors = [];
        foreach ($checks as $i => $check) {
            $isDriveFile = AttachmentService::isDriveFileUrl($validated['links'][$i]);
            $error = match (true) {
                $check->error !== null => $check->error,
                $isDriveFile && $check->result === Attachment::CHECK_NOT_SHARED => "Share this Drive file with {$this->drive->accountEmail()} as Viewer so DocuFlow can check its file type, or upload the file instead.",
                $isDriveFile && $check->result === Attachment::CHECK_GOOGLE_UNREACHABLE => "DocuFlow couldn't reach Google Drive to check this file. Try again later, or upload the file instead.",
                default => null,
            };
            if ($error !== null) {
                $errors["links.{$i}"] = $error;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $checks;
    }

    /**
     * The warning about Docs, Sheets or Slides links that can't be read, or
     * null when there is none or the submitter continues anyway.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<int, LinkCheck>  $checks
     * @return array<string, mixed>|null
     */
    private function linkWarning(Request $request, array $validated, array $checks): ?array
    {
        $linksThatAre = fn (string $result) => array_values(array_intersect_key(
            $validated['links'] ?? [],
            array_filter($checks, fn (LinkCheck $check) => $check->result === $result),
        ));
        $notShared = $linksThatAre(Attachment::CHECK_NOT_SHARED);
        $unreachable = $linksThatAre(Attachment::CHECK_GOOGLE_UNREACHABLE);

        if (($notShared === [] && $unreachable === []) || $request->boolean('confirm_link_check')) {
            return null;
        }

        return [
            'kind' => 'links',
            'not_shared' => $notShared,
            'unreachable' => $unreachable,
            'account' => $this->drive->accountEmail(),
        ];
    }
}
