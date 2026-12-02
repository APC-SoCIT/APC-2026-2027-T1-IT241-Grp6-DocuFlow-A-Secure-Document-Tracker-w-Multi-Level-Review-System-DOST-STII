<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Task 2.1: document detail and history (stories #2, #3, #4).
 */
class DocumentDetailTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    private User $l1b;

    private User $l2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Storage::fake();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
    }

    private function submit(array $overrides = []): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/abc123/edit'],
            'first_reviewer_id' => $this->l1->id,
            ...$overrides,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    private function act(User $reviewer, Document $document, array $data): void
    {
        $this->actingAs($reviewer)->post(route('reviews.store', $document), [
            'remarks' => 'Reviewed.',
            ...$data,
        ])->assertSessionHasNoErrors();
    }

    public function test_details_show_level_reviewer_tat_and_overdue(): void
    {
        // Submitted on a Monday (working days: Monday to Thursday).
        $this->travelTo(Carbon::parse('2026-10-05 10:00', 'Asia/Manila'));
        $document = $this->submit();

        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn ($page) => $page
                ->where('document.review_level', 1)
                ->where('document.assigned_reviewer', $this->l1->full_name)
                ->where('document.tat_days', 0)
                ->where('document.tat_is_final', false)
                ->where('document.is_overdue', false)
                ->where('document.revision_count', 0)
                ->has('revisions', 0)
                ->where('originalAttachments.0.kind', 'link')
                ->where('originalAttachments.0.embed_url', 'https://docs.google.com/document/d/abc123/preview'));

        // Working day 6 is Wednesday the following week: overdue (more than 5),
        // marked by the daily check.
        $this->travelTo(Carbon::parse('2026-10-13 10:00', 'Asia/Manila'));
        $this->artisan('docuflow:overdue-reminders')->assertSuccessful();
        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn ($page) => $page
                ->where('document.tat_days', 5)
                ->where('document.is_overdue', false));
        $this->travelTo(Carbon::parse('2026-10-14 10:00', 'Asia/Manila'));
        $this->artisan('docuflow:overdue-reminders')->assertSuccessful();
        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn ($page) => $page
                ->where('document.tat_days', 6)
                ->where('document.is_overdue', true));

        // Forwarding stops the clock: the L2 starts at 0 working days.
        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id]);
        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn ($page) => $page
                ->where('document.review_level', 2)
                ->where('document.assigned_reviewer', $this->l2->full_name)
                ->where('document.tat_days', 0)
                ->where('document.is_overdue', false));
    }

    public function test_returned_document_shows_final_tat_remarks_and_full_history(): void
    {
        // Monday to Thursday, so every day here is a working day.
        $this->travelTo(Carbon::parse('2026-10-05 10:00', 'Asia/Manila'));
        $document = $this->submit();

        // Returned two working days later.
        $this->travelTo(Carbon::parse('2026-10-07 10:00', 'Asia/Manila'));
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Add the budget table.']);

        $this->travelTo(Carbon::parse('2026-10-07 15:00', 'Asia/Manila'));
        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/abc123v2/edit'],
            'change_note' => 'Added the budget table.',
        ])->assertSessionHasNoErrors();

        // Returned the next working day: a final TAT of 1.
        $this->travelTo(Carbon::parse('2026-10-08 10:00', 'Asia/Manila'));
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Totals are wrong.']);

        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn ($page) => $page
                ->where('document.review_level', null)
                ->where('document.assigned_reviewer', null)
                ->where('document.tat_days', 1)
                ->where('document.tat_is_final', true)
                ->where('document.is_overdue', false)
                // Latest return remarks at the top of the page.
                ->where('lastReturn.remarks', 'Totals are wrong.')
                // Revision history: the one resubmission.
                ->where('document.revision_count', 1)
                ->has('revisions', 1)
                ->where('revisions.0.revision_number', 1)
                ->where('revisions.0.submitted_by', $this->source->full_name)
                ->where('revisions.0.change_note', 'Added the budget table.')
                // Review remarks history: the original (null), then revision 1.
                ->has('reviews', 2)
                ->where('reviews.0.revision_number', null)
                ->where('reviews.0.remarks', 'Add the budget table.')
                ->where('reviews.0.tat_days', 2)
                ->where('reviews.1.revision_number', 1)
                ->where('reviews.1.reviewer', $this->l1->full_name)
                ->where('reviews.1.action', 'Returned')
                ->where('reviews.1.review_level', 1));
    }

    public function test_an_uploaded_file_keeps_its_original_name(): void
    {
        $document = $this->submit([
            'source_type' => 'file',
            'links' => [],
            'files' => [UploadedFile::fake()->create('Budget Proposal 2026.pdf', 100, 'application/pdf')],
        ]);

        $attachment = $document->currentVersion->attachments()->sole();
        $this->assertSame('Budget Proposal 2026.pdf', $attachment->file_name);
        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn ($page) => $page
                ->where('originalAttachments.0.name', 'Budget Proposal 2026.pdf')
                ->where('originalAttachments.0.embed_url', route('attachments.view', $attachment))
                ->where('originalAttachments.0.download_url', route('attachments.download', $attachment)));
        $this->actingAs($this->source)->get(route('attachments.view', $attachment))
            ->assertHeader('content-disposition', 'inline; filename="Budget Proposal 2026.pdf"');
        $this->actingAs($this->source)->get(route('attachments.download', $attachment))
            ->assertHeader('content-disposition', 'attachment; filename="Budget Proposal 2026.pdf"');
    }

    public function test_missing_upload_shows_an_error_but_keeps_the_record(): void
    {
        $document = $this->submit([
            'source_type' => 'file',
            'links' => [],
            'files' => [UploadedFile::fake()->create('report.pdf', 100, 'application/pdf')],
        ]);
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Fix page 2.']);

        $attachment = $document->currentVersion->attachments()->sole();
        Storage::delete($attachment->file_path);

        $this->actingAs($this->source)->get(route('attachments.download', $attachment))->assertNotFound();
        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('originalAttachments.0.missing', true)
                ->where('originalAttachments.0.download_url', null)
                ->where('document.reference_number', $document->reference_number)
                ->where('lastReturn.remarks', 'Fix page 2.')
                ->has('revisions', 0)
                ->has('reviews', 1));
    }

    public function test_documents_outside_your_access_show_a_permission_error(): void
    {
        $document = $this->submit();

        $this->actingAs($this->l1b)->get(route('documents.show', $document))
            ->assertRedirect(route('reviews.index'))
            ->assertSessionHas('error', "You don't have permission to view this document.");

        // Not logged in: sent to the login page.
        auth()->logout();
        $this->get(route('documents.show', $document))->assertRedirect(route('login'));
    }
}
