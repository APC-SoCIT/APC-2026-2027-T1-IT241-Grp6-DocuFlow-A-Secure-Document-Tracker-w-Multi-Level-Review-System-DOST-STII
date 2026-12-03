<?php

namespace Tests\Feature;

use App\Models\AiFeedback;
use App\Models\AiSetting;
use App\Models\AiSuggestion;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\ReviewAssignment;
use App\Models\User;
use App\Services\AiFeedbackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

/**
 * AI feedback rows of each submission, and the AI Feedback card on the
 * review screen. Nothing generates feedback yet.
 */
class AiFeedbackTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    private User $l1b;

    private User $l2;

    private User $l3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->source = $this->user('source');
        $this->l1 = $this->user('l1');
        $this->l1b = $this->user('l1b');
        $this->l2 = $this->user('l2');
        $this->l3 = $this->user('l3');
    }

    private function user(string $name): User
    {
        return User::where('email', "{$name}@docuflow.test")->firstOrFail();
    }

    private function link(): string
    {
        return 'https://docs.google.com/document/d/'.Str::random(12).'/edit';
    }

    private function submit(?User $submitter = null, ?User $reviewer = null, array $data = []): Document
    {
        $this->actingAs($submitter ?? $this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => [$this->link()],
            'first_reviewer_id' => ($reviewer ?? $this->l1)->id,
            ...$data,
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        return Document::latest('id')->firstOrFail();
    }

    /** @return array<int, string> The version's status per review level. */
    private function rows(DocumentVersion $version): array
    {
        return $version->aiFeedback()->orderBy('review_level')->pluck('status', 'review_level')->all();
    }

    private function assertCard(User $viewer, Document $document, ?string $status): void
    {
        $this->actingAs($viewer)->get(route('documents.show', $document))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('review.aiFeedbackStatus', $status));
    }

    private function assertNoCard(User $viewer, Document $document): void
    {
        $this->actingAs($viewer)->get(route('documents.show', $document))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('review', null));
    }

    public function test_with_the_ai_assistant_off_each_review_level_gets_a_row(): void
    {
        $off = AiFeedback::STATUS_AI_OFF;

        $this->assertSame([1 => $off, 2 => $off, 3 => $off], $this->rows($this->submit()->currentVersion));
        $this->assertSame([2 => $off, 3 => $off], $this->rows($this->submit($this->l1, $this->l2)->currentVersion));
        $this->assertSame([3 => $off], $this->rows($this->submit($this->l2, $this->l3)->currentVersion));

        $this->assertSame(0, AiFeedback::whereNotNull('preliminary_remarks')->count());
        $this->assertSame(0, AiSuggestion::count());
    }

    public function test_an_other_document_gets_no_rows_even_with_the_ai_assistant_on(): void
    {
        AiSetting::sole()->update(['is_enabled' => true]);
        $document = $this->submit(data: ['document_type' => 'Other', 'document_type_other' => 'Inventory']);

        $this->assertSame([], $this->rows($document->currentVersion));
        $this->assertCard($this->l1, $document, null);
    }

    public function test_the_status_follows_the_ai_settings(): void
    {
        $memo = DocumentType::where('name', DocumentType::MEMO)->firstOrFail();
        $memo->update(['ai_feedback_enabled' => false]);

        // Off comes before the type.
        $this->assertSame([AiFeedback::STATUS_AI_OFF], array_values(array_unique($this->rows($this->submit()->currentVersion))));

        AiSetting::sole()->update(['is_enabled' => true]);
        $unchecked = $this->submit();
        $this->assertSame([AiFeedback::STATUS_TYPE_NOT_SELECTED], array_values(array_unique($this->rows($unchecked->currentVersion))));

        $memo->update(['ai_feedback_enabled' => true]);
        $this->assertSame([AiFeedback::STATUS_AI_UNAVAILABLE], array_values(array_unique($this->rows($this->submit()->currentVersion))));

        // A later change of the settings leaves earlier submissions as they were.
        $this->assertSame([AiFeedback::STATUS_TYPE_NOT_SELECTED], array_values(array_unique($this->rows($unchecked->currentVersion))));
    }

    public function test_a_resubmission_gets_its_own_rows_and_so_does_correcting_it(): void
    {
        $document = $this->submit();
        $original = $document->currentVersion;
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'return', 'remarks' => 'Fix it.']);

        AiSetting::sole()->update(['is_enabled' => true]);
        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link', 'links' => [$this->link()], 'change_note' => 'Fixed.',
        ])->assertSessionHasNoErrors();
        $second = $document->fresh()->currentVersion;

        $this->assertSame([1, 2, 3], array_keys($this->rows($second)));
        $this->assertSame([AiFeedback::STATUS_AI_UNAVAILABLE], array_values(array_unique($this->rows($second))));
        $this->assertSame([AiFeedback::STATUS_AI_OFF], array_values(array_unique($this->rows($original))), 'the original keeps its own');

        // The reviewer sees the current version's row.
        $this->assertCancelledAndCorrected($document, [
            'source_type' => 'link', 'links' => [$this->link()], 'change_note' => 'Fixed, with the annex.',
        ]);
        $corrected = $document->fresh()->currentVersion;
        $this->assertSame([2, 2], [$corrected->version_number, $corrected->attempt_number]);
        $this->assertSame([1, 2, 3], array_keys($this->rows($corrected)));
        $this->assertSame(9, AiFeedback::count());
        $this->assertCard($this->l1, $document, AiFeedback::STATUS_AI_UNAVAILABLE);
    }

    public function test_a_corrected_first_submission_gets_its_own_rows_for_its_new_type(): void
    {
        $document = $this->submit();
        $this->assertCancelledAndCorrected($document, [
            'document_type' => 'Report', 'source_type' => 'link', 'links' => [$this->link()], 'first_reviewer_id' => $this->l1->id,
        ]);
        $this->assertSame([1, 2, 3], array_keys($this->rows($document->fresh()->currentVersion)));

        // Corrected to "Other": no rows for the new attempt.
        $this->assertCancelledAndCorrected($document, [
            'document_type' => 'Other', 'document_type_other' => 'Inventory', 'source_type' => 'link',
            'links' => [$this->link()], 'first_reviewer_id' => $this->l1->id,
        ]);
        $this->assertSame([], $this->rows($document->fresh()->currentVersion));
        $this->assertSame(6, AiFeedback::count());
    }

    private function assertCancelledAndCorrected(Document $document, array $data): void
    {
        $this->actingAs($this->source)->post(route('documents.cancel', $document), ['reason' => 'Wrong file'])->assertSessionHas('success');
        $this->actingAs($this->source)->post(route('documents.cancelled.update', $document), $data)
            ->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    public function test_only_the_reviewer_it_waits_for_gets_the_card_at_their_level(): void
    {
        $document = $this->submit();
        // Tell the levels apart.
        $document->currentVersion->aiFeedback()->where('review_level', 2)->update(['status' => AiFeedback::STATUS_AI_UNAVAILABLE]);

        $this->assertCard($this->l1, $document, AiFeedback::STATUS_AI_OFF);
        $this->assertNoCard($this->source, $document);
        $this->assertNoCard($this->user('superadmin'), $document);

        $this->actingAs($this->l1)->post(route('reviews.store', $document), [
            'action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id,
        ])->assertSessionHasNoErrors();
        $this->assertCard($this->l2, $document, AiFeedback::STATUS_AI_UNAVAILABLE);
        $this->assertNoCard($this->l1, $document);

        // Returned: it waits for nobody's review.
        $this->actingAs($this->l2)->post(route('reviews.store', $document), ['action' => 'return', 'remarks' => 'Fix it.']);
        $this->assertNoCard($this->l2, $document);
    }

    public function test_an_oic_gets_the_card_and_the_absent_reviewer_does_not(): void
    {
        $this->l1->absences()->create(['oic_id' => $this->l1b->id, 'reason' => 'On leave', 'start_date' => today()->toDateString()]);
        $document = $this->submit();

        $this->assertSame($this->l1b->id, $document->openAssignment->reviewer_id);
        $this->assertCard($this->l1b, $document, AiFeedback::STATUS_AI_OFF);
        $this->actingAs($this->l1)->get(route('documents.show', $document))->assertSessionHas('error');
    }

    public function test_a_document_without_a_row_still_shows_the_card(): void
    {
        $document = $this->submit();
        $document->currentVersion->aiFeedback()->delete();

        $this->assertCard($this->l1, $document, null);
    }

    public function test_when_saving_the_rows_fails_the_submission_still_goes_through(): void
    {
        // Fails on the second of the three rows.
        AiFeedback::creating(function (AiFeedback $row) {
            if ($row->review_level === 2) {
                throw new RuntimeException('Simulated failure.');
            }
        });

        $document = $this->submit();

        $this->assertSame(Document::STATUS_PENDING_L1, $document->status);
        $this->assertSame(1, $document->currentVersion->attachments()->count());
        $this->assertSame(1, ReviewAssignment::whereNull('ended_at')->count());
        $this->assertSame(0, AiFeedback::count(), 'none of the rows, not some of them');
        $this->assertEquals(
            ['version' => 1, 'attachments' => 1, 'ai_feedback_not_recorded' => true],
            AuditLog::where('action', AuditLog::DOCUMENT_SUBMITTED)->sole()->new_values,
        );
    }

    public function test_recording_twice_never_adds_a_second_row_per_level(): void
    {
        $version = $this->submit()->currentVersion;

        $this->assertTrue(app(AiFeedbackService::class)->recordFor($version));
        $this->assertSame(3, $version->aiFeedback()->count());
    }
}
