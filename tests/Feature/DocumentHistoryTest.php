<?php

namespace Tests\Feature;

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
 * View Document: the details, and a history that merges the reviewers'
 * remarks with the system records, in time order.
 */
class DocumentHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse("2026-10-05 {$time}", 'Asia/Manila'));
    }

    private function link(): string
    {
        return 'https://docs.google.com/document/d/'.Str::random(12).'/edit';
    }

    /** @return array<string, mixed> */
    private function props(TestResponse $response): array
    {
        return $response->viewData('page')['props'];
    }

    public function test_a_cancelled_corrected_returned_and_resubmitted_document_shows_it_all_in_order(): void
    {
        $this->at('09:00');
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo', 'source_type' => 'link', 'links' => [$this->link()], 'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();
        $document = Document::sole();
        $memo = $document->reference_number;

        $this->at('09:10');
        $this->actingAs($this->source)->post(route('documents.cancel', $document), ['reason' => 'Wrong document type'])
            ->assertSessionHasNoErrors();

        $this->at('09:20');
        $this->actingAs($this->source)->post(route('documents.cancelled.update', $document), [
            'document_type' => 'Report', 'source_type' => 'link', 'links' => [$this->link()], 'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();
        $report = $document->fresh()->reference_number;
        $this->assertNotSame($memo, $report);

        $this->at('10:00');
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'return', 'remarks' => 'Add the annex.'])
            ->assertSessionHasNoErrors();

        $this->at('11:00');
        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link', 'links' => [$this->link()], 'change_note' => 'Added the annex.',
        ])->assertSessionHasNoErrors();

        $props = $this->props($this->actingAs($this->l1)->get(route('documents.show', $document))->assertOk());

        // The system records, oldest first, each with what its note means.
        $this->assertSame(
            [
                ['Submission cancelled by the submitter', 'Reason', 'Wrong document type'],
                ['Reference number changed', 'Reference number', "{$memo} → {$report}"],
                ['Corrected and submitted again', null, null],
            ],
            collect($props['systemRecords'])->map(fn ($r) => [$r['title'], $r['noteLabel'], $r['note']])->all(),
        );
        $this->assertSame($this->source->full_name, $props['systemRecords'][0]['by']);

        // Everything together, in time order: what the history tab merges.
        $events = collect($props['systemRecords'])->map(fn ($r) => [Carbon::parse($r['at']), $r['title']])
            ->concat(collect($props['reviews'])->map(fn ($r) => [Carbon::parse($r['reviewed_at']), "Review: {$r['action']}"]))
            ->concat(collect($props['revisions'])->map(fn ($r) => [Carbon::parse($r['submitted_at']), "Revision {$r['revision_number']}"]))
            ->sortBy(fn ($e) => $e[0]->timestamp, SORT_REGULAR)
            ->pluck(1)
            ->values()
            ->all();
        $this->assertSame([
            'Submission cancelled by the submitter',
            'Reference number changed',
            'Corrected and submitted again',
            'Review: Returned',
            'Revision 1',
        ], $events);
    }

    public function test_a_cancelled_resubmission_says_so(): void
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo', 'source_type' => 'link', 'links' => [$this->link()], 'first_reviewer_id' => $this->l1->id,
        ]);
        $document = Document::sole();
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'return', 'remarks' => 'Fix it.']);
        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link', 'links' => [$this->link()], 'change_note' => 'Fixed.',
        ]);
        $this->actingAs($this->source)->post(route('documents.cancel', $document), ['reason' => 'Forgot the annex']);

        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('systemRecords', 1)
                ->where('systemRecords.0.title', 'Resubmission cancelled by the submitter')
                ->where('systemRecords.0.note', 'Forgot the annex'));
    }

    public function test_an_ordinary_submission_adds_no_system_record_and_the_details_are_complete(): void
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo', 'description' => 'Leave schedule.', 'source_type' => 'link',
            'links' => [$this->link()], 'first_reviewer_id' => $this->l1->id,
        ]);
        $document = Document::sole();

        $this->actingAs($this->source)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('systemRecords', 0)
                ->where('document.reference_number', $document->reference_number)
                ->where('document.document_type', 'Memo')
                ->where('document.description', 'Leave schedule.')
                ->where('document.submitted_by', $this->source->full_name)
                ->has('document.submitted_at')
                ->where('document.status', Document::STATUS_PENDING_L1)
                ->where('document.review_level', 1)
                ->where('document.assigned_reviewer', $this->l1->full_name)
                ->where('document.review_state', ReviewAssignment::STATE_NEW)
                ->where('document.tat_days', 0)
                ->where('document.revision_count', 0));
    }

    public function test_someone_without_access_gets_the_permission_message(): void
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo', 'source_type' => 'link', 'links' => [$this->link()], 'first_reviewer_id' => $this->l1->id,
        ]);

        $this->actingAs(User::where('email', 'l1b@docuflow.test')->firstOrFail())
            ->get(route('documents.show', Document::sole()))
            ->assertRedirect(route('reviews.index'))
            ->assertSessionHas('error', "You don't have permission to view this document.");
    }
}
