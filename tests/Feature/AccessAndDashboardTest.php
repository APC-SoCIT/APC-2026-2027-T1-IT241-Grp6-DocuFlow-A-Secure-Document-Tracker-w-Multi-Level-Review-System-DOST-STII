<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\ReviewAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Who sees which documents, the sidebar per role, and the summary numbers
 * on My documents, the Review queue and All Documents.
 */
class AccessAndDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    private User $l1b;

    private User $l2;

    private User $l3;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
        $this->l3 = User::where('email', 'l3@docuflow.test')->firstOrFail();
        $this->superAdmin = User::where('email', 'superadmin@docuflow.test')->firstOrFail();
    }

    private function submit(User $submitter, ?User $reviewer, string $type = 'Memo'): Document
    {
        $this->actingAs($submitter)->post(route('documents.store'), [
            'document_type' => $type,
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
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

    /** A Document Source document taken all the way to Level 3. */
    private function atLevelThree(string $type = 'Memo'): Document
    {
        $document = $this->submit($this->source, $this->l1, $type);
        $this->act($this->l1, $document, 'forward', ['l2_reviewer_id' => $this->l2->id]);
        $this->act($this->l2, $document, 'endorse');

        return $document->fresh();
    }

    /** The value of a summary item, found by its key (and label, for types). */
    private function summaryValue(TestResponse $response, string $key, ?string $label = null): mixed
    {
        $groups = $response->viewData('page')['props']['summary'];
        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                if ($item['key'] === $key && ($label === null || $item['label'] === $label)) {
                    return $item['value'];
                }
            }
        }
        $this->fail("No summary item {$key} {$label}");
    }

    /** @return list<string> */
    private function listed(TestResponse $response): array
    {
        return collect($response->viewData('page')['props']['documents'])->pluck('reference_number')->sort()->values()->all();
    }

    public function test_each_role_sees_its_own_sidebar_sections(): void
    {
        $sections = fn (User $user) => $this->actingAs($user)->get(route('dashboard'))->isRedirect()
            ? $this->actingAs($user)->get(route($user->homeRoute()))->viewData('page')['props']['navigation']
            : null;

        $this->assertSame(['documents.index', 'documents.create'], $sections($this->source));
        $this->assertSame(['reviews.index', 'documents.index', 'documents.create'], $sections($this->l1));
        $this->assertSame(['reviews.index', 'documents.index', 'documents.create'], $sections($this->l2));
        $this->assertSame(['reviews.index', 'documents.index', 'documents.all'], $sections($this->l3));
        $this->assertSame(['documents.all', 'audit-trail.index', 'users.index', 'holiday-calendar.index', 'ai-settings.index'], $sections($this->superAdmin));
    }

    public function test_the_l3_cannot_open_a_level_1_document_but_it_counts_in_all_documents(): void
    {
        $atLevelOne = $this->submit($this->source, $this->l1);
        $atLevelThree = $this->atLevelThree();

        $this->actingAs($this->l3)->get(route('documents.show', $atLevelOne))
            ->assertRedirect(route('reviews.index'))
            ->assertSessionHas('error');
        $this->actingAs($this->l3)->get(route('documents.show', $atLevelThree))->assertOk();

        $all = $this->actingAs($this->l3)->get(route('documents.all'))->assertOk();
        $this->assertSame(2, $this->summaryValue($all, 'total'), 'counted: every document');
        $this->assertSame(1, $this->summaryValue($all, 'status:Pending Level 1 Review'));
        $this->assertSame(1, $this->summaryValue($all, 'status:Pending Level 3 Review'));
        $this->assertSame([$atLevelThree->reference_number], $this->listed($all), 'listed: only what reached Level 3');

        // Quick search follows the same rule.
        $this->actingAs($this->l3)->getJson(route('documents.search', ['search' => $atLevelOne->reference_number]))
            ->assertJsonCount(0, 'documents');
    }

    public function test_the_l3_keeps_documents_that_reached_level_3(): void
    {
        // An L2's own document starts at Level 3.
        $byL2 = $this->submit($this->l2, null);
        // Returned at Level 3 and resubmitted: back at Level 1, but it reached Level 3.
        $returned = $this->atLevelThree();
        $this->act($this->l3, $returned, 'return');
        $this->actingAs($this->source)->post(route('documents.resubmit', $returned), [
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'change_note' => 'Fixed.',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $returned->fresh()->current_review_level);

        foreach ([$byL2, $returned] as $document) {
            $this->assertTrue($document->fresh()->isVisibleTo($this->l3), $document->reference_number);
        }
        $this->assertSame(
            collect([$byL2, $returned])->pluck('reference_number')->sort()->values()->all(),
            Document::visibleTo($this->l3)->pluck('reference_number')->sort()->values()->all(),
        );
    }

    public function test_the_super_admin_opens_any_document_and_it_is_recorded(): void
    {
        $document = $this->submit($this->source, $this->l1);

        $this->actingAs($this->superAdmin)->get(route('documents.show', $document))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('review', null)->where('canCancel', false));

        $row = AuditLog::where('action', AuditLog::DOCUMENT_OPENED_BY_SUPER_ADMIN)->sole();
        $this->assertSame([$this->superAdmin->id, $document->id], [$row->actor_id, $row->document_id]);
        $this->assertSame(ReviewAssignment::STATE_NEW, $document->fresh()->review_state, 'not an opening by the reviewer');

        // My documents isn't theirs: they go to All Documents.
        $this->actingAs($this->superAdmin)->get(route('documents.index'))->assertRedirect(route('documents.all'));
        $all = $this->actingAs($this->superAdmin)->get(route('documents.all'))->assertOk();
        $this->assertSame([$document->reference_number], $this->listed($all));
    }

    public function test_a_document_source_and_l1_see_only_their_own_documents(): void
    {
        $mine = $this->submit($this->source, $this->l1);
        $other = $this->submit($this->l1b, $this->l2); // an L1's own document, at Level 2

        $this->assertTrue($mine->isVisibleTo($this->source));
        $this->assertFalse($other->isVisibleTo($this->source));
        $this->assertTrue($mine->isVisibleTo($this->l1), 'assigned to them');
        $this->assertFalse($other->isVisibleTo($this->l1), 'neither theirs nor assigned');
        $this->assertTrue($other->isVisibleTo($this->l2));
    }

    public function test_my_documents_summary_for_a_document_source(): void
    {
        $returned = $this->submit($this->source, $this->l1);
        $this->act($this->l1, $returned, 'return');
        $this->actingAs($this->source)->post(route('documents.resubmit', $returned), [
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'change_note' => 'Fixed.',
        ]);
        $this->submit($this->source, $this->l1b);
        $this->submit($this->l1, $this->l2); // someone else's

        $page = $this->actingAs($this->source)->get(route('documents.index'));
        $this->assertSame(2, $this->summaryValue($page, 'submitted'));
        $this->assertSame(2, $this->summaryValue($page, 'status:Pending Level 1 Review'));
        $this->assertSame(0, $this->summaryValue($page, 'status:Returned to Source'));
        $this->assertSame(0, $this->summaryValue($page, 'status:Cancelled by Source'));
        $this->assertSame(1, $this->summaryValue($page, 'resubmissions'));
    }

    public function test_my_documents_summary_for_reviewers(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 09:00', 'Asia/Manila')); // a Monday
        $forwarded = $this->submit($this->source, $this->l1);
        $returned = $this->submit($this->source, $this->l1);
        $this->submit($this->l1, $this->l2); // the L1's own document

        $this->travelTo(Carbon::parse('2026-10-07 09:00', 'Asia/Manila')); // TAT 2
        $this->act($this->l1, $forwarded, 'forward', ['l2_reviewer_id' => $this->l2->id]);
        $this->travelTo(Carbon::parse('2026-10-08 09:00', 'Asia/Manila')); // TAT 3
        $this->act($this->l1, $returned, 'return');
        $this->act($this->l2, $forwarded, 'endorse'); // TAT 1
        $this->act($this->l3, $forwarded, 'approve'); // TAT 0

        $l1 = $this->actingAs($this->l1)->get(route('documents.index'));
        $this->assertSame(1, $this->summaryValue($l1, 'submitted'));
        $this->assertSame(1, $this->summaryValue($l1, 'status:Pending Level 2 Review'));
        $this->assertSame(1, $this->summaryValue($l1, 'returned'));
        $this->assertSame(1, $this->summaryValue($l1, 'forwarded'));
        $this->assertEquals(2.5, $this->summaryValue($l1, 'tat'));

        $l2 = $this->actingAs($this->l2)->get(route('documents.index'));
        $this->assertSame(1, $this->summaryValue($l2, 'endorsed'));
        $this->assertSame(0, $this->summaryValue($l2, 'submitted'));

        $l3 = $this->actingAs($this->l3)->get(route('documents.index'));
        $this->assertSame(1, $this->summaryValue($l3, 'reviewed'));
        $this->assertSame(1, $this->summaryValue($l3, 'approved'));
        $this->assertSame(0, $this->summaryValue($l3, 'returned'));
        $this->assertEquals(0, $this->summaryValue($l3, 'tat'));
        // My documents for the L3 is what they reviewed, not every Level 3 document.
        $this->assertSame([$forwarded->reference_number], $this->listed($l3));
    }

    public function test_review_queue_summary_and_the_division_chiefs_workload(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 09:00', 'Asia/Manila'));
        $opened = $this->submit($this->source, $this->l1);
        $this->submit($this->source, $this->l1);
        $this->submit($this->source, $this->l1b);
        $this->actingAs($this->l1)->get(route('documents.show', $opened)); // now Ongoing

        $this->travelTo(Carbon::parse('2026-10-14 09:00', 'Asia/Manila')); // 6 working days later
        $this->artisan('docuflow:overdue-reminders')->assertSuccessful(); // the daily check marks them overdue
        $queue = $this->actingAs($this->l1)->get(route('reviews.index'));
        $this->assertSame(1, $this->summaryValue($queue, 'new'));
        $this->assertSame(1, $this->summaryValue($queue, 'ongoing'));
        $this->assertSame(2, $this->summaryValue($queue, 'pending'), 'Pending = New + Ongoing');
        $this->assertSame(2, $this->summaryValue($queue, 'overdue'));
        $queue->assertInertia(fn (AssertableInertia $page) => $page->where('workload', null));

        $this->actingAs($this->l3)->get(route('reviews.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('workload', fn ($rows) => collect($rows)->pluck('pending', 'name')->all() === [
                    $this->l1b->full_name => 1,
                    $this->l1->full_name => 2,
                    'Beejay Carpio' => 0,
                    $this->l2->full_name => 0,
                ]));
    }

    public function test_all_documents_filters_and_counts(): void
    {
        $this->travelTo(Carbon::parse('2026-09-15 10:00', 'Asia/Manila'));
        $september = $this->atLevelThree('Report');
        $this->act($this->l3, $september, 'approve');

        $this->travelTo(Carbon::parse('2026-10-15 10:00', 'Asia/Manila'));
        $october = $this->atLevelThree('Memo');
        $this->act($this->l3, $october, 'approve');
        $this->submit($this->source, $this->l1, 'Memo'); // still at Level 1

        $all = $this->actingAs($this->l3)->get(route('documents.all'));
        $this->assertSame(3, $this->summaryValue($all, 'total'));
        $this->assertSame(1, $this->summaryValue($all, 'type', 'Report'), 'approved Reports');
        $this->assertSame(1, $this->summaryValue($all, 'type', 'Memo'), 'approved Memos');
        $this->assertSame(0, $this->summaryValue($all, 'overdue'));
        $all->assertInertia(fn (AssertableInertia $page) => $page->where('monthOptions.2026-10', 'October 2026'));

        // A month preset.
        $october = $this->actingAs($this->l3)->get(route('documents.all', ['month' => '2026-10']));
        $this->assertSame(2, $this->summaryValue($october, 'total'));
        $this->assertSame(0, $this->summaryValue($october, 'type', 'Report'));
        // A date range and a type.
        $range = $this->actingAs($this->l3)->get(route('documents.all', ['from' => '2026-09-01', 'to' => '2026-09-30', 'type' => 'Report']));
        $this->assertSame(1, $this->summaryValue($range, 'total'));
        $this->assertSame([$september->reference_number], $this->listed($range));

        // Nothing matches: zero counts and no rows ("No records found").
        $none = $this->actingAs($this->l3)->get(route('documents.all', ['month' => '2026-01']));
        $this->assertSame(0, $this->summaryValue($none, 'total'));
        $this->assertSame(0, $this->summaryValue($none, 'status:Approved - Complete'));
        $this->assertNull($this->summaryValue($none, 'tat'));
        $this->assertSame([], $this->listed($none));

        // The Super Admin can also filter by status, and sees every document.
        $approved = $this->actingAs($this->superAdmin)->get(route('documents.all', ['status' => Document::STATUS_APPROVED]));
        $this->assertSame(2, $this->summaryValue($approved, 'total'));
        $this->assertSame(1, $this->summaryValue($approved, 'type', 'Memo'));
        $this->assertCount(2, $this->listed($approved));
        // The L3 can filter by status too.
        $this->assertSame(2, $this->summaryValue($this->actingAs($this->l3)->get(route('documents.all', ['status' => Document::STATUS_APPROVED])), 'total'));
    }
}
