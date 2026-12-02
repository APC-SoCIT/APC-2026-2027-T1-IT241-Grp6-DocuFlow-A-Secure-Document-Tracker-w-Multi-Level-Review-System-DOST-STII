<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The search box: what it matches, what each role can find, and the list it
 * shows before anything is typed.
 */
class SearchTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    private User $l2;

    private User $l3;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
        $this->l3 = User::where('email', 'l3@docuflow.test')->firstOrFail();
        $this->superAdmin = User::where('email', 'superadmin@docuflow.test')->firstOrFail();
    }

    private function submit(User $submitter, ?User $reviewer, array $data = []): Document
    {
        $this->actingAs($submitter)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $reviewer?->id,
            ...$data,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    private function search(User $user, array $params = []): TestResponse
    {
        return $this->actingAs($user)->getJson(route('documents.search', $params))->assertOk();
    }

    /** @return list<string> */
    private function found(TestResponse $response): array
    {
        return collect($response->json('documents'))->pluck('reference_number')->sort()->values()->all();
    }

    public function test_search_matches_the_reference_type_description_and_submitter_name(): void
    {
        $memo = $this->submit($this->source, $this->l1, ['description' => 'Leave schedule for December']);
        $report = $this->submit($this->source, $this->l1, ['document_type' => 'Report']);
        $bySofia = $this->submit($this->l1, $this->l2);

        $this->assertSame([$memo->reference_number], $this->found($this->search($this->source, ['search' => $memo->reference_number])));
        $this->assertSame([$report->reference_number], $this->found($this->search($this->source, ['search' => 'report'])));
        $this->assertSame([$memo->reference_number], $this->found($this->search($this->source, ['search' => 'december'])));

        // The submitter's name: everyone the L2 can see that Sofia submitted.
        $this->assertSame([$bySofia->reference_number], $this->found($this->search($this->l2, ['search' => 'Sofia'])));
        $this->assertSame(
            collect([$memo, $report])->pluck('reference_number')->sort()->values()->all(),
            $this->found($this->search($this->superAdmin, ['search' => $this->source->full_name])),
        );
        $this->assertSame('Documents', $this->search($this->source, ['search' => 'memo'])->json('title'));
    }

    public function test_the_l3_cannot_find_a_level_1_document_but_the_super_admin_can(): void
    {
        $levelOne = $this->submit($this->source, $this->l1);
        $byL2 = $this->submit($this->l2, null); // straight to Level 3

        $this->assertSame([], $this->found($this->search($this->l3, ['search' => $levelOne->reference_number])));
        $this->assertSame([$byL2->reference_number], $this->found($this->search($this->l3, ['search' => $byL2->reference_number])));
        $this->assertSame([$levelOne->reference_number], $this->found($this->search($this->superAdmin, ['search' => $levelOne->reference_number])));
        $this->assertSame([], $this->found($this->search($this->l1, ['search' => $byL2->reference_number])));
    }

    public function test_cancelled_by_source_can_be_filtered(): void
    {
        $cancelled = $this->submit($this->source, $this->l1);
        $this->actingAs($this->source)->post(route('documents.cancel', $cancelled), ['reason' => 'Wrong file']);
        $this->submit($this->source, $this->l1);

        $this->assertSame([$cancelled->reference_number], $this->found($this->search($this->source, ['status' => Document::STATUS_CANCELLED])));
    }

    public function test_the_list_before_searching_depends_on_the_role(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 09:00', 'Asia/Manila'));
        $first = $this->submit($this->source, $this->l1);
        $this->travelTo(Carbon::parse('2026-10-05 10:00', 'Asia/Manila'));
        $second = $this->submit($this->source, $this->l1);
        $this->travelTo(Carbon::parse('2026-10-05 11:00', 'Asia/Manila'));
        $byOther = $this->submit($this->l1, $this->l2);

        // The L1 reviews the second, then the first: most recently reviewed first.
        $this->actingAs($this->l1)->post(route('reviews.store', $second), ['action' => 'return', 'remarks' => 'Fix it.']);
        $this->travelTo(Carbon::parse('2026-10-05 12:00', 'Asia/Manila'));
        $this->actingAs($this->l1)->post(route('reviews.store', $first), ['action' => 'return', 'remarks' => 'Fix it.']);

        $source = $this->search($this->source);
        $this->assertSame('Recently submitted', $source->json('title'));
        $this->assertSame([$second->reference_number, $first->reference_number], $source->json('documents.*.reference_number'));

        $l1 = $this->search($this->l1);
        $this->assertSame('Recently reviewed', $l1->json('title'));
        $this->assertSame([$first->reference_number, $second->reference_number], $l1->json('documents.*.reference_number'));

        $this->assertSame('Recently reviewed', $this->search($this->l3)->json('title'));
        $this->assertSame([], $this->search($this->l3)->json('documents'));

        $admin = $this->search($this->superAdmin);
        $this->assertSame('Recently submitted in DocuFlow', $admin->json('title'));
        $this->assertSame(
            [$byOther->reference_number, $second->reference_number, $first->reference_number],
            $admin->json('documents.*.reference_number'),
        );
    }

    public function test_all_documents_takes_the_search_term(): void
    {
        $this->submit($this->source, $this->l1, ['description' => 'Budget for the new laboratory']);
        $other = $this->submit($this->source, $this->l1);

        $page = $this->actingAs($this->superAdmin)->get(route('documents.all', ['search' => 'laboratory']))->assertOk();
        $this->assertCount(1, $page->viewData('page')['props']['documents']);
        $this->assertSame('laboratory', $page->viewData('page')['props']['filters']->search);
        $this->assertNotContains($other->reference_number, collect($page->viewData('page')['props']['documents'])->pluck('reference_number'));
    }
}
