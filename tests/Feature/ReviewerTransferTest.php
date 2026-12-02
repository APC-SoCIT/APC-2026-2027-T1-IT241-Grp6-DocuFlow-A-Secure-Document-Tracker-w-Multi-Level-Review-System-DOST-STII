<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Models\User;
use App\Services\AssignmentService;
use App\Services\ReviewerTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Moving waiting documents to another reviewer, or returning them.
 */
class ReviewerTransferTest extends TestCase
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

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
    }

    private function submitToL1(): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    private function transfer(): ReviewerTransferService
    {
        return app(ReviewerTransferService::class);
    }

    public function test_waiting_documents_and_replacement_options(): void
    {
        $a = $this->submitToL1();
        $b = $this->submitToL1();

        $this->assertSame([$a->id, $b->id], $this->transfer()->waitingFor($this->l1, [1, 2])->modelKeys());
        $this->assertSame([], $this->transfer()->waitingFor($this->l1b)->modelKeys());

        // Same role, active, not the holder, not a submitter of the documents.
        $this->assertSame([$this->l1b->id], $this->transfer()->replacementOptions($this->l1, collect([$a]))->modelKeys());
        $this->l1b->update(['status' => User::STATUS_DISABLED]);
        $this->assertSame([], $this->transfer()->replacementOptions($this->l1, collect([$a]))->modelKeys());
    }

    public function test_move_ends_the_assignment_and_starts_a_new_one(): void
    {
        $document = $this->submitToL1();
        $old = $document->openAssignment;

        $text = ReviewerTransferService::disabledText($this->l1b);
        $result = $this->transfer()->move(collect([$document]), $this->l1b, ReviewAssignment::END_ACCOUNT_DISABLED, $text, permanent: true);

        $this->assertSame(['moved' => 1, 'returned' => 0], $result);
        $old->refresh();
        $this->assertSame(ReviewAssignment::END_ACCOUNT_DISABLED, $old->end_reason);
        $this->assertNotNull($old->tat_working_days);

        $document->refresh();
        $this->assertSame($this->l1b->id, $document->assigned_reviewer->id);
        $this->assertSame(ReviewAssignment::STATE_NEW, $document->review_state);
        $this->assertSame(1, $document->current_review_level);
        $this->assertSame($this->l1b->id, $document->first_reviewer_id, 'a permanent move changes the first reviewer');

        $moved = AuditLog::where('action', AuditLog::DOCUMENT_MOVED)->sole();
        $this->assertSame("Moved to {$this->l1b->full_name} because the assigned reviewer's account was disabled.", $moved->details);
        $this->assertSame($this->l1->id, $moved->target_user_id);
        $this->assertTrue(Notification::where('receiver_id', $this->l1b->id)->where('type', Notification::TYPE_NEW_ASSIGNMENT)->where('channel', Notification::CHANNEL_BOTH)->exists());
        $submitterNote = Notification::where('receiver_id', $this->source->id)->where('type', Notification::TYPE_MOVED)->sole();
        $this->assertSame(Notification::CHANNEL_IN_SYSTEM_ONLY, $submitterNote->channel);
        $this->assertStringContainsString("Please give {$this->l1b->full_name} Commenter access", $submitterNote->message);

        // The history shows the move.
        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn ($page) => $page->where('systemRecords.0.title', 'Moved to another reviewer')->where('systemRecords.0.note', $moved->details));
    }

    public function test_an_oic_move_does_not_change_the_first_reviewer(): void
    {
        $document = $this->submitToL1();

        $this->transfer()->move(collect([$document]), $this->l2, ReviewAssignment::END_OIC_STARTED,
            ReviewerTransferService::oicStartedText($this->l2, $this->l1), covered: $this->l1);

        $document->refresh();
        $this->assertSame($this->l1->id, $document->first_reviewer_id);
        $this->assertSame($this->l1->id, $document->openAssignment->covered_reviewer_id);
    }

    public function test_return_all_sends_them_back_with_the_remark(): void
    {
        $documents = collect([$this->submitToL1(), $this->submitToL1()]);

        $this->assertSame(2, $this->transfer()->returnAll($documents));

        foreach ($documents as $document) {
            $this->assertSame(Document::STATUS_RETURNED, $document->fresh()->status);
            $this->assertSame('The assigned reviewer is no longer available.', $document->fresh()->latestReturnSummary()['remarks']);
        }
        $this->assertSame(2, ReviewAssignment::where('end_reason', ReviewAssignment::END_RETURNED_BY_SYSTEM)->count());
    }

    public function test_a_move_to_someone_who_already_reviewed_it_returns_it_instead(): void
    {
        $document = $this->submitToL1();
        // l1b already decided on this version at another level.
        $earlier = $document->currentVersion->reviewAssignments()->create([
            'reviewer_id' => $this->l1b->id, 'review_level' => 2, 'assigned_at' => now(),
            'ended_at' => now(), 'end_reason' => ReviewAssignment::END_DECIDED, 'tat_working_days' => 0,
        ]);
        $earlier->review()->create(['decision' => Review::DECISION_FORWARDED, 'official_remarks' => 'Seen.', 'decided_at' => now()]);

        $result = $this->transfer()->move(collect([$document]), $this->l1b, ReviewAssignment::END_ROLE_CHANGED,
            ReviewerTransferService::roleChangedText($this->l1b), permanent: true);

        $this->assertSame(['moved' => 0, 'returned' => 1], $result);
        $this->assertSame(Document::STATUS_RETURNED, $document->fresh()->status);
        $this->assertSame(AssignmentService::alreadyReviewedRemark($this->l1b), AuditLog::where('action', AuditLog::DOCUMENT_RETURNED_BY_SYSTEM)->sole()->details);
        $this->assertSame($this->l1->id, $document->fresh()->first_reviewer_id, 'unchanged when nothing moved');
    }

    public function test_a_failure_part_way_changes_nothing(): void
    {
        $first = $this->submitToL1();
        $second = $this->submitToL1();
        $assignmentsBefore = ReviewAssignment::count();

        // The second document's move fails (e.g. the database went away).
        Document::updating(function (Document $d) use ($second) {
            if ($d->id === $second->id) {
                throw new RuntimeException('Simulated failure.');
            }
        });

        try {
            $this->transfer()->move(collect([$first, $second]), $this->l1b, ReviewAssignment::END_ACCOUNT_DISABLED,
                ReviewerTransferService::disabledText($this->l1b), permanent: true);
            $this->fail('The move should have failed.');
        } catch (RuntimeException) {
        }

        $this->assertSame($assignmentsBefore, ReviewAssignment::count());
        $this->assertSame($this->l1->id, $first->fresh()->assigned_reviewer->id);
        $this->assertSame($this->l1->id, $first->fresh()->first_reviewer_id);
        $this->assertSame(0, AuditLog::where('action', AuditLog::DOCUMENT_MOVED)->count());
    }
}
