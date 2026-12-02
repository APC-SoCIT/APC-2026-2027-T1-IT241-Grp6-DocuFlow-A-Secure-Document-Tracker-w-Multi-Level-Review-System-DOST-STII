<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\OicPeriod;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use App\Services\AssignmentService;
use App\Services\ReviewerTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * UC-03.3: Assign User Role.
 */
class RoleChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $source;

    private User $l1;

    private User $l1b;

    private User $l2;

    private User $l3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->admin = User::where('email', 'superadmin@docuflow.test')->firstOrFail();
        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
        $this->l3 = User::where('email', 'l3@docuflow.test')->firstOrFail();
    }

    private function submitTo(User $l1): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $l1->id,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    private function change(User $user, string $role, array $data = [])
    {
        return $this->actingAs($this->admin)->post(route('users.role', $user), ['role' => $role, ...$data]);
    }

    public function test_an_l1_made_l2_hands_three_waiting_documents_to_the_chosen_l1(): void
    {
        $documents = collect([$this->submitTo($this->l1), $this->submitTo($this->l1), $this->submitTo($this->l1)]);

        $this->change($this->l1, Role::SECTION_HEAD)->assertSessionHasErrors(['replacement_id' => 'Choose who takes the waiting documents.']);
        $this->change($this->l1, Role::SECTION_HEAD, ['replacement_id' => $this->l1b->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "{$this->l1->full_name} is now Section Head (L2). 3 documents moved.");

        $this->assertTrue($this->l1->fresh()->hasRole(Role::SECTION_HEAD));
        foreach ($documents as $document) {
            $this->assertSame($this->l1b->id, $document->fresh()->assigned_reviewer->id);
            $this->assertSame($this->l1b->id, $document->fresh()->first_reviewer_id);
        }
        $this->assertSame(3, ReviewAssignment::where('end_reason', ReviewAssignment::END_ROLE_CHANGED)->count());
        $this->assertSame("Moved to {$this->l1b->full_name} because the assigned reviewer's role changed.", AuditLog::where('action', AuditLog::DOCUMENT_MOVED)->first()->details);

        $row = AuditLog::where('action', AuditLog::ROLE_CHANGED)->sole();
        $this->assertSame([['role' => Role::IMMEDIATE_SUPERVISOR], ['role' => Role::SECTION_HEAD]], [$row->old_values, $row->new_values]);
        $note = Notification::where('receiver_id', $this->l1->id)->where('type', Notification::TYPE_ROLE_CHANGED)->sole();
        $this->assertSame([Notification::CHANNEL_IN_SYSTEM_ONLY, 'Your role was changed from Immediate Supervisor (L1) to Section Head (L2).'], [$note->channel, $note->message]);
    }

    public function test_with_no_other_active_l1_the_documents_are_returned(): void
    {
        $document = $this->submitTo($this->l1);
        $this->l1b->update(['status' => User::STATUS_DISABLED]);

        $this->change($this->l1, Role::SECTION_HEAD)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "{$this->l1->full_name} is now Section Head (L2). 1 returned to its submitter.");

        $this->assertSame(Document::STATUS_RETURNED, $document->fresh()->status);
        $this->assertSame(ReviewerTransferService::NO_LONGER_AVAILABLE, $document->fresh()->latestReturnSummary()['remarks']);
    }

    public function test_promoting_a_section_head_who_reviewed_a_level_3_document_returns_it(): void
    {
        $reviewedByNairb = $this->submitTo($this->l1);
        $this->actingAs($this->l1)->post(route('reviews.store', $reviewedByNairb), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id]);
        $this->actingAs($this->l2)->post(route('reviews.store', $reviewedByNairb), ['action' => 'endorse', 'remarks' => 'OK']);
        $l2b = User::where('email', 'l2b@docuflow.test')->firstOrFail();
        $other = $this->submitTo($this->l1);
        $this->actingAs($this->l1)->post(route('reviews.store', $other), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $l2b->id]);
        $this->actingAs($l2b)->post(route('reviews.store', $other), ['action' => 'endorse', 'remarks' => 'OK']);

        $this->change($this->l2, Role::DIVISION_CHIEF)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "{$this->l2->full_name} is now Division Chief (L3). 1 document waiting for Level 3 review moved to them, and 1 returned to their submitters.");

        $this->assertSame($this->l2->id, User::activeDivisionChief()->id);
        $this->assertSame(User::STATUS_DISABLED, $this->l3->fresh()->status);
        $this->assertSame(Document::STATUS_RETURNED, $reviewedByNairb->fresh()->status);
        $this->assertSame(AssignmentService::alreadyReviewedRemark($this->l2), $reviewedByNairb->fresh()->latestReturnSummary()['remarks']);
        $this->assertSame($this->l2->id, $other->fresh()->assigned_reviewer->id);
    }

    public function test_blocked_role_changes(): void
    {
        $this->change($this->admin, Role::DOCUMENT_SOURCE)->assertSessionHasErrors(['role' => 'Super Admin roles cannot be changed here.']);
        $this->change($this->l3, Role::SECTION_HEAD)->assertSessionHasErrors(['role' => 'The Division Chief (L3) changes only when another account is made the Division Chief (L3) or a previous one is reactivated.']);
        $this->change($this->l1, Role::IMMEDIATE_SUPERVISOR)->assertSessionHasErrors(['role' => 'Choose a different role.']);
        $this->change($this->l1, Role::SUPER_ADMIN)->assertSessionHasErrors('role');

        $this->l1b->update(['status' => User::STATUS_DISABLED]);
        $this->change($this->l1b, Role::SECTION_HEAD)->assertSessionHasErrors(['role' => "{$this->l1b->full_name}'s account is disabled. Reactivate it first."]);

        OicPeriod::create(['absent_reviewer_id' => $this->l1->id, 'oic_id' => $this->l2->id, 'reason' => 'Leave', 'start_date' => today()->toDateString()]);
        $this->change($this->l1, Role::SECTION_HEAD)->assertSessionHasErrors(['role' => "{$this->l1->full_name} has an OIC. End the OIC period first."]);
        $this->change($this->l2, Role::IMMEDIATE_SUPERVISOR)->assertSessionHasErrors(['role' => "{$this->l2->full_name} is an OIC. End the OIC period first."]);

        $this->assertSame(0, AuditLog::where('action', AuditLog::ROLE_CHANGED)->count());
    }

    public function test_someone_with_own_documents_in_review_cannot_become_the_division_chief(): void
    {
        $this->actingAs($this->l1)->post(route('documents.store'), [
            'document_type' => 'Memo', 'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $this->l2->id,
        ])->assertSessionHasNoErrors();

        $this->change($this->l1, Role::DIVISION_CHIEF)
            ->assertSessionHasErrors(['role' => "{$this->l1->full_name} has documents in review or returned to them. They can be made the Division Chief (L3) once those are finished."]);
        $this->assertTrue($this->l3->fresh()->isActive());
    }
}
