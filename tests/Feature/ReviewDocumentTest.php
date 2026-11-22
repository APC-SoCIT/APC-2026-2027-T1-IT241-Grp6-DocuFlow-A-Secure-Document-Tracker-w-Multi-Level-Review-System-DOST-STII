<?php

namespace Tests\Feature;

use App\Exceptions\ActionBlocked;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\User;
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
        return Notification::where('user_id', $user->id)->where('document_id', $document->id)->orderBy('id')->pluck('message')->all();
    }

    public function test_an_l2_return_tells_the_submitter_and_the_l1_and_resubmission_goes_to_level_1(): void
    {
        $document = $this->submit();
        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id])->assertSessionHasNoErrors();
        $this->act($this->l2, $document, ['action' => 'return', 'remarks' => 'Add the annex.'])->assertSessionHasNoErrors();

        $ref = $document->reference_number;
        $this->assertContains("{$this->l2->name} returned {$ref} at Level 2: Add the annex.", $this->messagesFor($this->source, $document));
        $this->assertContains("{$ref} was returned by {$this->l2->name}: Add the annex.", $this->messagesFor($this->l1, $document));
        $this->assertSame(1, AuditLog::where('action', AuditLog::REVIEW_RETURN)->count());

        $this->actingAs($this->source)->post(route('documents.resubmit', $document), [
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'change_note' => 'Added the annex.',
        ])->assertSessionHasNoErrors();
        $document->refresh();
        $this->assertSame(Document::STATUS_PENDING_L1, $document->status);
        $this->assertSame($this->l1->id, $document->assigned_reviewer_id);

        // A return at Level 1 of the new revision tells nobody else: only the L1 handled it.
        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => 'Still missing page 2.']);
        $this->assertCount(0, Notification::where('user_id', $this->l2->id)->where('message', 'like', '%was returned by%')->get(),
            'the L2 is not told about the return of a revision they never saw');
    }

    public function test_an_l3_return_tells_both_reviewers_who_passed_it_on(): void
    {
        $document = $this->submit();
        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2b->id]);
        $this->act($this->l2b, $document, ['action' => 'endorse']);
        $this->act($this->l3, $document, ['action' => 'return', 'remarks' => 'Wrong year.']);

        $note = "{$document->reference_number} was returned by {$this->l3->name}: Wrong year.";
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

        $this->assertSame(1, $document->reviews()->count());
        $this->assertSame(Document::STATUS_PENDING_L2, $document->fresh()->status);
    }

    public function test_with_no_active_l2_forward_is_disabled_and_return_still_works(): void
    {
        $document = $this->submit();
        User::where('role', User::ROLE_L2)->update(['is_active' => false]);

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
        $this->l3->forceFill(['is_active' => false])->save();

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
                ->where('review.submitterName', $this->source->name)
                ->where('review.unavailable', null)
                ->where('review.l2Reviewers', [
                    ['id' => $this->l2b->id, 'name' => $this->l2b->name, 'email' => $this->l2b->email],
                    ['id' => $this->l2->id, 'name' => $this->l2->name, 'email' => $this->l2->email],
                ]));

        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id]);
        $this->actingAs($this->l2)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('review.l3Reviewer', ['id' => $this->l3->id, 'name' => $this->l3->name, 'email' => $this->l3->email]));
    }

    public function test_forward_and_endorse_notify_the_next_reviewer_and_the_submitter(): void
    {
        $document = $this->submit();
        $ref = $document->reference_number;

        $this->act($this->l1, $document, ['action' => 'forward', 'l2_reviewer_id' => $this->l2->id]);
        $this->assertContains("{$this->l1->name} forwarded {$ref} to you for Level 2 review.", $this->messagesFor($this->l2, $document));
        // A link document: remind the submitter to share it with the new reviewer.
        $this->assertContains(
            "{$this->l1->name} forwarded {$ref} to {$this->l2->name} for Level 2 review. Please give {$this->l2->name} Commenter access to the Google Workspace file.",
            $this->messagesFor($this->source, $document),
        );

        $this->act($this->l2, $document, ['action' => 'endorse']);
        $this->assertContains("{$this->l2->name} endorsed {$ref} to you for Level 3 review.", $this->messagesFor($this->l3, $document));

        $this->act($this->l3, $document, ['action' => 'approve']);
        $this->assertContains("{$this->l3->name} approved {$ref}. Review is complete.", $this->messagesFor($this->source, $document));

        // Each action is in the audit log.
        $this->assertSame(
            [AuditLog::REVIEW_FORWARD, AuditLog::REVIEW_ENDORSE, AuditLog::REVIEW_APPROVE],
            AuditLog::where('document_id', $document->id)->where('action', 'like', 'review_%')->orderBy('id')->pluck('action')->all(),
        );
        $this->assertSame(
            ['review_level' => 1, 'next_reviewer_id' => $this->l2->id],
            AuditLog::where('action', AuditLog::REVIEW_FORWARD)->sole()->details,
        );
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
            "{$this->l1->name} forwarded {$document->reference_number} to {$this->l2->name} for Level 2 review.",
            $this->messagesFor($this->source, $document),
        );
    }

    public function test_long_remarks_are_shortened_in_the_notification(): void
    {
        $document = $this->submit();
        $remarks = str_repeat('Please fix this. ', 200);

        $this->act($this->l1, $document, ['action' => 'return', 'remarks' => $remarks])->assertSessionHasNoErrors();

        $message = Notification::where('user_id', $this->source->id)->where('message', 'like', '%returned%')->sole()->message;
        $this->assertLessThanOrEqual(255, mb_strlen($message));
        $this->assertStringEndsWith('...', $message);
        $this->assertSame(rtrim($remarks), $document->reviews()->sole()->remarks, 'the full remarks are kept on the review');
    }
}
