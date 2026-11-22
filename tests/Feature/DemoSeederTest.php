<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\Notification;
use App\Models\Review;
use App\Models\User;
use App\Services\TatService;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_data_covers_every_stage_with_valid_files(): void
    {
        Storage::fake();
        // A fixed Thursday, so the working-day TATs are the same every day.
        $this->travelTo(Carbon::parse('2026-11-19 10:00', 'Asia/Manila'));

        $this->seed(DemoSeeder::class);

        $this->assertSame([
            'approved_complete' => 2,
            'pending_l1_review' => 3,
            'pending_l2_review' => 3,
            'pending_l3_review' => 2,
            'returned_to_source' => 2,
        ], Document::query()->orderBy('status')->get()->countBy('status')->all());

        // The two approved documents, with these TATs (working days, Monday
        // to Thursday) per review. Nov 2 is a holiday and Nov 12 a work suspension.
        $this->assertEqualsCanonicalizing(
            [[0, 3, 3], [1, 3, 1]],
            Document::where('status', Document::STATUS_APPROVED)->get()
                ->map(fn ($d) => $d->reviews()->orderBy('id')->pluck('tat_days')->all())->all(),
        );

        // Every L1 and L2 has completed reviews.
        foreach (User::whereIn('role', [User::ROLE_L1, User::ROLE_L2])->get() as $reviewer) {
            $this->assertTrue(
                Review::where('reviewer_id', $reviewer->id)->exists(),
                "{$reviewer->name} has completed reviews",
            );
        }

        // Overdue documents (pending with one reviewer for more than 5 working days).
        $tat = app(TatService::class);
        $this->assertSame(2, Document::all()->filter(fn ($d) => $tat->isOverdue($d))->count());

        // New and Ongoing both appear; L1 and L2 submitters are included.
        $this->assertSame(3, Document::where('review_state', Document::REVIEW_STATE_ONGOING)->count());
        $this->assertGreaterThan(0, Document::where('review_state', Document::REVIEW_STATE_NEW)->count());
        $this->assertEqualsCanonicalizing(
            ['document_source', 'l1', 'l2'],
            Document::with('submitter')->get()->pluck('submitter.role')->unique()->values()->all(),
        );

        // One document was resubmitted once (revision 1), back with its original L1.
        // The others were never resubmitted, so they have no revisions.
        $this->assertSame(1, DocumentRevision::count());
        $resubmitted = Document::has('revisions')->firstOrFail();
        $this->assertSame(1, $resubmitted->revisions()->value('revision_number'));
        $this->assertSame('pending_l1_review', $resubmitted->status);
        $this->assertTrue($resubmitted->submitted_at->lt($resubmitted->revisions()->where('revision_number', 1)->value('created_at')));
        $this->assertSame(0, Document::whereNull('submitted_at')->count());
        $this->assertSame(
            $resubmitted->reviews()->where('review_level', 1)->value('reviewer_id'),
            $resubmitted->assigned_reviewer_id,
        );

        // Every submission (original and revision) has one stored, well-formed
        // file, with its size and hash.
        $this->assertSame(0, Document::doesntHave('attachments')->count());
        $this->assertSame(0, DocumentRevision::doesntHave('attachments')->count());
        foreach (Attachment::all() as $attachment) {
            Storage::assertExists($attachment->file_path);
            $bytes = Storage::get($attachment->file_path);
            $extension = $attachment->extension();
            $this->assertSame(strlen($bytes), $attachment->file_size);
            $this->assertSame(hash('sha256', $bytes), $attachment->hash);
            $document = $attachment->document;

            if ($extension === 'pdf') {
                $this->assertStringStartsWith('%PDF-', $bytes);
            } else {
                $tmp = tempnam(sys_get_temp_dir(), 'zip');
                file_put_contents($tmp, $bytes);
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($tmp) === true, "{$document->reference_number} is a valid zip");
                $this->assertNotFalse($zip->locateName($extension === 'docx' ? 'word/document.xml' : 'xl/worksheets/sheet1.xml'));
                $zip->close();
                unlink($tmp);
            }
        }

        // Whoever has to act next on each document has an unread notification for it.
        foreach (Document::all() as $document) {
            $nextPerson = $document->assigned_reviewer_id ?? $document->submitted_by;
            $this->assertTrue(
                Notification::where('document_id', $document->id)->where('user_id', $nextPerson)->where('is_read', false)->exists(),
                "{$document->reference_number} has an unread notification for whoever acts next",
            );
        }
        $this->assertSame(12, Notification::where('is_read', false)->count());

        // Running it again starts clean instead of piling up.
        $this->seed(DemoSeeder::class);
        $this->assertSame(12, Document::count());
    }
}
