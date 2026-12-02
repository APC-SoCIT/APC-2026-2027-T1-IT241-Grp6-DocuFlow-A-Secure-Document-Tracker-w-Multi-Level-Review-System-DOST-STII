<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Notification;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * A resubmission restarts at the document's first review level with its
 * first reviewer, whichever level returned it.
 */
class ResubmitTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    private User $l1b;

    private User $l2;

    private User $l2b;

    private User $l3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
        $this->l2b = User::where('email', 'l2b@docuflow.test')->firstOrFail();
        $this->l3 = User::where('email', 'l3@docuflow.test')->firstOrFail();
    }

    private function submitAs(User $submitter, ?User $reviewer): Document
    {
        $this->actingAs($submitter)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/v1/edit'],
            'first_reviewer_id' => $reviewer?->id,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    private function act(User $reviewer, Document $document, string $action, array $data = []): void
    {
        $this->actingAs($reviewer)->post(route('reviews.store', $document), [
            'action' => $action,
            'remarks' => 'Reviewed.',
            ...$data,
        ])->assertSessionHasNoErrors();
    }

    /** Return it at Level 3, after it went up through every level above its first. */
    private function returnedByTheDivisionChief(Document $document): Document
    {
        if ($document->current_review_level === 1) {
            $this->act($document->assignedReviewer, $document, 'forward', ['l2_reviewer_id' => $this->l2->id]);
            $document->refresh();
        }
        if ($document->current_review_level === 2) {
            $this->act($document->assignedReviewer, $document, 'endorse');
        }
        $this->act($this->l3, $document, 'return');

        return $document->fresh();
    }

    private function resubmit(User $submitter, Document $document, array $data = [])
    {
        return $this->actingAs($submitter)->post(route('documents.resubmit', $document), [
            'source_type' => 'link',
            // A new Google file each time, so nothing is "unchanged".
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'change_note' => 'Fixed.',
            ...$data,
        ]);
    }

    public function test_a_document_source_document_returned_by_the_l3_goes_back_to_the_same_l1(): void
    {
        $document = $this->returnedByTheDivisionChief($this->submitAs($this->source, $this->l1b));

        $this->actingAs($this->source)->get(route('documents.resubmit.edit', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('resubmitTo.level', 1)
                ->where('resubmitTo.reviewer', ['id' => $this->l1b->id, 'name' => $this->l1b->full_name, 'email' => $this->l1b->email])
                ->where('resubmitTo.reviewers', []));

        $this->resubmit($this->source, $document)->assertSessionHasNoErrors();

        $document->refresh();
        $this->assertSame(Document::STATUS_PENDING_L1, $document->status);
        $this->assertSame(1, $document->current_review_level);
        $this->assertSame($this->l1b->id, $document->assigned_reviewer?->id);
        $this->assertSame(ReviewAssignment::STATE_NEW, $document->review_state);
        $this->assertTrue(Notification::where('receiver_id', $this->l1b->id)->where('message', 'like', '%resubmitted%')->exists());
    }

    public function test_an_l1_document_returned_by_the_l3_goes_back_to_the_same_l2(): void
    {
        $document = $this->returnedByTheDivisionChief($this->submitAs($this->l1, $this->l2b));
        $this->assertSame(Document::STATUS_RETURNED, $document->status);

        $this->resubmit($this->l1, $document)->assertSessionHasNoErrors();

        $document->refresh();
        $this->assertSame(Document::STATUS_PENDING_L2, $document->status);
        $this->assertSame(2, $document->current_review_level);
        $this->assertSame($this->l2b->id, $document->assigned_reviewer?->id);
    }

    public function test_an_l2_document_goes_back_to_the_division_chief(): void
    {
        $document = $this->returnedByTheDivisionChief($this->submitAs($this->l2, null));

        $this->resubmit($this->l2, $document)->assertSessionHasNoErrors();

        $document->refresh();
        $this->assertSame(Document::STATUS_PENDING_L3, $document->status);
        $this->assertSame($this->l3->id, $document->assigned_reviewer?->id);
    }

    public function test_the_submitter_picks_another_reviewer_when_the_first_one_is_disabled(): void
    {
        $document = $this->submitAs($this->source, $this->l1);
        $this->act($this->l1, $document, 'return');
        $this->l1->update(['status' => User::STATUS_DISABLED]);

        $this->actingAs($this->source)->get(route('documents.resubmit.edit', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('resubmitTo.reviewer', null)
                ->where('resubmitTo.previousReviewer', $this->l1->full_name)
                ->where('resubmitTo.label', 'Immediate Supervisor (L1)')
                ->where('resubmitTo.reviewers', [
                    ['id' => $this->l1b->id, 'name' => $this->l1b->full_name, 'email' => $this->l1b->email],
                ]));

        $this->resubmit($this->source, $document)
            ->assertSessionHasErrors(['first_reviewer_id' => 'Select the Immediate Supervisor (L1).']);
        $this->resubmit($this->source, $document, ['first_reviewer_id' => $this->l1->id])
            ->assertSessionHasErrors(['first_reviewer_id' => 'Select a valid Immediate Supervisor (L1).']);
        $this->resubmit($this->source, $document, ['first_reviewer_id' => $this->l2->id])
            ->assertSessionHasErrors(['first_reviewer_id' => 'Select a valid Immediate Supervisor (L1).']);
        $this->assertSame(0, $document->revision_count, 'nothing is saved while the reviewer is missing');

        $this->resubmit($this->source, $document, ['first_reviewer_id' => $this->l1b->id])->assertSessionHasNoErrors();
        $document->refresh();
        $this->assertSame($this->l1b->id, $document->assigned_reviewer?->id);
        $this->assertSame($this->l1b->id, $document->first_reviewer_id, 'the new one is the first reviewer from now on');

        // Returned again: back to the new first reviewer, no picker.
        $this->act($this->l1b, $document, 'return');
        $this->resubmit($this->source, $document->fresh(), ['first_reviewer_id' => $this->l1->id])->assertSessionHasNoErrors();
        $this->assertSame($this->l1b->id, $document->fresh()->assigned_reviewer?->id);
    }

    public function test_a_first_reviewer_who_changed_role_is_replaced_too(): void
    {
        $document = $this->submitAs($this->l1, $this->l2);
        $this->act($this->l2, $document, 'return');
        $this->l2->update(['role_id' => Role::where('name', Role::DIVISION_CHIEF)->value('id')]);

        $this->resubmit($this->l1, $document)
            ->assertSessionHasErrors(['first_reviewer_id' => 'Select the Section Head (L2).']);
        $this->resubmit($this->l1, $document, ['first_reviewer_id' => $this->l2b->id])->assertSessionHasNoErrors();

        $document->refresh();
        $this->assertSame(Document::STATUS_PENDING_L2, $document->status);
        $this->assertSame($this->l2b->id, $document->assigned_reviewer?->id);
    }

    public function test_an_l2_document_goes_to_the_new_division_chief(): void
    {
        $document = $this->submitAs($this->l2, null);
        $this->act($this->l3, $document, 'return');
        $this->l3->update(['status' => User::STATUS_DISABLED]);
        $newChief = User::factory()->withRole(Role::DIVISION_CHIEF)->create();

        $this->actingAs($this->l2)->get(route('documents.resubmit.edit', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('resubmitTo.reviewer.id', $newChief->id));
        $this->resubmit($this->l2, $document)->assertSessionHasNoErrors();

        $document->refresh();
        $this->assertSame(Document::STATUS_PENDING_L3, $document->status);
        $this->assertSame($newChief->id, $document->assigned_reviewer?->id);
        $this->assertSame($newChief->id, $document->first_reviewer_id);
    }

    public function test_no_available_reviewer(): void
    {
        $document = $this->submitAs($this->source, $this->l1);
        $this->act($this->l1, $document, 'return');
        User::withRole(Role::IMMEDIATE_SUPERVISOR)->update(['status' => User::STATUS_DISABLED]);

        $this->actingAs($this->source)->get(route('documents.resubmit.edit', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('resubmitTo.reviewer', null)
                ->has('resubmitTo.reviewers', 0)
                ->where('resubmitTo.noneAvailable', 'No available reviewer'));
        $this->resubmit($this->source, $document)
            ->assertSessionHasErrors(['first_reviewer_id' => 'No available reviewer']);

        $this->assertSame(Document::STATUS_RETURNED, $document->fresh()->status);
        $this->assertSame(0, $document->revision_count);
    }
}
