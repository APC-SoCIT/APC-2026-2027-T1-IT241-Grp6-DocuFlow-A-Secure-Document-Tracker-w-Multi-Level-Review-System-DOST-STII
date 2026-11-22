<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

/**
 * Several links or several files per submission: the limits, storage,
 * preview data, downloads, and the copy of older single attachments.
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
            'l1_reviewer_id' => $this->l1->id,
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
        $attachments = $document->attachments()->get();
        $this->assertSame(['Report.pdf', 'Annex A.pdf', 'Annex B.pdf'], $attachments->pluck('file_name')->all());
        $this->assertSame([Attachment::KIND_FILE], $attachments->pluck('kind')->unique()->values()->all());
        $this->assertNull($attachments->first()->revision_id, 'the original submission has no revision');

        $report = $attachments->first();
        $this->assertStringStartsWith('documents/', $report->file_path);
        Storage::assertExists($report->file_path);
        $this->assertSame(strlen('%PDF-1.4 report'), $report->file_size);
        $this->assertSame(hash('sha256', '%PDF-1.4 report'), $report->hash);
        $this->assertSame(100 * 1024, $attachments[1]->file_size);
    }

    public function test_several_links_keep_their_google_file_id(): void
    {
        $this->submit([
            'source_type' => 'link',
            'links' => [
                'https://docs.google.com/document/d/doc-ID_1/edit',
                'https://drive.google.com/file/d/drive-ID_2/view?usp=sharing',
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(
            ['doc-ID_1', 'drive-ID_2'],
            Document::sole()->attachments()->pluck('google_file_id')->all(),
        );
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
            ->assertSessionHasErrors(['links.0' => 'Use a Google Workspace link from docs.google.com or drive.google.com.']);
        $this->submit(['source_type' => 'link', 'links' => ['https://docs.google.com.evil.example/d/a']])
            ->assertSessionHasErrors('links.0');
        $this->submit(['source_type' => 'link', 'links' => [
            'https://docs.google.com/document/d/a/edit',
            'https://docs.google.com/document/d/a/edit',
        ]])->assertSessionHasErrors(['links.1' => 'This link is already in the list.']);

        $eleven = array_map(fn ($i) => "https://docs.google.com/document/d/doc{$i}/edit", range(1, 11));
        $this->submit(['source_type' => 'link', 'links' => $eleven])
            ->assertSessionHasErrors(['links' => 'You can attach up to 10 links.']);
        $this->submit(['source_type' => 'link', 'links' => array_slice($eleven, 0, 10)])
            ->assertSessionHasNoErrors();
        $this->assertSame(10, Document::sole()->attachments()->count());
    }

    public function test_file_size_and_count_limits(): void
    {
        // Each file: 10 MB at most.
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('big.pdf', 11 * 1024)]])
            ->assertSessionHasErrors(['files.0' => 'big.pdf must be 10 MB or smaller.']);

        // Four 9 MB files (36 MB) are fine.
        $this->submit(['source_type' => 'file', 'files' => array_map(fn ($i) => $this->pdf("part{$i}.pdf", 9 * 1024), range(1, 4))])
            ->assertSessionHasNoErrors();
        $this->assertSame(4, Document::sole()->attachments()->count());

        // Over 100 MB in total is not: twelve 9 MB files are 108 MB.
        $this->submit(['source_type' => 'file', 'files' => array_map(fn ($i) => $this->pdf("part{$i}.pdf", 9 * 1024), range(1, 12))])
            ->assertSessionHasErrors(['files' => 'The files must be 100 MB or smaller in total.']);

        // No more than 20 files, PHP's upload limit.
        $this->submit(['source_type' => 'file', 'files' => array_map(fn ($i) => $this->pdf("page{$i}.pdf", 10), range(1, 21))])
            ->assertSessionHasErrors(['files' => 'You can upload up to 20 files at a time.']);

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
                ->where('googleAccountEmail', config('docuflow.google_account_email'))
                ->where('attachmentLimits.maxLinks', 10));

        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'file',
            'files' => [$this->pdf('v2.pdf'), $this->pdf('v2 annex.pdf')],
            'change_note' => 'Now as PDFs.',
        ])->assertSessionHasNoErrors();

        $revision = $document->revisions()->sole();
        $this->assertSame(['v2.pdf', 'v2 annex.pdf'], $revision->attachments()->pluck('file_name')->all());
        $this->assertSame([$document->id], $revision->attachments()->pluck('document_id')->unique()->all());
        $this->assertSame(['https://docs.google.com/document/d/v1/edit'], $document->attachments()->pluck('url')->all());
        $this->assertSame(['v2.pdf', 'v2 annex.pdf'], $document->latestAttachments()->pluck('file_name')->all());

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
        $docx = $document->attachments()->first();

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
        $attachment = $document->attachments()->sole();

        $this->actingAs($this->l1)->get(route('attachments.view', $attachment))->assertOk();
        $this->assertSame(0, AuditLog::where('action', AuditLog::FILE_DOWNLOADED)->count());

        $this->actingAs($this->l1)->get(route('attachments.download', $attachment))->assertOk();
        $this->actingAs($this->source)->get(route('attachments.download', $attachment))->assertOk();

        $rows = AuditLog::where('action', AuditLog::FILE_DOWNLOADED)->orderBy('id')->get();
        $this->assertSame([$this->l1->id, $this->source->id], $rows->pluck('user_id')->all());
        $this->assertSame([$document->id], $rows->pluck('document_id')->unique()->all());
        $this->assertSame(
            ['attachment_id' => $attachment->id, 'file_name' => 'report.pdf', 'revision_number' => null],
            $rows->first()->details,
        );
    }

    public function test_downloads_follow_the_document_access_rules(): void
    {
        $this->submit(['source_type' => 'file', 'files' => [$this->pdf('report.pdf')]]);
        $attachment = Document::sole()->attachments()->sole();

        // The L2 has no part in this document yet.
        $this->actingAs($this->l2)->get(route('attachments.download', $attachment))->assertForbidden();
        $this->actingAs($this->l2)->get(route('attachments.view', $attachment))->assertForbidden();
        $this->assertSame(0, AuditLog::where('action', AuditLog::FILE_DOWNLOADED)->count());

        // A link has no file to download.
        $this->submit(['source_type' => 'link', 'links' => ['https://docs.google.com/document/d/a/edit']]);
        $link = Attachment::where('kind', Attachment::KIND_LINK)->sole();
        $this->actingAs($this->source)->get(route('attachments.download', $link))->assertNotFound();
    }

    public function test_the_migration_copies_each_existing_link_or_file(): void
    {
        $migration = require database_path('migrations/2026_11_22_000002_create_attachments_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('attachments'));

        // Saved the old way: one link or one file on the document or revision row.
        $document = fn (string $ref, array $columns) => DB::table('documents')->insertGetId([
            'reference_number' => $ref,
            'document_type' => 'Policy Draft',
            'status' => Document::STATUS_PENDING_L1,
            'current_review_level' => 1,
            'submitted_by' => $this->source->id,
            'submitted_at' => '2026-10-01 02:00:00',
            'created_at' => '2026-10-01 02:00:00',
            'updated_at' => '2026-10-01 02:00:00',
            ...$columns,
        ]);
        Storage::put('documents/old.pdf', '%PDF-1.4 old');
        Storage::put('documents/revised.docx', 'PK revised');

        $withLink = $document('POLICY-2026-00001', ['google_workspace_link' => 'https://docs.google.com/document/d/old-id/edit']);
        // An early upload saved before original names were kept.
        $withFile = $document('POLICY-2026-00002', ['file_path' => 'documents/old.pdf', 'file_name' => null]);
        $withMissingFile = $document('POLICY-2026-00003', ['file_path' => 'documents/gone.pdf', 'file_name' => 'gone.pdf']);
        $revisionId = DB::table('document_revisions')->insertGetId([
            'document_id' => $withLink,
            'revision_number' => 1,
            'change_note' => 'Now a Word file.',
            'file_path' => 'documents/revised.docx',
            'file_name' => 'Revised Policy.docx',
            'submitted_by' => $this->source->id,
            'created_at' => '2026-10-05 02:00:00',
            'updated_at' => '2026-10-05 02:00:00',
        ]);

        $migration->up();

        $rows = DB::table('attachments')->orderBy('id')->get();
        $this->assertCount(4, $rows);

        $link = $rows->firstWhere('document_id', $withLink);
        $this->assertSame('link', $link->kind);
        $this->assertNull($link->revision_id);
        $this->assertSame('https://docs.google.com/document/d/old-id/edit', $link->url);
        $this->assertSame('old-id', $link->google_file_id);

        $file = $rows->firstWhere('document_id', $withFile);
        $this->assertSame('file', $file->kind);
        $this->assertSame('documents/old.pdf', $file->file_path);
        $this->assertSame('Policy Draft.pdf', $file->file_name);
        $this->assertEquals(strlen('%PDF-1.4 old'), $file->file_size);
        $this->assertSame(hash('sha256', '%PDF-1.4 old'), $file->hash);

        $missing = $rows->firstWhere('document_id', $withMissingFile);
        $this->assertSame('gone.pdf', $missing->file_name);
        $this->assertNull($missing->file_size);
        $this->assertNull($missing->hash);

        $revised = $rows->firstWhere('revision_id', $revisionId);
        $this->assertEquals($withLink, $revised->document_id);
        $this->assertSame('Revised Policy.docx', $revised->file_name);
        $this->assertSame('2026-10-05 02:00:00', $revised->created_at);

        // The documents still show their attachment through the new relations.
        $this->assertSame('Revised Policy.docx', Document::find($withLink)->latestAttachments()->sole()->file_name);
        $this->assertSame('Policy Draft.pdf', Document::find($withFile)->latestAttachments()->sole()->file_name);
    }
}
