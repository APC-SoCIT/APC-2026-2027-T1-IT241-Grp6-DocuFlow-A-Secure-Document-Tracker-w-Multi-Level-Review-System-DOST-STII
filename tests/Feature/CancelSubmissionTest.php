<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\ReviewAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Cancel Submission: before the first reviewer opens it, the submitter can
 * withdraw a submission or resubmission, correct it and send it again.
 */
class CancelSubmissionTest extends TestCase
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

    private function link(): string
    {
        return 'https://docs.google.com/document/d/'.Str::random(12).'/edit';
    }

    private function submit(array $data = []): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => [$this->link()],
            'first_reviewer_id' => $this->l1->id,
            ...$data,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    private function cancel(Document $document, string $reason = 'Wrong file attached')
    {
        return $this->actingAs($this->source)->post(route('documents.cancel', $document), ['reason' => $reason]);
    }

    private function correct(Document $document, array $data)
    {
        return $this->actingAs($this->source)->post(route('documents.cancelled.update', $document), $data);
    }

    public function test_cancel_then_correct_keeps_the_reference_number_and_notifies_the_l1_again(): void
    {
        $document = $this->submit();
        $reference = $document->reference_number;
        $cancelledVersion = $document->currentVersion;
        $this->travel(1)->hours();

        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canCancel', true));

        $notificationsBefore = Notification::count();
        $this->cancel($document)
            ->assertRedirect(route('documents.cancelled.edit', $document))
            ->assertSessionHas('info', "Submission of {$document->reference_number} cancelled\nMake your corrections and submit it again.");

        $document->refresh();
        $this->assertSame(Document::STATUS_CANCELLED, $document->status);
        $this->assertSame(Document::CANCELLED_FROM_SUBMISSION, $document->cancelled_from);
        $this->assertNull($document->assigned_reviewer);
        $ended = $cancelledVersion->reviewAssignments()->sole();
        $this->assertSame(ReviewAssignment::END_CANCELLED, $ended->end_reason, 'the assignment ends');
        $this->assertNotNull($ended->tat_working_days, 'its TAT is saved');
        $this->assertSame($notificationsBefore, Notification::count(), 'nobody is notified of a cancellation');
        $cancelled = AuditLog::where('action', AuditLog::SUBMISSION_CANCELLED)->sole();
        $this->assertSame('Wrong file attached', $cancelled->details);
        $this->assertEquals(['version' => 1, 'attempt' => 1], $cancelled->new_values);

        // Opening it (e.g. from My documents) goes to the filled-in form.
        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertRedirect(route('documents.cancelled.edit', $document));
        $this->actingAs($this->source)->get(route('documents.cancelled.edit', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Documents/Create')
                ->where('document.reference_number', $reference)
                ->where('document.document_type', 'Memo')
                ->where('document.first_reviewer_id', $this->l1->id)
                ->where('document.links', [$cancelledVersion->attachments()->value('link_url')])
                ->where('correcting.reason', 'Wrong file attached'));

        // Corrected: another link and another L1.
        $this->travel(1)->hours();
        $newLink = $this->link();
        $this->correct($document, [
            'document_type' => 'Memo',
            'description' => 'Now with the right file.',
            'source_type' => 'link',
            'links' => [$newLink],
            'first_reviewer_id' => $this->l1b->id,
        ])->assertSessionHasNoErrors()->assertRedirect(route('documents.show', $document));

        $document->refresh();
        $this->assertSame($reference, $document->reference_number);
        $this->assertSame(Document::STATUS_PENDING_L1, $document->status);
        $this->assertNull($document->cancelled_from);
        $this->assertSame($this->l1b->id, $document->assigned_reviewer?->id);
        $this->assertSame($this->l1b->id, $document->first_reviewer_id);
        $this->assertSame('Now with the right file.', $document->description);

        // The cancelled version is replaced by version 1, attempt 2.
        $this->assertNotNull($cancelledVersion->fresh()->replaced_at);
        $current = $document->currentVersion;
        $this->assertSame([1, 2], [$current->version_number, $current->attempt_number]);
        $this->assertSame([$newLink], $current->attachments()->pluck('link_url')->all(), 'the new attachments belong to the new attempt');
        $this->assertSame(0, $document->revision_count, 'a correction is not a revision');
        $this->assertTrue($document->date_submitted->isAfter($document->created_at), 'Date Submitted is the new submission');
        $this->assertTrue(Notification::where('receiver_id', $this->l1b->id)->where('document_id', $document->id)->exists());
    }

    public function test_changing_the_type_gets_a_new_reference_number_and_the_old_one_is_never_reused(): void
    {
        $first = $this->submit();          // MEMO-...-00001
        $document = $this->submit();       // MEMO-...-00002
        $old = $document->reference_number;
        $this->cancel($document);

        $this->correct($document, [
            'document_type' => 'Report',
            'source_type' => 'link',
            'links' => [$this->link()],
            'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();

        $document->refresh();
        $this->assertStringStartsWith('REPORT-', $document->reference_number);
        $changed = AuditLog::where('action', AuditLog::REFERENCE_NUMBER_CHANGED)->sole();
        $this->assertSame(['reference_number' => $old], $changed->old_values);
        $this->assertSame(['reference_number' => $document->reference_number], $changed->new_values);

        // The next Memo gets 00003, not the given-up 00002.
        $next = $this->submit();
        $this->assertSame(substr($old, 0, -5).'00003', $next->reference_number);
        $this->assertNotSame($first->reference_number, $next->reference_number);

        // Switching between "Other" kinds keeps the number (same type).
        $other = $this->submit(['document_type' => 'Other', 'document_type_other' => 'Inventory']);
        $this->cancel($other);
        $this->correct($other, [
            'document_type' => 'Other',
            'document_type_other' => 'Equipment List',
            'source_type' => 'link',
            'links' => [$this->link()],
            'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame($other->reference_number, $other->fresh()->reference_number);
        $this->assertSame('Equipment List', $other->fresh()->other_type_name);
    }

    public function test_once_the_reviewer_opens_it_it_can_no_longer_be_cancelled(): void
    {
        $document = $this->submit();
        $this->actingAs($this->l1)->get(route('documents.show', $document))->assertOk();

        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canCancel', false));
        $this->cancel($document)
            ->assertSessionHas('error', "{$document->reference_number} can no longer be cancelled: the reviewer has already opened it.");

        $this->assertSame(Document::STATUS_PENDING_L1, $document->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', AuditLog::SUBMISSION_CANCELLED)->count());
    }

    public function test_only_the_submitter_can_cancel_and_only_while_it_waits_for_its_first_reviewer(): void
    {
        $document = $this->submit();

        $this->actingAs($this->l1)->post(route('documents.cancel', $document), ['reason' => 'x'])
            ->assertSessionHas('error', "Only the submitter can cancel {$document->reference_number}.");
        $this->cancel($document, '')->assertSessionHasErrors(['reason' => 'Give a reason for cancelling.']);

        // Forwarded to Level 2: past the first reviewer.
        $this->actingAs($this->l1)->post(route('reviews.store', $document), [
            'action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id,
        ]);
        $this->cancel($document)
            ->assertSessionHas('error', "{$document->reference_number} can only be cancelled while it waits for its first reviewer.");
        $this->assertSame(Document::STATUS_PENDING_L2, $document->fresh()->status);
    }

    public function test_cancelling_a_resubmission_keeps_the_revision_count(): void
    {
        $document = $this->submit();
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'return', 'remarks' => 'Fix it.']);
        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link', 'links' => [$this->link()], 'change_note' => 'Fixed it.',
        ])->assertSessionHasNoErrors();
        $dateSubmitted = $document->fresh()->date_submitted;

        $this->cancel($document->fresh(), 'Forgot the annex')->assertRedirect(route('documents.cancelled.edit', $document));
        $this->assertSame(Document::CANCELLED_FROM_RESUBMISSION, $document->fresh()->cancelled_from);

        $this->actingAs($this->source)->get(route('documents.cancelled.edit', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Documents/Resubmit')
                ->where('correcting.change_note', 'Fixed it.')
                ->where('correcting.reason', 'Forgot the annex')
                ->where('resubmitTo.reviewer.id', $this->l1->id));

        $links = [$this->link(), $this->link()];
        $this->correct($document, ['source_type' => 'link', 'links' => $links, 'change_note' => 'Fixed it, with the annex.'])
            ->assertSessionHasNoErrors();

        $document->refresh();
        $this->assertSame(1, $document->revision_count, 'still one revision');
        $current = $document->currentVersion;
        $this->assertSame([2, 2], [$current->version_number, $current->attempt_number], 'version 2, attempt 2');
        $this->assertSame('Fixed it, with the annex.', $current->change_note);
        $this->assertSame($links, $current->attachments()->pluck('link_url')->all());
        $this->assertSame(Document::STATUS_PENDING_L1, $document->status);
        $this->assertSame($this->l1->id, $document->assigned_reviewer?->id);
        $this->assertTrue($dateSubmitted->equalTo($document->date_submitted), 'Date Submitted stays');
    }

    public function test_uploaded_files_can_be_kept_or_replaced(): void
    {
        $document = $this->submit([
            'source_type' => 'file',
            'links' => [],
            'files' => [UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 a')],
        ]);
        $kept = $document->currentVersion->attachments()->sole();
        $this->cancel($document, 'Wrong reviewer');

        // Only the reviewer was wrong: keep the file.
        $this->correct($document, [
            'document_type' => 'Memo',
            'source_type' => 'file',
            'keep_files' => 1,
            'first_reviewer_id' => $this->l1b->id,
        ])->assertSessionHasNoErrors();
        $copy = $document->fresh()->currentVersion->attachments()->sole();
        $this->assertSame($kept->file_path, $copy->file_path, 'the same stored file');
        $this->assertNotSame($kept->id, $copy->id, 'on the new attempt');
        Storage::assertExists($kept->file_path);

        // Cancelled again, and this time the file is replaced. Nothing is
        // deleted: the replaced attempts keep their files.
        $this->cancel($document->fresh(), 'Wrong file');
        $this->correct($document, [
            'document_type' => 'Memo',
            'source_type' => 'file',
            'files' => [UploadedFile::fake()->createWithContent('b.pdf', '%PDF-1.4 b')],
            'first_reviewer_id' => $this->l1b->id,
        ])->assertSessionHasNoErrors();
        $current = $document->fresh()->currentVersion;
        $this->assertSame([1, 3], [$current->version_number, $current->attempt_number]);
        $this->assertSame(['b.pdf'], $current->attachments()->pluck('file_name')->all());
        Storage::assertExists($kept->file_path);
    }

    public function test_a_reviewer_opening_a_cancelled_document_sees_that_it_was_cancelled(): void
    {
        $document = $this->submit();
        $this->cancel($document);

        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('cancelledBySubmitter', true)
                ->where('review', null)
                ->where('document.status', Document::STATUS_CANCELLED)
                ->where('document.tat_days', null));
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'forward', 'remarks' => 'x', 'l2_reviewer_id' => $this->l2->id])
            ->assertSessionHas('error');

        // Someone else still can't open it.
        $this->actingAs($this->l1b)->get(route('documents.show', $document))->assertSessionHas('error');
        // Only the submitter can correct it.
        $this->actingAs($this->l1)->get(route('documents.cancelled.edit', $document))->assertSessionHas('error');
    }

    public function test_a_cancelled_submissions_files_are_not_duplicates(): void
    {
        $file = fn () => UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 same');
        $document = $this->submit(['source_type' => 'file', 'links' => [], 'files' => [$file()]]);
        $this->cancel($document);

        // The same file in a new document is fine while the first is cancelled.
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo', 'source_type' => 'file', 'files' => [$file()], 'first_reviewer_id' => $this->l1->id,
        ])->assertSessionMissing('submissionWarning');
        $this->assertSame(2, Document::count());
    }

    public function test_cancelled_documents_show_in_the_list_with_their_status(): void
    {
        $document = $this->submit();
        $this->cancel($document);

        $this->actingAs($this->source)->get(route('documents.index', ['status' => Document::STATUS_CANCELLED]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('documents', 1)
                ->where('documents.0.status', Document::STATUS_CANCELLED)
                ->where('documents.0.review_level', null)
                ->where('documents.0.is_overdue', false));
    }
}
