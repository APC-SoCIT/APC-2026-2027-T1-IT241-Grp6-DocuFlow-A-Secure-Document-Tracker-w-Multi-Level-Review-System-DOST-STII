<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * php artisan docuflow:overdue-reminders: once a day, on working days, for
 * reviews pending more than 5 working days.
 */
class OverdueRemindersTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    private User $l2;

    private User $l3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
        $this->l3 = User::where('email', 'l3@docuflow.test')->firstOrFail();
    }

    private function at(string $dateTime): void
    {
        $this->travelTo(Carbon::parse($dateTime, 'Asia/Manila'));
    }

    /** A Document Source's document, moved up to $level on Monday 5 October 2026. */
    private function waitingAtLevel(int $level): Document
    {
        $this->at('2026-10-05 09:00');
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();
        $document = Document::latest('id')->firstOrFail();

        if ($level >= 2) {
            $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id]);
        }
        if ($level >= 3) {
            $this->actingAs($this->l2)->post(route('reviews.store', $document), ['action' => 'endorse', 'remarks' => 'OK']);
        }

        return $document->fresh();
    }

    /** @return list<int> who got a reminder for the document */
    private function remindedFor(Document $document): array
    {
        return Notification::where('document_id', $document->id)
            ->where('message', 'like', '%is overdue for review%')
            ->orderBy('receiver_id')
            ->pluck('receiver_id')
            ->all();
    }

    private function ids(User ...$users): array
    {
        return collect($users)->pluck('id')->sort()->values()->all();
    }

    public function test_level_1_reminds_the_reviewer_and_the_submitter_once_a_day(): void
    {
        $document = $this->waitingAtLevel(1);

        // Tuesday 13 October: working day 5, not overdue yet.
        $this->at('2026-10-13 08:00');
        $this->artisan('docuflow:overdue-reminders')->expectsOutput('Sent 0 overdue reminders.')->assertSuccessful();

        // Wednesday 14 October: working day 6.
        $this->at('2026-10-14 08:00');
        $this->artisan('docuflow:overdue-reminders')->expectsOutput('Sent 2 overdue reminders.')->assertSuccessful();
        $this->assertSame($this->ids($this->l1, $this->source), $this->remindedFor($document));
        $this->assertSame(
            "{$document->reference_number} is overdue for review (6 working days).",
            Notification::where('receiver_id', $this->l1->id)->where('message', 'like', '%overdue%')->value('message'),
        );

        // Running it again the same day sends nothing new.
        $this->at('2026-10-14 16:00');
        $this->artisan('docuflow:overdue-reminders')->expectsOutput('Sent 0 overdue reminders.');
        $this->assertCount(2, $this->remindedFor($document));

        // The next working day, again.
        $this->at('2026-10-15 08:00');
        $this->artisan('docuflow:overdue-reminders')->expectsOutput('Sent 2 overdue reminders.');
        $this->assertCount(4, $this->remindedFor($document));
    }

    public function test_level_2_also_reminds_the_division_chief(): void
    {
        $document = $this->waitingAtLevel(2);

        $this->at('2026-10-14 08:00');
        $this->artisan('docuflow:overdue-reminders')->assertSuccessful();

        $this->assertSame($this->ids($this->l2, $this->source, $this->l3), $this->remindedFor($document));
    }

    public function test_level_3_reminds_the_division_chief_and_the_submitter(): void
    {
        $document = $this->waitingAtLevel(3);

        $this->at('2026-10-14 08:00');
        $this->artisan('docuflow:overdue-reminders')->assertSuccessful();

        $this->assertSame($this->ids($this->l3, $this->source), $this->remindedFor($document));
    }

    public function test_nothing_is_sent_on_a_day_that_is_not_a_working_day(): void
    {
        $document = $this->waitingAtLevel(1);

        $this->at('2026-10-16 08:00'); // a Friday
        $this->artisan('docuflow:overdue-reminders')->expectsOutput('Sent 0 overdue reminders.');
        $this->at('2026-11-02 08:00'); // All Souls' Day (Monday)
        $this->artisan('docuflow:overdue-reminders')->expectsOutput('Sent 0 overdue reminders.');

        $this->assertSame([], $this->remindedFor($document));
    }

    public function test_documents_no_longer_pending_get_no_reminder(): void
    {
        $document = $this->waitingAtLevel(1);
        $this->at('2026-10-14 07:00');
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'return', 'remarks' => 'Fix it.']);

        $this->at('2026-10-14 08:00');
        $this->artisan('docuflow:overdue-reminders')->expectsOutput('Sent 0 overdue reminders.');
    }

    public function test_it_runs_every_morning_at_8_in_manila(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'docuflow:overdue-reminders'));

        $this->assertNotNull($event);
        $this->assertSame('0 8 * * *', $event->expression);
        $this->assertSame('Asia/Manila', $event->timezone);
    }
}
