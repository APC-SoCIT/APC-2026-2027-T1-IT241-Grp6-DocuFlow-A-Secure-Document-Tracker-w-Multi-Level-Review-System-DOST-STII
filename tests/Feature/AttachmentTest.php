<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\GoogleDriveService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

/**
 * Several links or several files per submission: the limits, storage,
 * preview data, and downloads.
 */
class AttachmentTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    private User $l2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Storage::fake();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
    }

    private function submit(array $data)
    {
        return $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Report',
            'first_reviewer_id' => $this->l1->id,
            ...$data,
        ]);
    }

    /** A fake PDF of the given size in KB. */
    private function pdf(string $name, int $kilobytes = 100): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
    }

    private function returned(Document $document): Document
    {
        $this->actingAs($this->l1)->post(route('reviews.store', $document), [
            'action' => 'return',
            'remarks' => 'Fix it.',
        ])->assertSessionHasNoErrors();

        return $document->fresh();
    }

    public function test_several_files_are_stored_with_their_name_size_and_hash(): void
    {
        $this->submit([
            'source_type' => 'file',
            'files' => [
                UploadedFile::fake()->createWithContent('Report.pdf', '%PDF-1.4 report'),
                $this->pdf('Annex A.pdf'),
                $this->pdf('Annex B.pdf'),
            ],
        ])->assertSessionHasNoErrors();

        $document = Document::sole();
        $attachments = $document->currentVersion->attachments()->get();
        $this->assertSame(['Report.pdf', 'Annex A.pdf', 'Annex B.pdf'], $attachments->pluck('file_name')->all());
        $this->assertSame([Attachment::KIND_FILE], $attachments->pluck('kind')->unique()->values()->all());
        $this->assertSame(1, $document->currentVersion->version_number, 'the original submission is version 1');
        $this->assertSame([Attachment::CHECK_CHECKED], $attachments->pluck('check_result')->unique()->values()->all());

        $report = $attachments->first();
        $this->assertStringStartsWith('documents/', $report->file_path);
        Storage::assertExists($report->file_path);
        $this->assertSame(strlen('%PDF-1.4 report'), $report->size_bytes);
        $this->assertSame(hash('sha256', '%PDF-1.4 report'), $report->content_hash);
        $this->assertSame('application/pdf', $attachments[1]->mime_type);
        $this->assertSame(100 * 1024, $attachments[1]->size_bytes);
    }

    public function test_several_links_are_saved_with_their_address(): void
    {
        $this->submit([
            'source_type' => 'link',
            'links' => [
                'https://docs.google.com/document/d/doc-ID_1/edit',
                'https://docs.google.com/presentation/d/slides-ID_2/edit',
            ],
        ])->assertSessionHasNoErrors();

        $attachments = Document::sole()->currentVersion->attachments()->get();
        $this->assertSame(
            ['https://docs.google.com/document/d/doc-ID_1/edit', 'https://docs.google.com/presentation/d/slides-ID_2/edit'],
            $attachments->pluck('link_url')->all(),
        );
        // The Google file ID is read from the link when checking for duplicates.
        $this->assertSame([['doc-ID_1'], ['slides-ID_2']], $attachments->map->duplicateKeys()->all());
        $this->assertSame([Attachment::CHECK_CHECKED], $attachments->pluck('check_result')->unique()->values()->all());
        $this->assertNull($attachments->first()->content_hash, 'no hash when Google Drive gave no content');
    }

    public function test_links_and_files_cannot_be_mixed(): void
    {
        $this->submit([
            'source_type' => 'file',
            'links' => ['https://docs.google.com/document/d/a/edit'],
            'files' => [$this->pdf('report.pdf')],
        ])->assertSessionHasErrors(['source_type' => 'Attach Google Workspace links or files, not both.']);

        $this->submit([
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/a/edit'],
            'files' => [$this->pdf('report.pdf')],
        ])->assertSessionHasErrors(['source_type' => 'Attach Google Workspace links or files, not both.']);

        $this->assertSame(0, Document::count());
        $this->assertSame([], Storage::allFiles());
    }

    public function test_link_rules(): void
    {
        $this->submit(['source_type' => 'link', 'links' => []])
            ->assertSessionHasErrors(['links' => 'Add at least one Google Workspace link.']);
        $this->submit(['source_type' => 'link', 'links' => ['']])
            ->assertSessionHasErrors(['links.0' => 'Enter a link, or remove this row.']);
        $this->submit(['source_type' => 'link', 'links' => ['http://docs.google.com/document/d/a/edit']])
            ->assertSessionHasErrors(['links.0' => AttachmentService::LINK_RULE_MESSAGE]);
        $this->submit(['source_type' => 'link', 'links' => ['https://docs.google.com.evil.example/d/a']])
            ->assertSessionHasErrors('links.0');
        $this->submit(['source_type' => 'link', 'links' => [
            'https://docs.google.com/document/d/a/edit',
            'https://docs.google.com/document/d/a/edit',
        ]])->assertSessionHasErrors(['links.1' => 'This link is already in the list.']);

        $six = array_map(fn ($i) => "https://docs.google.com/document/d/doc{$i}/edit", range(1, 6));
        $this->submit(['source_type' => 'link', 'links' => $six])
            ->assertSessionHasErrors(['links' => 'You can attach up to 5 links.']);
        $this->submit(['source_type' => 'link', 'links' => array_slice($six, 0, 5)])
            ->assertSessionHasNoErrors();
        $this->assertSame(5, Document::sole()->currentVersion->attachments()->count());
    }

    public function test_file_size_and_count_limits(): void
    {
        // Each file: 10 MB at most.
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('big.pdf', 11 * 1024)]])
            ->assertSessionHasErrors(['files.0' => 'big.pdf must be 10 MB or smaller.']);

        // Four 9 MB files (36 MB) are fine.
        $this->submit(['source_type' => 'file', 'files' => array_map(fn ($i) => $this->pdf("part{$i}.pdf", 9 * 1024), range(1, 4))])
            ->assertSessionHasNoErrors();
        $this->assertSame(4, Document::sole()->currentVersion->attachments()->count());

        // No more than 5 files.
        $this->submit(['source_type' => 'file', 'files' => array_map(fn ($i) => $this->pdf("page{$i}.pdf", 10), range(1, 6))])
            ->assertSessionHasErrors(['files' => 'You can upload up to 5 files.']);

        $this->submit(['source_type' => 'file', 'files' => []])
            ->assertSessionHasErrors(['files' => 'Choose at least one file to upload.']);

        $this->assertSame(1, Document::count());
        $this->assertCount(4, Storage::allFiles('documents'));
    }

    public function test_a_failed_submission_leaves_no_document_and_no_stored_files(): void
    {
        $this->mock(NotificationService::class)
            ->shouldReceive('notify')
            ->andThrow(new RuntimeException('Notification failed.'));

        $this->withoutExceptionHandling();
        try {
            $this->submit(['source_type' => 'file', 'files' => [$this->pdf('a.pdf'), $this->pdf('b.pdf')]]);
            $this->fail('The submission should have failed.');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, Document::count());
        $this->assertSame(0, Attachment::count());
        $this->assertSame([], Storage::allFiles());
    }

    public function test_resubmission_has_its_own_attachments_and_the_original_keeps_its_own(): void
    {
        $this->submit(['source_type' => 'link', 'links' => ['https://docs.google.com/document/d/v1/edit']]);
        $document = $this->returned(Document::sole());

        // The resubmit form fills in the last links again.
        $this->actingAs($this->source)->get(route('documents.resubmit.edit', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('document.source_type', 'link')
                ->where('document.links', ['https://docs.google.com/document/d/v1/edit'])
                ->where('googleAccountEmail', app(GoogleDriveService::class)->accountEmail())
                ->where('attachmentLimits.maxLinks', 5));

        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'file',
            'files' => [$this->pdf('v2.pdf'), $this->pdf('v2 annex.pdf')],
            'change_note' => 'Now as PDFs.',
        ])->assertSessionHasNoErrors();

        [$original, $revision] = $document->versions()->get()->all();
        $this->assertSame(['v2.pdf', 'v2 annex.pdf'], $revision->attachments()->pluck('file_name')->all());
        $this->assertSame(['https://docs.google.com/document/d/v1/edit'], $original->attachments()->pluck('link_url')->all());
        $this->assertSame(['v2.pdf', 'v2 annex.pdf'], $document->fresh()->currentVersion->attachments()->pluck('file_name')->all());

        // The page sends each submission's attachments, for the preview and the history.
        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('originalAttachments', 1)
                ->where('originalAttachments.0.kind', 'link')
                ->has('revisions.0.attachments', 2)
                ->where('revisions.0.attachments.1.name', 'v2 annex.pdf')
                ->where('revisions.0.attachments.1.extension', 'pdf'));
    }

    public function test_word_and_excel_files_are_download_only(): void
    {
        $this->submit(['source_type' => 'file', 'files' => [
            UploadedFile::fake()->create('notes.docx', 50, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
            UploadedFile::fake()->create('budget.xlsx', 50, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ]])->assertSessionHasNoErrors();
        $document = Document::sole();
        $docx = $document->currentVersion->attachments()->first();

        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('originalAttachments.0.extension', 'docx')
                ->where('originalAttachments.0.embed_url', null)
                ->where('originalAttachments.0.download_url', route('attachments.download', $docx))
                ->where('originalAttachments.1.extension', 'xlsx')
                ->where('originalAttachments.1.embed_url', null));

        // Only PDFs open inline.
        $this->actingAs($this->source)->get(route('attachments.view', $docx))->assertNotFound();
    }

    public function test_every_download_is_recorded_but_the_preview_is_not(): void
    {
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('report.pdf')]]);
        $document = Document::sole();
        $attachment = $document->currentVersion->attachments()->sole();

        $this->actingAs($this->l1)->get(route('attachments.view', $attachment))->assertOk();
        $this->assertSame(0, AuditLog::where('action', AuditLog::FILE_DOWNLOADED)->count());

        $this->actingAs($this->l1)->get(route('attachments.download', $attachment))->assertOk();
        $this->actingAs($this->source)->get(route('attachments.download', $attachment))->assertOk();

        $rows = AuditLog::where('action', AuditLog::FILE_DOWNLOADED)->orderBy('id')->get();
        $this->assertSame([$this->l1->id, $this->source->id], $rows->pluck('actor_id')->all());
        $this->assertSame([$document->id], $rows->pluck('document_id')->unique()->all());
        // No file name in the audit trail.
        $this->assertEquals(['attachment_id' => $attachment->id, 'version' => 1], $rows->first()->new_values);
        $this->assertNull($rows->first()->details);
    }

    public function test_downloads_follow_the_document_access_rules(): void
    {
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('report.pdf')]]);
        $attachment = Document::sole()->currentVersion->attachments()->sole();

        // The L2 has no part in this document yet.
        $this->actingAs($this->l2)->get(route('attachments.download', $attachment))->assertForbidden();
        $this->actingAs($this->l2)->get(route('attachments.view', $attachment))->assertForbidden();
        $this->assertSame(0, AuditLog::where('action', AuditLog::FILE_DOWNLOADED)->count());

        // A link has no file to download.
        $this->submit(['source_type' => 'link', 'links' => ['https://docs.google.com/document/d/a/edit']]);
        $link = Attachment::where('kind', Attachment::KIND_LINK)->sole();
        $this->actingAs($this->source)->get(route('attachments.download', $link))->assertNotFound();
    }
}
