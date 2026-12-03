<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Notification;
use App\Models\ReferenceCounter;
use App\Models\Review;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Every path of the two use cases: submit/resubmit and the three review levels.
 */
class DocumentWorkflowTest extends TestCase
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
        Storage::fake();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
        $this->l3 = User::where('email', 'l3@docuflow.test')->firstOrFail();
    }

    private function submit(array $overrides = []): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            // A different Google file each time, so no submission is a duplicate.
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $this->l1->id,
            ...$overrides,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    /** Post a review action; remarks are filled in unless given. */
    private function act(User $reviewer, Document $document, array $data)
    {
        return $this->actingAs($reviewer)->post(route('reviews.store', $document), [
            'remarks' => 'Reviewed.',
            ...$data,
        ]);
    }

    /** Drive a fresh document up to the given review level. */
    private function documentAtLevel(int $level): Document
    {
        $document = $this->submit();

        if ($level >= 2) {
            $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id]);
        }
        if ($level >= 3) {
            $this->act($this->l2, $document, ['action' => 'endorse']);
        }

        return $document->fresh();
    }

    private function reviewerAt(int $level): User
    {
        return [1 => $this->l1, 2 => $this->l2, 3 => $this->l3][$level];
    }

    private function holderId(Document $document): ?int
    {
        return $document->fresh()->assigned_reviewer?->id;
    }

    public function test_full_path_submit_forward_endorse_approve(): void
    {
        $document = $this->submit();

        $this->assertMatchesRegularExpression('/^MEMO-\d{4}-00001$/', $document->reference_number);
        $this->assertSame(Document::STATUS_PENDING_L1, $document->status);
        $this->assertSame($this->l1->id, $this->holderId($document));
        $this->assertSame(0, $document->revision_count, 'a new submission has no revisions');
        $this->assertSame([1], $document->versions()->pluck('version_number')->all(), 'the original submission is version 1');
        $this->assertTrue($this->l1->notifications()->where('document_id', $document->id)->where('type', Notification::TYPE_NEW_ASSIGNMENT)->exists());

        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id])
            ->assertRedirect(route('reviews.index'))
            ->assertSessionHas('success', "{$document->reference_number} forwarded to {$this->l2->full_name}\nNow Pending Level 2 Review");
        $this->assertSame(Document::STATUS_PENDING_L2, $document->fresh()->status);
        $this->assertSame($this->l2->id, $this->holderId($document));

        $this->act($this->l2, $document, ['action' => 'endorse']);
        $this->assertSame(Document::STATUS_PENDING_L3, $document->fresh()->status);
        $this->assertSame($this->l3->id, $this->holderId($document));

        $this->act($this->l3, $document, ['action' => 'approve'])
            ->assertSessionHas('success', "{$document->reference_number} approved\nNow Approved - Complete");
        $this->assertSame(Document::STATUS_APPROVED, $document->fresh()->status);
        $this->assertNull($this->holderId($document));

        $reviews = $this->reviewsOf($document)->with('assignment')->get();
        $this->assertSame([Review::DECISION_FORWARDED, Review::DECISION_ENDORSED, Review::DECISION_APPROVED], $reviews->pluck('decision')->all());
        $this->assertSame([0, 0, 0], $reviews->map(fn (Review $r) => $r->assignment->tat_working_days)->all());
        $this->assertSame([1, 2, 3], $reviews->map(fn (Review $r) => $r->assignment->review_level)->all());
        $this->assertTrue($this->source->notifications()->where('type', Notification::TYPE_APPROVED)->exists());
    }

    public function test_return_at_each_level_then_resubmit_goes_back_to_the_same_l1(): void
    {
        foreach ([1, 2, 3] as $level) {
            $document = $this->documentAtLevel($level);
            $reference = $document->reference_number;
            $dateSubmitted = $document->date_submitted;

            $this->travel(1)->days();

            $this->act($this->reviewerAt($level), $document, ['action' => 'return', 'remarks' => "Fix level {$level} issues."])
                ->assertSessionHasNoErrors();
            $this->assertSame(Document::STATUS_RETURNED, $document->fresh()->status, "returned at level {$level}");
            $this->assertTrue($this->source->notifications()
                ->where('document_id', $document->id)
                ->where('type', Notification::TYPE_RETURNED)
                ->where('channel', Notification::CHANNEL_BOTH)
                ->exists());

            $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
                'source_type' => 'link',
                'links' => ["https://docs.google.com/document/d/level{$level}-v2/edit"],
                'change_note' => 'Addressed the remarks.',
            ])->assertSessionHasNoErrors();

            $document = $document->fresh();
            $this->assertSame($reference, $document->reference_number, 'reference number never changes');
            $this->assertSame(Document::STATUS_PENDING_L1, $document->status);
            $this->assertSame(1, $document->current_review_level);
            $this->assertSame($this->l1->id, $this->holderId($document), "back to the same L1 after a level {$level} return");
            $this->assertSame(1, $document->revision_count);
            $this->assertTrue($dateSubmitted->equalTo($document->date_submitted), 'Date Submitted never changes on resubmission');
            $this->assertTrue($document->currentVersion->submitted_at > $dateSubmitted, 'the revision keeps its own resubmission date');

            $this->travelBack();
        }
    }

    /**
     * Version 1 is the original submission; each resubmission is a new
     * version with its own links or files. A decision is on the version
     * that was under review.
     */
    public function test_each_resubmission_is_a_new_version_and_reviews_are_of_the_version_under_review(): void
    {
        $document = $this->submit();
        $original = $document->currentVersion;
        $originalLink = $original->attachments()->value('link_url');

        // Returned: the decision is on version 1.
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Add the budget table.']);
        $this->assertSame(1, $this->reviewsOf($document)->get()->last()->assignment->version->version_number);

        // Resubmitted: version 2 with its own link. Version 1 stays.
        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/abc123v2/edit'],
            'change_note' => 'Added the budget table.',
        ])->assertSessionHasNoErrors();

        $version2 = $document->fresh()->currentVersion;
        $this->assertSame(2, $version2->version_number);
        $this->assertSame(1, $version2->attempt_number);
        $this->assertSame('Added the budget table.', $version2->change_note);
        $this->assertSame(['https://docs.google.com/document/d/abc123v2/edit'], $version2->attachments()->pluck('link_url')->all());
        $this->assertSame([$originalLink], $original->attachments()->pluck('link_url')->all(), 'the original submission never changes');

        // Returned again: the decision is on version 2.
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Totals are wrong.']);
        $this->assertSame(2, $this->reviewsOf($document)->get()->last()->assignment->version->version_number);

        // Resubmitted with a file: version 3, and the next decision is on version 3.
        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'file',
            'files' => [UploadedFile::fake()->create('Budget v3.pdf', 100, 'application/pdf')],
            'change_note' => 'Fixed the totals.',
        ])->assertSessionHasNoErrors();

        $version3 = $document->fresh()->currentVersion;
        $this->assertSame(3, $version3->version_number);
        $upload = $version3->attachments()->sole();
        $this->assertSame('Budget v3.pdf', $upload->file_name);
        $this->assertSame('application/pdf', $upload->mime_type);
        $this->assertSame(64, strlen($upload->content_hash));
        Storage::assertExists($upload->file_path);

        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id]);
        $this->assertSame(3, $this->reviewsOf($document)->get()->last()->assignment->version->version_number);

        // A reviewer whose only review is of a later version can still find and open it.
        $this->act($this->l2, $document, ['action' => 'return', 'remarks' => 'Needs a signature.']);
        $this->actingAs($this->l2)->get(route('documents.index'))
            ->assertInertia(fn ($page) => $page->has('documents', 1)->where('documents.0.id', $document->id));

        $this->assertSame(4, $this->reviewsOf($document)->count());
        $this->actingAs($this->l2)->get(route('documents.show', $document))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('document.revision_count', 2)
                ->where('revisions.1.attachments.0.name', 'Budget v3.pdf')
                ->where('originalAttachments.0.url', $originalLink)
                ->where('lastReturn.remarks', 'Needs a signature.')
                ->where('reviews.0.revision_number', null)
                ->where('reviews.1.revision_number', 1)
                ->where('reviews.2.revision_number', 2)
                ->where('reviews.3.revision_number', 2));
    }

    public function test_return_requires_remarks(): void
    {
        $document = $this->submit();

        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => ''])->assertSessionHasErrors('remarks');
        $this->assertSame(Document::STATUS_PENDING_L1, $document->fresh()->status);

        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Fix section 2.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(Document::STATUS_RETURNED, $document->fresh()->status);
    }

    public function test_forward_endorse_and_approve_require_official_remarks(): void
    {
        foreach ([1 => 'forward', 2 => 'endorse', 3 => 'approve'] as $level => $action) {
            $document = $this->documentAtLevel($level);
            $data = ['action' => $action, 'l2_reviewer_id' => $this->l2->id];

            $this->act($this->reviewerAt($level), $document, [...$data, 'remarks' => ''])
                ->assertSessionHasErrors('remarks');
            $this->assertSame($level, $document->fresh()->current_review_level, "{$action} was blocked");

            $this->act($this->reviewerAt($level), $document, [...$data, 'remarks' => 'Good to go.'])
                ->assertSessionHasNoErrors();
            $this->assertSame('Good to go.', $this->reviewsOf($document)->get()->last()->official_remarks);
        }
    }

    public function test_resubmit_screen_shows_the_latest_return_remarks(): void
    {
        $document = $this->submit();
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Add the budget table.']);

        $this->actingAs($this->source)->get(route('documents.resubmit.edit', $document))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Documents/Resubmit')
                ->where('document.reference_number', $document->reference_number)
                ->where('lastReturn.reviewer', $this->l1->full_name)
                ->where('lastReturn.remarks', 'Add the budget table.'));
    }

    public function test_forward_requires_a_real_l2(): void
    {
        $document = $this->submit();

        $this->act($this->l1, $document, ['action' => 'forward'])->assertSessionHasErrors('l2_reviewer_id');
        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l3->id])
            ->assertSessionHasErrors('l2_reviewer_id');
        $this->assertSame(Document::STATUS_PENDING_L1, $document->fresh()->status);
    }

    public function test_actions_are_limited_to_the_review_level(): void
    {
        $document = $this->documentAtLevel(1);
        $this->act($this->l1, $document, ['action' => 'approve'])->assertSessionHasErrors('action');

        $document = $this->documentAtLevel(2);
        $this->act($this->l2, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id])
            ->assertSessionHasErrors('action');

        $document = $this->documentAtLevel(3);
        $this->act($this->l3, $document, ['action' => 'endorse'])->assertSessionHasErrors('action');
    }

    public function test_self_review_is_blocked(): void
    {
        // A submitter can't pick themself as reviewer.
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/abc/edit'],
            'first_reviewer_id' => $this->source->id,
        ])->assertSessionHasErrors(['first_reviewer_id' => 'Self-Review Restriction: you cannot select yourself as reviewer.']);

        // A reviewer can't review a document they submitted.
        $document = $this->submit();
        $document->update(['submitter_id' => $this->l1->id]);

        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id])
            ->assertSessionHas('error', "Self-Review Restriction: you can't review {$document->reference_number} because you submitted it.");
        $this->assertSame(Document::STATUS_PENDING_L1, $document->fresh()->status);
    }

    public function test_l1_and_l2_can_submit_but_the_l3_cannot(): void
    {
        $store = fn (User $submitter, ?User $reviewer) => $this->actingAs($submitter)->post(route('documents.store'), [
            'document_type' => 'Report',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $reviewer?->id,
        ]);

        // An L1 submits to a Section Head (L2), never to themself or another L1.
        $this->actingAs($this->l1)->get(route('documents.create'))->assertOk();
        $store($this->l1, $this->l1)->assertSessionHasErrors('first_reviewer_id');
        $store($this->l1, $this->l1b)->assertSessionHasErrors('first_reviewer_id');
        $store($this->l1, $this->l2)->assertSessionHasNoErrors();
        $bySofia = Document::latest('id')->firstOrFail();
        $this->assertSame($this->l1->id, $bySofia->submitter_id);
        $this->assertSame($this->l2->id, $this->holderId($bySofia));
        $this->assertSame(2, $bySofia->first_review_level);

        // An L2's document goes to the Division Chief (L3), who is its first reviewer.
        $store($this->l2, null)->assertSessionHasNoErrors();
        $byNairb = Document::latest('id')->firstOrFail();
        $this->assertSame($this->l3->id, $this->holderId($byNairb));
        $this->assertSame($this->l3->id, $byNairb->first_reviewer_id);

        // The L3 can't submit.
        $this->actingAs($this->l3)->get(route('documents.create'))
            ->assertRedirect(route('reviews.index'))
            ->assertSessionHas('error', 'Only a Document Source, Immediate Supervisor (L1) or Section Head (L2) can submit documents.');
        $store($this->l3, $this->l1)->assertSessionHas('error');
    }

    public function test_only_the_assigned_reviewer_can_act(): void
    {
        $document = $this->submit();

        $this->act($this->l1b, $document, ['action' => 'return', 'remarks' => 'x'])
            ->assertSessionHas('error', 'This document is no longer waiting for your review.');
        $this->act($this->source, $document, ['action' => 'return', 'remarks' => 'x'])
            ->assertSessionHas('error');
        $this->assertSame(Document::STATUS_PENDING_L1, $document->fresh()->status);
    }

    public function test_cannot_resubmit_a_document_that_is_not_returned(): void
    {
        $document = $this->submit();

        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/x/edit'],
            'change_note' => 'x',
        ])->assertSessionHas('error', "{$document->reference_number} can only be resubmitted after it is returned. Its status is Pending Level 1 Review.");

        $this->assertSame(1, $document->versions()->count());
    }

    public function test_resubmission_requires_a_change_note(): void
    {
        $document = $this->submit();
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Fix it.']);

        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/x/edit'],
        ])->assertSessionHasErrors('change_note');
    }

    public function test_upload_rules(): void
    {
        $post = fn (array $data) => $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Report',
            'first_reviewer_id' => $this->l1->id,
            ...$data,
        ]);

        $post(['source_type' => 'file', 'files' => [UploadedFile::fake()->create('report.pdf', 500, 'application/pdf')]])
            ->assertSessionHasNoErrors();
        $this->assertNotNull(Document::latest('id')->first()->currentVersion->attachments()->sole()->file_path);

        $post(['source_type' => 'file', 'files' => [UploadedFile::fake()->create('notes.txt', 5, 'text/plain')]])
            ->assertSessionHasErrors(['files.0' => 'notes.txt must be a PDF, DOCX or XLSX file.']);
        $post(['source_type' => 'file', 'files' => [UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')]])
            ->assertSessionHasErrors(['files.0' => 'big.pdf must be 10 MB or smaller.']);
    }

    public function test_only_google_docs_sheets_slides_and_drive_file_links_are_accepted(): void
    {
        $post = fn (string $link) => $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Report',
            'first_reviewer_id' => $this->l1->id,
            'source_type' => 'link',
            'links' => [$link],
        ]);

        foreach ([
            'https://example.com/doc',
            'https://docs.google.com/forms/d/xyz/viewform',
            'https://drive.google.com/drive/folders/xyz',
            'https://drive.google.com/open',
            'https://drive.google.com/open?id=',
            'https://drive.google.com/uc?id=xyz',
            'https://drive.google.com.example.com/file/d/xyz/view',
            'http://docs.google.com/document/d/xyz/edit',
        ] as $rejected) {
            $post($rejected)->assertSessionHasErrors(['links.0' => 'Use a Google Docs, Sheets, or Slides link, or a Google Drive link to a PDF, Word (DOCX), or Excel (XLSX) file.']);
        }

        foreach ([
            'https://docs.google.com/document/d/doc1/edit',
            'https://docs.google.com/spreadsheets/d/sheet1/edit#gid=0',
            'https://docs.google.com/presentation/d/slides1/edit',
            'https://drive.google.com/file/d/xyz/view',
            'https://drive.google.com/open?id=xyz2',
        ] as $accepted) {
            $post($accepted)->assertSessionHasNoErrors();
        }
        $this->assertSame(5, Document::count());
    }

    public function test_other_needs_its_type_typed_and_description_is_optional(): void
    {
        $post = fn (array $data) => $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $this->l1->id,
            ...$data,
        ]);

        $post(['document_type' => 'Other'])
            ->assertSessionHasErrors(['document_type_other' => 'Type what kind of document this is.']);

        $post([
            'document_type' => 'Other',
            'document_type_other' => 'Equipment Inventory',
            'description' => 'Laboratory equipment on hand.',
        ])->assertSessionHasNoErrors();
        $document = Document::latest('id')->firstOrFail();
        $this->assertSame('Laboratory equipment on hand.', $document->description);
        $this->assertSame('Equipment Inventory', $document->typeLabel());
        $this->assertSame('Equipment Inventory', $document->other_type_name);
        // The reference number still uses the fixed type.
        $this->assertStringStartsWith('OTHER-', $document->reference_number);

        // The typed type is only kept for "Other"; no description is fine.
        $post(['document_type' => 'Memo', 'document_type_other' => 'Ignored'])->assertSessionHasNoErrors();
        $document = Document::latest('id')->firstOrFail();
        $this->assertNull($document->other_type_name);
        $this->assertNull($document->description);
    }

    public function test_reference_numbers_count_up_per_type_from_the_counter(): void
    {
        $year = now('Asia/Manila')->year;

        $this->assertSame("MEMO-{$year}-00001", $this->submit()->reference_number);
        $this->assertSame("MEMO-{$year}-00002", $this->submit()->reference_number);
        $this->assertSame("POLICY-{$year}-00001", $this->submit(['document_type' => 'Policy Draft'])->reference_number);

        $memo = DocumentType::where('name', 'Memo')->firstOrFail();
        $this->assertSame(2, ReferenceCounter::where('document_type_id', $memo->id)->where('year', $year)->value('last_number'));
    }

    public function test_reference_numbers_never_come_from_existing_documents(): void
    {
        // The counter decides, even if documents look otherwise.
        $memo = DocumentType::where('name', 'Memo')->firstOrFail();
        ReferenceCounter::create(['document_type_id' => $memo->id, 'year' => now('Asia/Manila')->year, 'last_number' => 41]);

        $this->assertStringEndsWith('-00042', $this->submit()->reference_number);
    }

    public function test_tat_is_the_working_days_from_assignment_to_the_review_action(): void
    {
        // Submitted on Monday 5 October; working days are Monday to Thursday.
        $reviewedOn = [
            '2026-10-05' => 0, // the same day
            '2026-10-08' => 3, // Tue, Wed, Thu
            '2026-10-11' => 3, // Friday to Sunday don't count
            '2026-10-12' => 4, // Monday
            '2026-10-13' => 5,
        ];
        foreach ($reviewedOn as $date => $workingDays) {
            $this->travelTo(Carbon::parse('2026-10-05 10:00', 'Asia/Manila'));
            $document = $this->submit();

            $this->travelTo(Carbon::parse("{$date} 15:00", 'Asia/Manila'));
            $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id]);

            $review = $this->reviewsOf($document)->get()->last();
            $this->assertSame($workingDays, $review->assignment->tat_working_days, "TAT when reviewed on {$date}");
        }
    }

    public function test_only_people_involved_can_open_a_document(): void
    {
        $document = $this->submit();

        $this->actingAs($this->source)->get(route('documents.show', $document))->assertOk();
        $this->actingAs($this->l1)->get(route('documents.show', $document))->assertOk();
        $this->actingAs($this->l1b)->get(route('documents.show', $document))
            ->assertRedirect(route('reviews.index'))
            ->assertSessionHas('error');
    }

    public function test_bell_popover_lists_recent_notifications_and_unread_count(): void
    {
        $this->submit();
        $this->submit();

        $this->actingAs($this->l1)->getJson(route('notifications.recent'))
            ->assertOk()
            ->assertJsonPath('unread', 2)
            ->assertJsonCount(2, 'notifications');
        // Another account sees none of them.
        $this->actingAs($this->l1b)->getJson(route('notifications.recent'))
            ->assertOk()
            ->assertJsonPath('unread', 0)
            ->assertJsonCount(0, 'notifications');

        // Mark all as read returns to the page it was clicked on.
        $this->actingAs($this->l1)->from(route('reviews.index'))->post(route('notifications.read-all'))
            ->assertRedirect(route('reviews.index'));
        $this->actingAs($this->l1)->getJson(route('notifications.recent'))->assertJsonPath('unread', 0);
    }

    public function test_email_only_notifications_are_not_in_the_bell(): void
    {
        app(NotificationService::class)->notify($this->l1, Notification::TYPE_ACCOUNT_DISABLED, 'Your account was disabled.', null, Notification::CHANNEL_EMAIL_ONLY);

        $this->actingAs($this->l1)->getJson(route('notifications.recent'))
            ->assertJsonPath('unread', 0)
            ->assertJsonCount(0, 'notifications');
        $this->assertSame(Notification::EMAIL_PENDING, Notification::sole()->email_status);
    }

    public function test_notifications_can_be_read_only_by_their_owner(): void
    {
        $document = $this->submit();
        $notification = Notification::where('receiver_id', $this->l1->id)->firstOrFail();
        $this->assertSame(Notification::EMAIL_PENDING, $notification->email_status, 'a new assignment also goes by email');

        $this->actingAs($this->l1b)->post(route('notifications.read', $notification))->assertSessionHas('error');
        $this->assertNull($notification->fresh()->read_at);

        $this->actingAs($this->l1)->post(route('notifications.read', $notification))
            ->assertRedirect(route('documents.show', $document));
        $this->assertNotNull($notification->fresh()->read_at);
    }
}
