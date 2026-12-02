<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\DuplicateCheckService;
use App\Services\WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * A likely duplicate (same file hash or same Google file) and an unchanged
 * resubmission are only saved after the submitter confirms them.
 */
class DuplicateCheckTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Storage::fake();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
    }

    private function pdf(string $content, string $name = 'report.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4 {$content}");
    }

    private function submit(array $data)
    {
        return $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'first_reviewer_id' => $this->l1->id,
            ...$data,
        ]);
    }

    private function returned(Document $document): Document
    {
        $this->actingAs($this->l1)->post(route('reviews.store', $document), [
            'action' => 'return',
            'remarks' => 'Fix it.',
        ])->assertSessionHasNoErrors();

        return $document->fresh();
    }

    private function resubmit(Document $document, array $data)
    {
        return $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'change_note' => 'Fixed.',
            ...$data,
        ]);
    }

    public function test_the_same_pdf_twice_shows_the_first_documents_reference_number(): void
    {
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('budget')]])->assertSessionHasNoErrors();
        $first = Document::sole();

        // Same content, another name: still the same file.
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('budget', 'Budget copy.pdf')]])
            ->assertRedirect(route('documents.create'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('submissionWarning', ['kind' => 'duplicate', 'reference_number' => $first->reference_number]);

        // Nothing saved, nothing stored.
        $this->assertSame(1, Document::count());
        $this->assertCount(1, Storage::allFiles('documents'));

        // The form shows it.
        $this->actingAs($this->source)->get(route('documents.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('flash.submissionWarning.reference_number', $first->reference_number));
    }

    public function test_submit_anyway_saves_it_and_the_reviewer_sees_the_warning(): void
    {
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('budget')]]);
        $first = Document::sole();

        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('budget')], 'confirm_duplicate' => 1])
            ->assertSessionHasNoErrors();

        $second = Document::latest('id')->firstOrFail();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame("Possible duplicate of {$first->reference_number}", $second->duplicate_warning);
        $this->assertNull($first->fresh()->duplicate_warning);

        $ignored = AuditLog::where('action', AuditLog::DUPLICATE_WARNING_IGNORED)->sole();
        $this->assertSame($second->id, $ignored->document_id);
        $this->assertSame($this->source->id, $ignored->actor_id);
        $this->assertSame("Possible duplicate of {$first->reference_number}.", $ignored->details);
        // Saved on the new attachment that matched.
        $this->assertSame($first->reference_number, $second->currentVersion->attachments()->sole()->duplicate_reference);
        $this->assertNull($first->currentVersion->attachments()->sole()->duplicate_reference);

        // The assigned reviewer sees it above the review card; the submitter has no review card.
        $this->actingAs($this->l1)->get(route('documents.show', $second))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('review.duplicateWarning', "Possible duplicate of {$first->reference_number}"));
        $this->actingAs($this->source)->get(route('documents.show', $second))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('review', null));
    }

    public function test_links_to_the_same_google_file_are_duplicates(): void
    {
        $this->submit(['source_type' => 'link', 'links' => ['https://docs.google.com/document/d/FILE-1/edit']]);
        $first = Document::sole();

        // Another address for the same file.
        $this->submit(['source_type' => 'link', 'links' => [
            'https://docs.google.com/document/d/FILE-2/edit',
            'https://docs.google.com/document/d/FILE-1/view?usp=sharing',
        ]])->assertSessionHas('submissionWarning', ['kind' => 'duplicate', 'reference_number' => $first->reference_number]);

        // A different file is fine.
        $this->submit(['source_type' => 'link', 'links' => ['https://docs.google.com/document/d/FILE-3/edit']])
            ->assertSessionMissing('submissionWarning');
        $this->assertSame(2, Document::count());
    }

    public function test_a_submission_is_recorded_in_the_audit_log(): void
    {
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('one'), $this->pdf('two', 'annex.pdf')]]);

        $row = AuditLog::where('action', AuditLog::DOCUMENT_SUBMITTED)->sole();
        $this->assertSame(Document::sole()->id, $row->document_id);
        $this->assertSame(['version' => 1, 'attachments' => 2], $row->new_values);
        $this->assertSame(0, AuditLog::where('action', AuditLog::DUPLICATE_WARNING_IGNORED)->count());
    }

    public function test_resubmitting_the_exact_same_file_shows_nothing_changed(): void
    {
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('v1')]]);
        $document = $this->returned(Document::sole());

        $this->resubmit($document, ['source_type' => 'file', 'files' => [$this->pdf('v1', 'renamed.pdf')]])
            ->assertRedirect(route('documents.resubmit.edit', $document))
            ->assertSessionHas('submissionWarning', ['kind' => 'unchanged']);
        $this->assertSame(0, $document->fresh()->revision_count);

        // Submit Anyway.
        $this->resubmit($document, ['source_type' => 'file', 'files' => [$this->pdf('v1')], 'confirm_duplicate' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $document->fresh()->revision_count);
        $this->assertSame(Document::STATUS_PENDING_L1, $document->fresh()->status);
        $this->assertSame('Nothing changed since the last submission.', AuditLog::where('action', AuditLog::DUPLICATE_WARNING_IGNORED)->sole()->details);
        $this->assertSame(['version' => 2, 'attachments' => 1], AuditLog::where('action', AuditLog::DOCUMENT_RESUBMITTED)->sole()->new_values);
        $this->assertTrue($document->fresh()->currentVersion->unchanged_warning, 'the version keeps the nothing-changed warning');
    }

    public function test_resubmitting_the_same_links_shows_nothing_changed(): void
    {
        $links = ['https://docs.google.com/document/d/A/edit', 'https://docs.google.com/spreadsheets/d/B/edit'];
        $this->submit(['source_type' => 'link', 'links' => $links]);
        $document = $this->returned(Document::sole());

        // Same files, in another order.
        $this->resubmit($document, ['source_type' => 'link', 'links' => array_reverse($links)])
            ->assertSessionHas('submissionWarning', ['kind' => 'unchanged']);

        // One file more is a change.
        $this->resubmit($document, ['source_type' => 'link', 'links' => [...$links, 'https://docs.google.com/document/d/C/edit']])
            ->assertSessionMissing('submissionWarning');
        $this->assertSame(1, $document->fresh()->revision_count);
    }

    public function test_switching_from_links_to_files_is_a_change(): void
    {
        $this->submit(['source_type' => 'link', 'links' => ['https://docs.google.com/document/d/A/edit']]);
        $document = $this->returned(Document::sole());

        $this->resubmit($document, ['source_type' => 'file', 'files' => [$this->pdf('as a pdf')]])
            ->assertSessionMissing('submissionWarning');
        $this->assertSame(1, $document->fresh()->revision_count);
    }

    public function test_a_resubmission_is_checked_against_other_documents_but_not_itself(): void
    {
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('other document')]]);
        $other = Document::sole();
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('v1')]]);
        $document = $this->returned(Document::latest('id')->firstOrFail());

        // The other document's file: a duplicate of it.
        $this->resubmit($document, ['source_type' => 'file', 'files' => [$this->pdf('other document')]])
            ->assertSessionHas('submissionWarning', ['kind' => 'duplicate', 'reference_number' => $other->reference_number]);
        $this->resubmit($document, ['source_type' => 'file', 'files' => [$this->pdf('other document')], 'confirm_duplicate' => 1]);
        $this->assertSame("Possible duplicate of {$other->reference_number}", $document->fresh()->duplicate_warning);

        // Its own earlier file (not the latest one) is not a duplicate. And a
        // resubmission with no duplicate clears the old warning.
        $document = $this->returned($document);
        $this->resubmit($document, ['source_type' => 'file', 'files' => [$this->pdf('v1')]])
            ->assertSessionMissing('submissionWarning');
        $this->assertNull($document->fresh()->duplicate_warning);
        $this->assertSame(2, $document->fresh()->revision_count);
    }

    public function test_a_file_that_cannot_be_hashed_is_skipped_and_recorded(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dup');
        file_put_contents($path, '%PDF-1.4 gone');
        $file = new UploadedFile($path, 'gone.pdf', 'application/pdf', null, true);
        unlink($path);

        $check = app(DuplicateCheckService::class)->check('file', [], [$file]);

        $this->assertFalse($check->needsConfirmation());
        $this->assertSame(['gone.pdf'], $check->unchecked);

        app(WorkflowService::class)->submit(
            $this->source, DocumentType::where('name', 'Memo')->firstOrFail(), null, null,
            [['kind' => 'Link', 'link_url' => 'https://docs.google.com/document/d/x/edit', 'check_result' => 'Checked']],
            $this->l1->id,
            $check,
        );
        $this->assertSame(
            ['version' => 1, 'attachments' => 1, 'files_not_checked_for_duplicates' => 1],
            AuditLog::where('action', AuditLog::DOCUMENT_SUBMITTED)->sole()->new_values,
        );
    }
}
