<?php

namespace Tests\Feature;

use App\Mail\NotificationMail;
use App\Models\Document;
use App\Models\Notification;
use App\Models\User;
use App\Services\NotificationService;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Emailing notifications, with the mail server faked: nothing is really sent.
 */
class EmailTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $source;

    private User $l1;

    private User $l1b;

    private User $l2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        config(['docuflow.send_emails' => true]);
        $this->withoutDefer();
        Mail::fake();

        // Addresses that can receive mail, except the second Immediate Supervisor's.
        foreach (['superadmin' => 'admin', 'source' => 'source', 'l1' => 'l1', 'l2' => 'l2'] as $name => $property) {
            $this->{$property} = User::where('email', "{$name}@docuflow.test")->firstOrFail();
            $this->{$property}->update(['email' => "{$name}@example.com"]);
        }
        $this->l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();
    }

    private function submit(?User $reviewer = null): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => ($reviewer ?? $this->l1)->id,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Document::latest('id')->firstOrFail();
    }

    private function notify(string $type = Notification::TYPE_NEW_ASSIGNMENT, string $message = 'A message.', ?Document $document = null, string $channel = Notification::CHANNEL_BOTH): Notification
    {
        return app(NotificationService::class)->notify($this->l1, $type, $message, $document, $channel)->fresh();
    }

    private function statusOf(User $receiver, string $type = Notification::TYPE_NEW_ASSIGNMENT): string
    {
        return Notification::where('receiver_id', $receiver->id)->where('type', $type)->sole()->email_status;
    }

    public function test_submitting_emails_the_first_reviewer(): void
    {
        $document = $this->submit();

        Mail::assertSentCount(1);
        Mail::assertSent(NotificationMail::class, fn (NotificationMail $mail) => $mail->hasTo('l1@example.com')
            && $mail->hasSubject("DocuFlow: New document for your review – {$document->reference_number}"));
        $this->assertSame(Notification::EMAIL_SENT, $this->statusOf($this->l1));
    }

    public function test_the_email_waits_until_the_response_was_sent(): void
    {
        $this->withDefer();
        $this->app->forgetInstance(NotificationService::class);

        app(NotificationService::class)->notify($this->l1, Notification::TYPE_NEW_ASSIGNMENT, 'A message.', channel: Notification::CHANNEL_BOTH);
        Mail::assertNothingSent();

        app('Illuminate\Support\Defer\DeferredCallbackCollection')->invoke();
        Mail::assertSentCount(1);
    }

    public function test_returning_a_document_emails_the_submitter_the_remarks(): void
    {
        $document = $this->submit();
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'return', 'remarks' => 'Please fix page 2.'])->assertSessionHasNoErrors();

        Mail::assertSent(NotificationMail::class, function (NotificationMail $mail) use ($document) {
            if (! $mail->hasTo('source@example.com')) {
                return false;
            }
            $mail->assertHasSubject("DocuFlow: {$document->reference_number} was returned to you");
            $mail->assertSeeInOrderInHtml(["Hi {$this->source->full_name},", 'Please fix page 2.', 'Open in DocuFlow', 'This is an automatic message from DocuFlow, DOST-STII.']);
            $mail->assertSeeInHtml(route('documents.show', $document), false);
            $mail->assertSeeInText(route('documents.show', $document));
            $mail->assertDontSeeInHtml('docs.google.com');
            $this->assertSame([], $mail->attachments);

            return true;
        });
        $this->assertSame(Notification::EMAIL_SENT, $this->statusOf($this->source, Notification::TYPE_RETURNED));
    }

    public function test_every_type_has_its_subject_and_button(): void
    {
        $document = $this->submit();
        $ref = $document->reference_number;
        $page = route('documents.show', $document);
        $cases = [
            [Notification::TYPE_NEW_ASSIGNMENT, $document, "DocuFlow: New document for your review – {$ref}", $page],
            [Notification::TYPE_NEW_ASSIGNMENT, null, 'DocuFlow: New document for your review', route('login')],
            [Notification::TYPE_RETURNED, $document, "DocuFlow: {$ref} was returned to you", $page],
            [Notification::TYPE_RETURNED_BY_SYSTEM, $document, "DocuFlow: {$ref} was returned by the system", $page],
            [Notification::TYPE_OVERDUE, $document, "DocuFlow: {$ref} is overdue for review", $page],
            [Notification::TYPE_ACCOUNT_DISABLED, null, 'DocuFlow: Your account was disabled', null],
            [Notification::TYPE_ACCOUNT_REACTIVATED, null, 'DocuFlow: Your account was reactivated', route('login')],
        ];

        foreach ($cases as [$type, $about, $subject, $url]) {
            $mail = new NotificationMail($this->notify($type, 'A message.', $about));
            $mail->assertHasSubject($subject);
            if ($url) {
                $mail->assertSeeInHtml('href="'.$url.'"', false);
                $mail->assertSeeInText("Open in DocuFlow: {$url}");
            } else {
                $mail->assertDontSeeInHtml('Open in DocuFlow');
                $mail->assertDontSeeInText('Open in DocuFlow');
            }
        }
    }

    public function test_remarks_are_shown_as_typed(): void
    {
        $mail = new NotificationMail($this->notify(message: "First <b>line</b> & more\r\n\r\n[click me](https://example.com/x) **bold**\r\n# Not a title"));

        $mail->assertSeeInHtml('First &lt;b&gt;line&lt;/b&gt; &amp; more', false);
        $mail->assertSeeInHtml('[click me](https://example.com/x) **bold**', false);
        $mail->assertDontSeeInHtml('href="https://example.com/x"', false);
        $mail->assertDontSeeInHtml('<h1', false);
        $mail->assertSeeInText('First <b>line</b> & more');
    }

    public function test_a_disabled_account_is_emailed_but_not_shown_in_the_bell(): void
    {
        $this->actingAs($this->admin)->post(route('users.disable', $this->l1), ['reason' => 'Resigned'])->assertSessionHasNoErrors();

        Mail::assertSent(NotificationMail::class, fn (NotificationMail $mail) => $mail->hasTo('l1@example.com') && $mail->hasSubject('DocuFlow: Your account was disabled'));
        $this->assertSame(Notification::EMAIL_SENT, $this->statusOf($this->l1, Notification::TYPE_ACCOUNT_DISABLED));
        $this->assertSame(0, $this->l1->notifications()->shownInSystem()->count());
    }

    public function test_a_mail_error_never_stops_the_action(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('the server rejected l1@example.com', 535));
        Log::spy();

        $document = $this->submit();

        $this->assertSame(Document::STATUS_PENDING_L1, $document->status);
        $notification = Notification::where('receiver_id', $this->l1->id)->shownInSystem()->sole();
        $this->assertSame(Notification::EMAIL_FAILED, $notification->email_status);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, "Notification {$notification->id} ")
            && str_contains($message, '(535)') && ! str_contains($message, '@'));
    }

    public function test_nothing_is_emailed_when_the_action_is_not_saved(): void
    {
        try {
            DB::transaction(function () {
                $this->notify();
                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
        }

        Mail::assertNothingSent();
        $this->assertSame(0, Notification::count());
    }

    public function test_demo_addresses_and_a_turned_off_mailer_stay_pending(): void
    {
        $this->submit($this->l1b);
        $this->assertSame(Notification::EMAIL_PENDING, $this->statusOf($this->l1b));

        config(['docuflow.send_emails' => false]);
        $this->assertSame(Notification::EMAIL_PENDING, $this->notify()->email_status);

        config(['docuflow.send_emails' => true, 'mail.default' => 'log']);
        $this->assertSame(Notification::EMAIL_PENDING, $this->notify()->email_status);

        Mail::assertNothingSent();
    }

    public function test_in_system_only_notifications_are_never_emailed(): void
    {
        $types = [Notification::TYPE_PROGRESS, Notification::TYPE_APPROVED, Notification::TYPE_RETURN_NOTICE, Notification::TYPE_CHANGES_COMPLETED, Notification::TYPE_MOVED, Notification::TYPE_ROLE_CHANGED];
        foreach ($types as $type) {
            $this->assertSame(Notification::EMAIL_NOT_NEEDED, $this->notify($type, channel: Notification::CHANNEL_IN_SYSTEM_ONLY)->email_status);
        }

        $this->artisan('docuflow:send-pending-emails --force')->expectsOutput('0 emails to send.')->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_overdue_reminders_are_emailed(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 09:00', 'Asia/Manila'));
        $document = $this->submit();
        $this->travelTo(Carbon::parse('2026-10-14 08:00', 'Asia/Manila'));

        $this->artisan('docuflow:overdue-reminders')->assertSuccessful();

        foreach (['l1@example.com', 'source@example.com'] as $email) {
            Mail::assertSent(NotificationMail::class, fn (NotificationMail $mail) => $mail->hasTo($email) && $mail->hasSubject("DocuFlow: {$document->reference_number} is overdue for review"));
        }
    }

    public function test_seeding_never_sends_emails(): void
    {
        Storage::fake();
        foreach (['source', 'l1', 'l2', 'l3'] as $key) {
            config(["docuflow.{$key}_email" => "seeded-{$key}@example.com"]);
        }

        $this->seed(DemoSeeder::class);

        Mail::assertNothingSent();
        $this->assertGreaterThan(0, Notification::where('email_status', Notification::EMAIL_PENDING)->count());
        $this->assertSame(0, Notification::whereIn('email_status', [Notification::EMAIL_SENT, Notification::EMAIL_FAILED])->count());
    }

    public function test_the_command_sends_pending_and_failed_emails_of_the_last_7_days(): void
    {
        config(['docuflow.send_emails' => false]);
        $this->travel(-8)->days();
        $old = $this->notify();
        $this->travelBack();
        $pending = $this->notify();
        $failed = $this->notify();
        $failed->update(['email_status' => Notification::EMAIL_FAILED]);
        $demo = app(NotificationService::class)->notify($this->l1b, Notification::TYPE_NEW_ASSIGNMENT, 'A message.', channel: Notification::CHANNEL_BOTH);
        $statuses = fn () => array_map(fn (Notification $n) => $n->fresh()->email_status, [$old, $pending, $failed, $demo]);

        $this->artisan('docuflow:send-pending-emails')->assertFailed();

        config(['docuflow.send_emails' => true]);
        $this->artisan('docuflow:send-pending-emails')->expectsOutput('2 emails to send.')->expectsConfirmation('Send now?', 'no')->assertSuccessful();
        Mail::assertNothingSent();

        $this->artisan('docuflow:send-pending-emails')->expectsConfirmation('Send now?', 'yes')->expectsOutput('Sent 2, failed 0.')->assertSuccessful();
        Mail::assertSentCount(2);
        $this->assertSame([Notification::EMAIL_PENDING, Notification::EMAIL_SENT, Notification::EMAIL_SENT, Notification::EMAIL_PENDING], $statuses());

        $this->artisan('docuflow:send-pending-emails --force')->expectsOutput('0 emails to send.');
        Mail::assertSentCount(2);
    }
}
