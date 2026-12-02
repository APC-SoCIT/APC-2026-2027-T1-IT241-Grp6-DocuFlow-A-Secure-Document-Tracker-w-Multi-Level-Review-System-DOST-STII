<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Mark Changes Completed: the submitter of a Google Workspace link document
 * in review tells the current reviewer that the files were edited.
 */
class ChangesCompletedTest extends TestCase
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

    private function submit(array $data = []): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $this->l1->id,
            ...$data,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    private function mark(Document $document, ?string $note = null, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->source)
            ->post(route('documents.changes-completed', $document), array_filter(['note' => $note]));
    }

    public function test_the_current_reviewer_is_notified_and_sees_it_in_the_history(): void
    {
        $document = $this->submit();
        $this->actingAs($this->l1)->post(route('reviews.store', $document), [
            'action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id,
        ])->assertSessionHasNoErrors();
        $before = $document->fresh();

        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canMarkChangesCompleted', true));

        $this->mark($document, 'Fixed the table on page 3')
            ->assertRedirect(route('documents.show', $document))
            ->assertSessionHas('success', 'The current reviewer was notified.');

        // The reviewer holding it now (the L2) is told.
        $this->assertTrue(Notification::where('receiver_id', $this->l2->id)
            ->where('document_id', $document->id)
            ->where('message', "{$this->source->full_name} marked the changes on {$document->reference_number} as completed.")
            ->exists());
        $row = AuditLog::where('action', AuditLog::CHANGES_MARKED_COMPLETED)->sole();
        $this->assertSame('Fixed the table on page 3', $row->details);
        $this->assertSame($this->source->id, $row->actor_id);

        // Nothing else changes.
        $after = $document->fresh();
        foreach (['status', 'current_review_level', 'review_state', 'revision_count'] as $field) {
            $this->assertSame($before->{$field}, $after->{$field}, "{$field} stays the same");
        }
        $this->assertTrue($before->openAssignment->is($after->openAssignment), 'the same assignment: the TAT keeps running from the same start');
        $this->assertSame(1, $after->versions()->count(), 'no new version');
        $this->assertTrue(Notification::where('type', Notification::TYPE_CHANGES_COMPLETED)->where('channel', Notification::CHANNEL_IN_SYSTEM_ONLY)->exists());

        // The L2 sees it in the history as a system record.
        $this->actingAs($this->l2)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('systemRecords', 1)
                ->where('systemRecords.0.title', 'Changes marked completed by the submitter')
                ->where('systemRecords.0.note', 'Fixed the table on page 3')
                ->where('systemRecords.0.by', $this->source->full_name)
                ->where('canMarkChangesCompleted', false));
    }

    public function test_the_note_is_optional(): void
    {
        $document = $this->submit();

        $this->mark($document)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertNull(AuditLog::where('action', AuditLog::CHANGES_MARKED_COMPLETED)->sole()->details);
        $this->mark($document, str_repeat('x', 501))->assertSessionHasErrors('note');
    }

    public function test_only_for_link_documents(): void
    {
        $document = $this->submit([
            'source_type' => 'file',
            'links' => [],
            'files' => [UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 a')],
        ]);

        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canMarkChangesCompleted', false));
        $this->mark($document)
            ->assertSessionHas('error', 'Mark Changes Completed is only for documents with Google Workspace links.');
        $this->assertSame(0, AuditLog::where('action', AuditLog::CHANGES_MARKED_COMPLETED)->count());
    }

    public function test_only_the_submitter_and_only_while_in_review(): void
    {
        $document = $this->submit();

        $this->mark($document, null, $this->l1)
            ->assertSessionHas('error', "Only the submitter can mark the changes on {$document->reference_number} as completed.");

        // Returned in the meantime: rejected, with the current status.
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'return', 'remarks' => 'Fix it.']);
        $notifications = Notification::count();
        $this->mark($document)
            ->assertSessionHas('error', "{$document->reference_number} is no longer in review. Its status is Returned to Source.");

        $this->assertSame($notifications, Notification::count());
        $this->assertSame(0, AuditLog::where('action', AuditLog::CHANGES_MARKED_COMPLETED)->count());
    }
}
