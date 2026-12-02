<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\OicPeriod;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Models\User;
use App\Services\OicService;
use App\Services\OverdueReminderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Officer-in-Charge (OIC) periods: assigning, routing while open, ending.
 */
class OicTest extends TestCase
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

    private function assignOic(User $absent, User $oic, string $reason = 'On leave until December 4, per Office Order No. 12')
    {
        return $this->actingAs($this->admin)->post(route('users.oic', $absent), ['oic_id' => $oic->id, 'reason' => $reason]);
    }

    public function test_an_oic_for_an_l1_takes_the_waiting_and_new_documents_and_decides_as_level_1(): void
    {
        $waiting = $this->submitTo($this->l1);

        $this->assignOic($this->l1, $this->l1b)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "{$this->l1b->full_name} is now the OIC for {$this->l1->full_name}. 1 document moved.");

        $period = OicPeriod::sole();
        $this->assertSame([$this->l1->id, $this->l1b->id, null], [$period->absent_reviewer_id, $period->oic_id, $period->end_date]);
        $open = $waiting->fresh()->openAssignment;
        $this->assertSame([$this->l1b->id, $this->l1->id, 1], [$open->reviewer_id, $open->covered_reviewer_id, $open->review_level]);
        $this->assertSame($this->l1->id, $waiting->fresh()->first_reviewer_id, 'an OIC move is not permanent');
        $this->assertSame("Moved to {$this->l1b->full_name} as Officer-in-Charge for {$this->l1->full_name}.", AuditLog::where('action', AuditLog::DOCUMENT_MOVED)->sole()->details);
        $this->assertSame('On leave until December 4, per Office Order No. 12', AuditLog::where('action', AuditLog::OIC_ASSIGNED)->sole()->details);
        $this->assertTrue(Notification::where('receiver_id', $this->l1b->id)->where('message', "You are now the OIC for {$this->l1->full_name} until the OIC period ends.")->exists());

        // A new submission to the absent L1 goes to the OIC.
        $new = $this->submitTo($this->l1);
        $this->assertSame([$this->l1b->id, $this->l1->id], [$new->fresh()->openAssignment->reviewer_id, $new->fresh()->openAssignment->covered_reviewer_id]);

        // The OIC sees it in their queue, marked as OIC, and decides as Level 1.
        $this->actingAs($this->l1b)->get(route('reviews.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('documents', 2)
                ->where('documents.0.assigned_reviewer', "{$this->l1b->full_name} (OIC for {$this->l1->full_name})")
                ->where('documents.0.oic_for', $this->l1->full_name));
        $this->actingAs($this->l1b)->post(route('reviews.store', $new), ['action' => 'forward', 'remarks' => 'OK as OIC.', 'l2_reviewer_id' => $this->l2->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_PENDING_L2, $new->fresh()->status);

        $this->actingAs($this->source)->get(route('documents.show', $new))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('reviews.0.reviewer', "{$this->l1b->full_name} as OIC for {$this->l1->full_name}"));

        // The User Accounts list shows the OIC.
        $this->actingAs($this->admin)->get(route('users.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('users', fn ($users) => collect($users)->firstWhere('id', $this->l1->id)['oic'] === $this->l1b->full_name));
    }

    public function test_ending_the_period_moves_the_rest_back(): void
    {
        $this->assignOic($this->l1, $this->l1b)->assertSessionHasNoErrors();
        $decided = $this->submitTo($this->l1);
        $left = $this->submitTo($this->l1);
        $this->actingAs($this->l1b)->post(route('reviews.store', $decided), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id]);

        $this->actingAs($this->admin)->post(route('users.oic.end', $this->l1))
            ->assertSessionHas('success', "The OIC period for {$this->l1->full_name} ended. 1 document moved.");

        $this->assertNotNull(OicPeriod::sole()->end_date);
        $this->assertSame([$this->l1->id, null], [$left->fresh()->openAssignment->reviewer_id, $left->fresh()->openAssignment->covered_reviewer_id]);
        $this->assertSame(ReviewAssignment::END_OIC_ENDED, ReviewAssignment::where('reviewer_id', $this->l1b->id)->where('end_reason', ReviewAssignment::END_OIC_ENDED)->sole()->end_reason);
        $this->assertSame("Moved back to {$this->l1->full_name} because the OIC period ended.", AuditLog::where('action', AuditLog::DOCUMENT_MOVED)->latest('id')->first()->details);
        $this->assertSame(1, AuditLog::where('action', AuditLog::OIC_ENDED)->count());
        // The OIC's decision stays with the OIC's name.
        $this->assertSame($this->l1b->id, Review::sole()->assignment->reviewer_id);

        // New documents go to the L1 again.
        $this->assertSame($this->l1->id, $this->submitTo($this->l1)->fresh()->openAssignment->reviewer_id);
    }

    public function test_a_document_the_oic_already_reviewed_stays_with_the_absent_reviewer(): void
    {
        // Nairb (L2) reviewed this version at Level 2; it is now at Level 3 with the Division Chief.
        $document = $this->submitTo($this->l1);
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id]);
        $this->actingAs($this->l2)->post(route('reviews.store', $document), ['action' => 'endorse', 'remarks' => 'OK']);
        $other = $this->submitTo($this->l1);
        $this->actingAs($this->l1)->post(route('reviews.store', $other), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2b->id]);
        $this->actingAs($this->l2b)->post(route('reviews.store', $other), ['action' => 'endorse', 'remarks' => 'OK']);

        $this->actingAs($this->admin)->get(route('users.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('users', fn ($users) => collect(collect($users)->firstWhere('id', $this->l3->id)['oic_options'])->firstWhere('id', $this->l2->id)['stay'] === 1));

        $this->assignOic($this->l3, $this->l2)
            ->assertSessionHas('success', "{$this->l2->full_name} is now the OIC for {$this->l3->full_name}. 1 document moved.");

        $this->assertSame($this->l3->id, $document->fresh()->openAssignment->reviewer_id, 'stays: not a system return');
        $this->assertSame(Document::STATUS_PENDING_L3, $document->fresh()->status);
        $this->assertSame($this->l2->id, $other->fresh()->openAssignment->reviewer_id);
        $this->assertSame(0, AuditLog::where('action', AuditLog::DOCUMENT_RETURNED_BY_SYSTEM)->count());

        // An OIC for the Division Chief decides as Level 3.
        $this->actingAs($this->l2)->post(route('reviews.store', $other), ['action' => 'approve', 'remarks' => 'Approved as OIC.'])->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_APPROVED, $other->fresh()->status);
    }

    public function test_the_division_chief_is_never_in_the_oic_list_and_blocked_cases(): void
    {
        $waiting = app(OicService::class)->waitingFor($this->l1);
        $options = app(OicService::class)->oicOptions($this->l1, $waiting)->modelKeys();
        $this->assertNotContains($this->l3->id, $options);
        $this->assertEqualsCanonicalizing([$this->l1b->id, $this->l2->id, $this->l2b->id], $options);

        $this->assignOic($this->l1, $this->l3)->assertSessionHasErrors(['oic_id' => 'The selected OIC is no longer available. Please select another.']);
        $this->actingAs($this->admin)->post(route('users.oic', $this->l1), ['oic_id' => $this->l1b->id])->assertSessionHasErrors(['reason' => 'Give the reason for the OIC period.']);
        $this->assignOic($this->source, $this->l1)->assertSessionHasErrors(['oic_id' => 'Only an active Immediate Supervisor (L1), Section Head (L2) or Division Chief (L3) can have an OIC.']);

        $this->assignOic($this->l1, $this->l1b)->assertSessionHasNoErrors();
        $this->assignOic($this->l1, $this->l2)->assertSessionHasErrors(['oic_id' => "{$this->l1->full_name} already has an OIC."]);
        $this->assignOic($this->l1b, $this->l2)->assertSessionHasErrors(['oic_id' => "{$this->l1b->full_name} is an OIC. End that OIC period first."]);
        // Someone who has an OIC can't be one.
        $this->assertNotContains($this->l1->id, app(OicService::class)->oicOptions($this->l2, collect())->modelKeys());

        // The submitter of a waiting document can't be its OIC.
        $this->submitTo($this->l1);
        $this->actingAs($this->l2)->post(route('documents.store'), [
            'document_type' => 'Memo', 'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
        ])->assertSessionHasNoErrors();
        $this->assertNotContains($this->l2->id, app(OicService::class)->oicOptions($this->l3, app(OicService::class)->waitingFor($this->l3))->modelKeys());
    }

    public function test_the_forward_and_endorse_choices_show_the_oic(): void
    {
        $this->assignOic($this->l2, $this->l1b)->assertSessionHasNoErrors();
        $document = $this->submitTo($this->l1);

        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('review.l2Reviewers', fn ($list) => collect($list)->pluck('name')->contains("{$this->l1b->full_name} (OIC for {$this->l2->full_name})")));

        // Forwarded to the absent Section Head: it goes to the OIC.
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id])->assertSessionHasNoErrors();
        $this->assertSame([$this->l1b->id, $this->l2->id, 2], [
            $document->fresh()->openAssignment->reviewer_id, $document->fresh()->openAssignment->covered_reviewer_id, $document->fresh()->openAssignment->review_level,
        ]);

        // The Division Chief's OIC shows on Endorse.
        $this->actingAs($this->admin)->post(route('users.oic', $this->l3), ['oic_id' => $this->l2b->id, 'reason' => 'Leave'])->assertSessionHasNoErrors();
        $this->actingAs($this->l1b)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('review.l3Reviewer.name', "{$this->l2b->full_name} (OIC for the Division Chief (L3))"));
    }

    public function test_level_2_overdue_reminders_go_to_the_division_chiefs_oic(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 10:00', 'Asia/Manila'));
        $document = $this->submitTo($this->l1);
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id]);
        OicPeriod::create(['absent_reviewer_id' => $this->l3->id, 'oic_id' => $this->l2b->id, 'reason' => 'Leave', 'start_date' => '2026-10-05']);

        $this->travelTo(Carbon::parse('2026-10-14 10:00', 'Asia/Manila'));
        app(OverdueReminderService::class)->sendDue();

        $this->assertTrue(Notification::where('receiver_id', $this->l2b->id)->where('type', Notification::TYPE_OVERDUE)->exists());
        $this->assertFalse(Notification::where('receiver_id', $this->l3->id)->where('type', Notification::TYPE_OVERDUE)->exists());
    }
}
