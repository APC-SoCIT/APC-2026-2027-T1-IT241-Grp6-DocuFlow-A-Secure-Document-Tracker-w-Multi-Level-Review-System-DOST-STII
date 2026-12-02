<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\OicPeriod;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use App\Services\AssignmentService;
use App\Services\ReviewerTransferService;
use App\Services\WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * UC-03.4: Disable / Reactivate User Account.
 */
class AccountStatusChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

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

        $this->admin = User::where('email', 'superadmin@docuflow.test')->firstOrFail();
        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
        $this->l2b = User::where('email', 'l2b@docuflow.test')->firstOrFail();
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

    private function disable(User $user, array $data = [])
    {
        return $this->actingAs($this->admin)->post(route('users.disable', $user), ['reason' => 'Resigned', ...$data]);
    }

    public function test_a_reason_is_required(): void
    {
        $this->disable($this->l1, ['reason' => ''])->assertSessionHasErrors(['reason' => 'Give a reason for disabling the account.']);
        $this->assertTrue($this->l1->fresh()->isActive());
    }

    public function test_waiting_documents_move_to_the_chosen_replacement(): void
    {
        $a = $this->submitTo($this->l1);
        $b = $this->submitTo($this->l1);

        $this->actingAs($this->admin)->get(route('users.index'))
            ->assertInertia(fn ($page) => $page->where('users', fn ($users) => collect($users)->firstWhere('id', $this->l1->id)['waiting'] === 2
                && collect($users)->firstWhere('id', $this->l1->id)['replacements'] === [['id' => $this->l1b->id, 'name' => $this->l1b->full_name]]));

        $this->disable($this->l1)->assertSessionHasErrors(['replacement_id' => 'Choose who takes the waiting documents.']);
        $this->disable($this->l1, ['replacement_id' => $this->l1b->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "{$this->l1->full_name}'s account was disabled. 2 documents moved.");

        $this->assertSame(User::STATUS_DISABLED, $this->l1->fresh()->status);
        foreach ([$a, $b] as $document) {
            $this->assertSame($this->l1b->id, $document->fresh()->assigned_reviewer->id);
            $this->assertSame($this->l1b->id, $document->fresh()->first_reviewer_id);
        }
        $this->assertSame(2, ReviewAssignment::where('end_reason', ReviewAssignment::END_ACCOUNT_DISABLED)->count());
        $row = AuditLog::where('action', AuditLog::ACCOUNT_DISABLED)->sole();
        $this->assertSame(['Resigned', $this->l1->id], [$row->details, $row->target_user_id]);
        $this->assertTrue(Notification::where('receiver_id', $this->l1->id)->where('type', Notification::TYPE_ACCOUNT_DISABLED)->where('channel', Notification::CHANNEL_EMAIL_ONLY)->exists());
    }

    public function test_with_nobody_to_take_them_the_documents_are_returned(): void
    {
        $document = $this->submitTo($this->l1);
        $this->l1b->update(['status' => User::STATUS_DISABLED]);

        $this->disable($this->l1)->assertSessionHasNoErrors()
            ->assertSessionHas('success', "{$this->l1->full_name}'s account was disabled. 1 returned to its submitter.");

        $this->assertSame(Document::STATUS_RETURNED, $document->fresh()->status);
        $this->assertSame(ReviewerTransferService::NO_LONGER_AVAILABLE, $document->fresh()->latestReturnSummary()['remarks']);
    }

    public function test_a_replacement_disabled_meanwhile_is_refused(): void
    {
        $this->submitTo($this->l1);
        $this->actingAs($this->admin)->get(route('users.index')); // the form was opened
        $this->l1b->update(['status' => User::STATUS_DISABLED]);
        $l1c = User::factory()->withRole(Role::IMMEDIATE_SUPERVISOR)->create();

        $this->disable($this->l1, ['replacement_id' => $this->l1b->id])
            ->assertSessionHasErrors(['replacement_id' => 'The selected replacement is no longer active. Please select another.']);
        $this->assertTrue($this->l1->fresh()->isActive(), 'nothing changed');
        $this->disable($this->l1, ['replacement_id' => $l1c->id])->assertSessionHasNoErrors();
    }

    public function test_a_disabled_user_cannot_log_in_and_is_in_no_list(): void
    {
        $this->disable($this->l1)->assertSessionHasNoErrors();

        auth()->logout();
        $this->post(route('login'), ['email' => 'l1@docuflow.test', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'Your account is disabled. Please contact the Super Admin.']);
        $this->assertGuest();

        $workflow = app(WorkflowService::class);
        $this->assertNotContains($this->l1->id, $workflow->firstReviewerOptionsFor($this->source)->modelKeys());
        $this->assertNotContains($this->l1->id, app(ReviewerTransferService::class)->replacementOptions($this->l1b, collect())->modelKeys());
        $this->assertNotContains($this->l1->id, User::active()->pluck('id')->all());
    }

    public function test_blocked_accounts(): void
    {
        $this->disable($this->admin)->assertSessionHasErrors(['reason' => 'Super Admin accounts cannot be disabled.']);
        $this->disable($this->l3)->assertSessionHasErrors(['reason' => 'The Division Chief (L3) changes only when another account is made the Division Chief (L3) or a previous one is reactivated.']);

        OicPeriod::create(['absent_reviewer_id' => $this->l1->id, 'oic_id' => $this->l2->id, 'reason' => 'Leave', 'start_date' => today()->toDateString()]);
        $this->disable($this->l1)->assertSessionHasErrors(['reason' => "{$this->l1->full_name} has an OIC. End the OIC period first."]);
        $this->disable($this->l2)->assertSessionHasErrors(['reason' => "{$this->l2->full_name} is an OIC. End the OIC period first."]);

        $this->assertSame(0, AuditLog::where('action', AuditLog::ACCOUNT_DISABLED)->count());
    }

    public function test_reactivate_gives_back_the_role_but_not_the_documents(): void
    {
        $document = $this->submitTo($this->l1);
        $this->disable($this->l1, ['replacement_id' => $this->l1b->id]);

        $this->actingAs($this->admin)->post(route('users.reactivate', $this->l1))
            ->assertSessionHas('success', "{$this->l1->full_name}'s account was reactivated.");

        $l1 = $this->l1->fresh();
        $this->assertTrue($l1->isActive());
        $this->assertTrue($l1->hasRole(Role::IMMEDIATE_SUPERVISOR));
        $this->assertSame($this->l1b->id, $document->fresh()->assigned_reviewer->id, 'documents are not given back');
        $this->assertSame(1, AuditLog::where('action', AuditLog::ACCOUNT_REACTIVATED)->count());
        $this->assertTrue(Notification::where('receiver_id', $l1->id)->where('type', Notification::TYPE_ACCOUNT_REACTIVATED)->where('channel', Notification::CHANNEL_BOTH)->exists());
    }

    public function test_reactivating_a_previous_division_chief_runs_the_handover(): void
    {
        // Maria replaced RomeoJr; now RomeoJr comes back.
        $this->actingAs($this->admin)->post(route('users.store'), [
            'email' => 'maria@dost.gov.ph', 'full_name' => 'Maria Santos', 'role' => Role::DIVISION_CHIEF, 'confirm_replace' => true,
        ])->assertSessionHasNoErrors();
        $maria = User::where('email', 'maria@dost.gov.ph')->sole();

        $plain = $this->submitTo($this->l1);
        $this->actingAs($this->l1)->post(route('reviews.store', $plain), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id]);
        $this->actingAs($this->l2)->post(route('reviews.store', $plain), ['action' => 'endorse', 'remarks' => 'OK']);
        $reviewedByRomeo = $this->submitTo($this->l1);
        $this->actingAs($this->l1)->post(route('reviews.store', $reviewedByRomeo), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id]);
        $this->actingAs($this->l2)->post(route('reviews.store', $reviewedByRomeo), ['action' => 'endorse', 'remarks' => 'OK']);
        // RomeoJr had decided on this version at another level (e.g. as an OIC).
        $earlier = $reviewedByRomeo->fresh()->currentVersion->reviewAssignments()->create([
            'reviewer_id' => $this->l3->id, 'review_level' => 1, 'assigned_at' => now(), 'ended_at' => now(),
            'end_reason' => ReviewAssignment::END_DECIDED, 'tat_working_days' => 0,
        ]);
        $earlier->review()->create(['decision' => Review::DECISION_FORWARDED, 'official_remarks' => 'Seen.', 'decided_at' => now()]);

        $this->actingAs($this->admin)->post(route('users.reactivate', $this->l3))
            ->assertSessionHas('success', "{$this->l3->full_name}'s account was reactivated. 1 document moved, 1 returned to its submitter.");

        $this->assertSame($this->l3->id, User::activeDivisionChief()->id);
        $this->assertSame(User::STATUS_DISABLED, $maria->fresh()->status);
        $this->assertSame($this->l3->id, $plain->fresh()->assigned_reviewer->id);
        $this->assertSame(Document::STATUS_RETURNED, $reviewedByRomeo->fresh()->status);
        $this->assertSame(AssignmentService::alreadyReviewedRemark($this->l3), $reviewedByRomeo->fresh()->latestReturnSummary()['remarks']);
    }
}
