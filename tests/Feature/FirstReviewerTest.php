<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Notification;
use App\Models\Role;
use App\Models\User;
use App\Services\WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Each submitter's document starts at the level above their own: a Document
 * Source's at Level 1, an Immediate Supervisor's (L1) at Level 2, a Section
 * Head's (L2) at Level 3.
 */
class FirstReviewerTest extends TestCase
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

    private function submitAs(User $submitter, ?User $reviewer)
    {
        return $this->actingAs($submitter)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/abc/edit'],
            'first_reviewer_id' => $reviewer?->id,
        ]);
    }

    private function act(User $reviewer, Document $document, array $data)
    {
        return $this->actingAs($reviewer)->post(route('reviews.store', $document), [
            'remarks' => 'Reviewed.',
            ...$data,
        ]);
    }

    public function test_the_form_asks_each_submitter_for_the_right_reviewer(): void
    {
        $this->actingAs($this->source)->get(route('documents.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('firstReview.level', 1)
                ->where('firstReview.label', 'Immediate Supervisor (L1)')
                ->where('firstReview.reviewers', [
                    ['id' => $this->l1b->id, 'name' => $this->l1b->full_name, 'email' => $this->l1b->email],
                    ['id' => $this->l1->id, 'name' => $this->l1->full_name, 'email' => $this->l1->email],
                ]));

        // An L1 picks a Section Head (L2).
        $this->actingAs($this->l1)->get(route('documents.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('firstReview.level', 2)
                ->where('firstReview.label', 'Section Head (L2)')
                ->where('firstReview.reviewers.0.id', $this->l2b->id)
                ->where('firstReview.reviewers.1.id', $this->l2->id)
                ->has('firstReview.reviewers', 2));

        // An L2 is shown the Division Chief (L3), not the other L2.
        $this->actingAs($this->l2)->get(route('documents.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('firstReview.level', 3)
                ->where('firstReview.label', 'Division Chief (L3)')
                ->where('firstReview.reviewers', [
                    ['id' => $this->l3->id, 'name' => $this->l3->full_name, 'email' => $this->l3->email],
                ]));
    }

    public function test_a_document_source_starts_at_level_1_with_the_chosen_l1(): void
    {
        $this->submitAs($this->source, $this->l1b)->assertSessionHasNoErrors();

        $document = Document::sole();
        $this->assertSame(Document::STATUS_PENDING_L1, $document->status);
        $this->assertSame(1, $document->current_review_level);
        $this->assertSame(1, $document->first_review_level);
        $this->assertSame($this->l1b->id, $document->first_reviewer_id);
        $this->assertSame($this->l1b->id, $document->assigned_reviewer?->id);
        $this->assertTrue(Notification::where('receiver_id', $this->l1b->id)->where('document_id', $document->id)->exists());

        // A Section Head can't be picked as the first reviewer.
        $this->submitAs($this->source, $this->l2)
            ->assertSessionHasErrors(['first_reviewer_id' => 'Select a valid Immediate Supervisor (L1).']);
    }

    public function test_an_l1_skips_level_1_and_starts_with_the_chosen_l2(): void
    {
        $this->submitAs($this->l1, $this->l1)
            ->assertSessionHasErrors(['first_reviewer_id' => 'Self-Review Restriction: you cannot select yourself as reviewer.']);
        $this->submitAs($this->l1, $this->l1b)
            ->assertSessionHasErrors(['first_reviewer_id' => 'Select a valid Section Head (L2).']);
        $this->submitAs($this->l1, null)
            ->assertSessionHasErrors(['first_reviewer_id' => 'Select the Section Head (L2).']);

        $this->submitAs($this->l1, $this->l2b)->assertSessionHasNoErrors();
        $document = Document::sole();
        $this->assertSame(Document::STATUS_PENDING_L2, $document->status);
        $this->assertSame(2, $document->current_review_level);
        $this->assertSame(2, $document->first_review_level);
        $this->assertSame($this->l2b->id, $document->assigned_reviewer?->id);

        // The L2 reviews it as usual: Endorse to the L3, who approves.
        $this->actingAs($this->l2b)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('review.level', 2)
                ->where('document.review_level', 2)
                ->where('review.l3Reviewer.name', $this->l3->full_name));
        $this->act($this->l2b, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id])
            ->assertSessionHasErrors('action');
        $this->act($this->l2b, $document, ['action' => 'endorse'])->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_PENDING_L3, $document->fresh()->status);
        $this->act($this->l3, $document, ['action' => 'approve'])->assertSessionHasNoErrors();

        // Level 1 never shows up.
        $this->assertSame(Document::STATUS_APPROVED, $document->fresh()->status);
        $this->assertSame([2, 3], $this->reviewsOf($document)->with('assignment')->get()->pluck('assignment.review_level')->all());
    }

    public function test_an_l2_goes_straight_to_the_division_chief(): void
    {
        // Any reviewer sent along is ignored: Level 3 has no choice.
        $this->submitAs($this->l2, $this->l2b)->assertSessionHasNoErrors();

        $document = Document::sole();
        $this->assertSame(Document::STATUS_PENDING_L3, $document->status);
        $this->assertSame(3, $document->current_review_level);
        $this->assertSame(3, $document->first_review_level);
        $this->assertSame($this->l3->id, $document->first_reviewer_id);
        $this->assertSame($this->l3->id, $document->assigned_reviewer?->id);
        $this->assertTrue(Notification::where('receiver_id', $this->l3->id)->where('document_id', $document->id)->exists());

        // The L3 can return it or approve it.
        $this->act($this->l3, $document, ['action' => 'return', 'remarks' => 'Add the annex.'])->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_RETURNED, $document->fresh()->status);
        $this->assertSame([3], $this->reviewsOf($document)->with('assignment')->get()->pluck('assignment.review_level')->all());
    }

    public function test_no_available_reviewer(): void
    {
        User::withRole(Role::IMMEDIATE_SUPERVISOR)->update(['status' => User::STATUS_DISABLED]);

        $this->actingAs($this->source)->get(route('documents.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('firstReview.reviewers', 0)
                ->where('firstReview.noneAvailable', 'No available reviewer'));
        $this->submitAs($this->source, $this->l1)
            ->assertSessionHasErrors(['first_reviewer_id' => 'No available reviewer']);

        // Same for a Section Head when the Division Chief is disabled.
        $this->l3->update(['status' => User::STATUS_DISABLED]);
        $this->submitAs($this->l2, null)
            ->assertSessionHasErrors(['first_reviewer_id' => 'No available reviewer']);

        $this->assertSame(0, Document::count());
    }

    public function test_the_service_rejects_a_reviewer_that_is_not_an_option(): void
    {
        $this->expectException(ValidationException::class);

        app(WorkflowService::class)->submit(
            $this->l1,
            DocumentType::where('name', 'Memo')->firstOrFail(),
            null,
            null,
            [['kind' => 'Link', 'link_url' => 'https://docs.google.com/document/d/abc/edit', 'check_result' => 'Checked']],
            $this->l1b->id, // an L1, but an L1's document goes to an L2
        );
    }
}
