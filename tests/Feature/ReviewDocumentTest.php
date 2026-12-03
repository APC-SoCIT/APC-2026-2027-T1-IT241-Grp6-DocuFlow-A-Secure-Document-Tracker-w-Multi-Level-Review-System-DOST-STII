<?php

namespace Tests\Feature;

use App\Exceptions\ActionBlocked;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use App\Services\AssignmentService;
use App\Services\WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Review Document: who is told what, what the reviewer can pick, and a
 * decision made twice (e.g. in two tabs).
 */
class ReviewDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    private User $l2;

    private User $l2b;

    private User $l3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Storage::fake();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
        $this->l2b = User::where('email', 'l2b@docuflow.test')->firstOrFail();
        $this->l3 = User::where('email', 'l3@docuflow.test')->firstOrFail();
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

    private function act(User $reviewer, Document $document, array $data)
    {
        return $this->actingAs($reviewer)->post(route('reviews.store', $document), [
            'remarks' => 'Reviewed.',
            ...$data,
        ]);
    }

    /** Messages the user got about this document, oldest first. */
    private function messagesFor(User $user, Document $document): array
    {
        return Notification::where('receiver_id', $user->id)->where('document_id', $document->id)->orderBy('id')->pluck('message')->all();
    }

    public function test_an_l2_return_tells_the_submitter_and_the_l1_and_resubmission_goes_to_level_1(): void
    {
        $document = $this->submit();
        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id])->assertSessionHasNoErrors();
        $this->act($this->l2, $document, ['action' => 'return', 'remarks' => 'Add the annex.'])->assertSessionHasNoErrors();

        $ref = $document->reference_number;
        $this->assertContains("{$this->l2->full_name} returned {$ref} at Level 2: Add the annex.", $this->messagesFor($this->source, $document));
        $this->assertContains("{$ref} was returned by {$this->l2->full_name}: Add the annex.", $this->messagesFor($this->l1, $document));
        $this->assertSame(1, AuditLog::where('action', AuditLog::REVIEW_RETURN)->count());

        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'change_note' => 'Added the annex.',
        ])->assertSessionHasNoErrors();
        $document->refresh();
        $this->assertSame(Document::STATUS_PENDING_L1, $document->status);
        $this->assertSame($this->l1->id, $document->assigned_reviewer?->id);

        // A return at Level 1 of the new revision tells nobody else: only the L1 handled it.
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Still missing page 2.']);
        $this->assertCount(0, Notification::where('receiver_id', $this->l2->id)->where('message', 'like', '%was returned by%')->get(),
            'the L2 is not told about the return of a revision they never saw');
    }

    public function test_an_l3_return_tells_both_reviewers_who_passed_it_on(): void
    {
        $document = $this->submit();
        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2b->id]);
        $this->act($this->l2b, $document, ['action' => 'endorse']);
        $this->act($this->l3, $document, ['action' => 'return', 'remarks' => 'Wrong year.']);

        $note = "{$document->reference_number} was returned by {$this->l3->full_name}: Wrong year.";
        $this->assertContains($note, $this->messagesFor($this->l1, $document));
        $this->assertContains($note, $this->messagesFor($this->l2b, $document));
        $this->assertNotContains($note, $this->messagesFor($this->l3, $document));
    }

    public function test_a_second_decision_is_refused(): void
    {
        $document = $this->submit();
        $stale = Document::findOrFail($document->id); // the page open in a second tab

        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id])->assertSessionHasNoErrors();
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Wait.'])
            ->assertSessionHas('error', 'This document is no longer waiting for your review.');

        // The service checks the locked row too, not just the copy it was given.
        try {
            app(WorkflowService::class)->review($stale, $this->l1, 'return', 'Wait.');
            $this->fail('A second decision should be refused.');
        } catch (ActionBlocked $blocked) {
            $this->assertSame('This document is no longer waiting for your review.', $blocked->getMessage());
        }

        $this->assertSame(1, $this->reviewsOf($document)->count());
        $this->assertSame(Document::STATUS_PENDING_L2, $document->fresh()->status);
    }

    public function test_with_no_active_l2_forward_is_disabled_and_return_still_works(): void
    {
        $document = $this->submit();
        User::withRole(Role::SECTION_HEAD)->update(['status' => User::STATUS_DISABLED]);

        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('review.unavailable', 'No available Section Head (L2)')
                ->has('review.l2Reviewers', 0));
        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id])
            ->assertSessionHasErrors(['l2_reviewer_id' => 'No available Section Head (L2)']);

        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Fix it.'])->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_RETURNED, $document->fresh()->status);
    }

    public function test_with_no_active_l3_endorse_is_disabled_and_return_still_works(): void
    {
        $document = $this->submit();
        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id]);
        $this->l3->update(['status' => User::STATUS_DISABLED]);

        $this->actingAs($this->l2)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('review.unavailable', 'No available Division Chief (L3)')
                ->where('review.l3Reviewer', null));
        $this->act($this->l2, $document, ['action' => 'endorse'])
            ->assertSessionHasErrors(['action' => 'No available Division Chief (L3)']);
        $this->assertSame(Document::STATUS_PENDING_L2, $document->fresh()->status);

        $this->act($this->l2, $document, ['action' => 'return', 'remarks' => 'Fix it.'])->assertSessionHasNoErrors();
    }

    public function test_the_review_card_offers_names_emails_and_the_submitter(): void
    {
        $document = $this->submit();

        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('review.submitterName', $this->source->full_name)
                ->where('review.unavailable', null)
                ->where('review.l2Reviewers', [
                    ['id' => $this->l2b->id, 'name' => $this->l2b->full_name, 'email' => $this->l2b->email],
                    ['id' => $this->l2->id, 'name' => $this->l2->full_name, 'email' => $this->l2->email],
                ]));

        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id]);
        $this->actingAs($this->l2)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('review.l3Reviewer', ['id' => $this->l3->id, 'name' => $this->l3->full_name, 'email' => $this->l3->email]));
    }

    public function test_forward_and_endorse_notify_the_next_reviewer_and_the_submitter(): void
    {
        $document = $this->submit();
        $ref = $document->reference_number;

        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id]);
        $this->assertContains("{$this->l1->full_name} forwarded {$ref} to you for Level 2 review.", $this->messagesFor($this->l2, $document));
        // A link document: remind the submitter to share it with the new reviewer.
        $this->assertContains(
            "{$this->l1->full_name} forwarded {$ref} to {$this->l2->full_name} for Level 2 review. Please give {$this->l2->full_name} Commenter access to the Google Workspace file.",
            $this->messagesFor($this->source, $document),
        );

        $this->act($this->l2, $document, ['action' => 'endorse']);
        $this->assertContains("{$this->l2->full_name} endorsed {$ref} to you for Level 3 review.", $this->messagesFor($this->l3, $document));

        $this->act($this->l3, $document, ['action' => 'approve']);
        $this->assertContains("{$this->l3->full_name} approved {$ref}. Review is complete.", $this->messagesFor($this->source, $document));

        // Each action is in the audit log.
        $this->assertSame(
            [AuditLog::REVIEW_FORWARD, AuditLog::REVIEW_ENDORSE, AuditLog::REVIEW_APPROVE],
            AuditLog::where('document_id', $document->id)->where('action', 'like', 'review_%')->orderBy('id')->pluck('action')->all(),
        );
        $this->assertEquals(
            ['review_level' => 1, 'version' => 1, 'next_reviewer_id' => $this->l2->id],
            AuditLog::where('action', AuditLog::REVIEW_FORWARD)->sole()->new_values,
        );
        $this->assertSame($this->l1->role_id, AuditLog::where('action', AuditLog::REVIEW_FORWARD)->sole()->actor_role_id);
    }

    public function test_a_file_document_gets_no_sharing_reminder(): void
    {
        $document = $this->submit([
            'source_type' => 'file',
            'links' => [],
            'files' => [UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 a')],
        ]);

        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id]);

        $this->assertContains(
            "{$this->l1->full_name} forwarded {$document->reference_number} to {$this->l2->full_name} for Level 2 review.",
            $this->messagesFor($this->source, $document),
        );
    }

    public function test_the_return_notification_carries_the_full_remarks(): void
    {
        $document = $this->submit();
        $remarks = trim(str_repeat('Please fix this. ', 200));

        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => $remarks])->assertSessionHasNoErrors();

        $message = Notification::where('receiver_id', $this->source->id)->where('type', Notification::TYPE_RETURNED)->sole()->message;
        $this->assertStringEndsWith($remarks, $message);
        $this->assertSame($remarks, $this->reviewsOf($document)->sole()->official_remarks);
    }

    /**
     * Put a decision by $reviewer at $level on the document's current
     * version, as if they had reviewed it there (e.g. as an OIC).
     */
    private function reviewedAt(Document $document, User $reviewer, int $level): void
    {
        $version = $document->fresh()->currentVersion;
        $assignment = $version->reviewAssignments()->create([
            'reviewer_id' => $reviewer->id,
            'review_level' => $level,
            'assigned_at' => now(),
            'ended_at' => now(),
            'end_reason' => ReviewAssignment::END_DECIDED,
            'tat_working_days' => 0,
        ]);
        $assignment->review()->create([
            'decision' => Review::DECISION_FORWARDED,
            'official_remarks' => 'Looked at it earlier.',
            'decided_at' => now(),
        ]);
    }

    public function test_someone_who_already_reviewed_the_current_version_at_another_level_is_not_in_the_forward_list(): void
    {
        $document = $this->submit();
        $this->reviewedAt($document, $this->l2b, 2);

        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('review.l2Reviewers', [['id' => $this->l2->id, 'name' => $this->l2->full_name, 'email' => $this->l2->email]]));

        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2b->id])
            ->assertSessionHasErrors('l2_reviewer_id');
        $this->assertSame(Document::STATUS_PENDING_L1, $document->fresh()->status);
    }

    public function test_with_nobody_allowed_to_take_it_forward_says_no_available_section_head(): void
    {
        $document = $this->submit();
        $this->reviewedAt($document, $this->l2, 2);
        $this->reviewedAt($document, $this->l2b, 3);

        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('review.unavailable', 'No available Section Head (L2)'));
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Fix it.'])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(Document::STATUS_RETURNED, $document->fresh()->status);
    }

    public function test_endorse_to_a_division_chief_who_already_reviewed_it_returns_it_by_the_system(): void
    {
        $document = $this->submit();
        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id])->assertSessionHasNoErrors();
        $this->reviewedAt($document, $this->l3, 1);

        $this->act($this->l2, $document, ['action' => 'endorse'])->assertSessionHasNoErrors()->assertSessionMissing('success')
            ->assertSessionHas('info', "{$document->reference_number} was returned to the submitter by the system\n{$this->l3->full_name} already reviewed it at another level. Now Returned to Source");

        $document->refresh();
        $remark = AssignmentService::alreadyReviewedRemark($this->l3);
        $this->assertSame("Returned by the system because {$this->l3->full_name} already reviewed this document at another level.", $remark);
        $this->assertSame(Document::STATUS_RETURNED, $document->status);
        $this->assertNull($document->assigned_reviewer, 'nobody holds it');
        $this->assertSame($remark, AuditLog::where('action', AuditLog::DOCUMENT_RETURNED_BY_SYSTEM)->sole()->details);
        $this->assertTrue(Notification::where('receiver_id', $this->source->id)
            ->where('type', Notification::TYPE_RETURNED_BY_SYSTEM)
            ->where('channel', Notification::CHANNEL_BOTH)
            ->exists());
        $this->assertSame('System', $document->latestReturnSummary()['reviewer']);
        $this->assertSame($remark, $document->latestReturnSummary()['remarks']);

        // The L2's Endorse is kept, and after a resubmission everyone may review again.
        $this->assertSame(Review::DECISION_ENDORSED, $this->reviewsOf($document)->get()->last()->decision);
        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'change_note' => 'Updated.',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(app(AssignmentService::class)->canReview($this->l3, $document->fresh()));
    }
}
