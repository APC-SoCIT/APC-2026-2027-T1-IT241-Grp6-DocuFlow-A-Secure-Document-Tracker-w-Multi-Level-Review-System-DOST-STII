<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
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

/**
 * The demo data shows every case of the review flow.
 */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    private function ref(string $fileName): Document
    {
        return Attachment::where('file_name', $fileName)->orderBy('id')->firstOrFail()->document;
    }

    public function test_demo_data_covers_every_case(): void
    {
        Storage::fake();
        // A fixed Thursday, so the working-day TATs are the same every time.
        $this->travelTo(Carbon::parse('2026-11-19 10:00', 'Asia/Manila'));

        $this->seed(DemoSeeder::class);

        $this->assertEquals(Carbon::parse('2026-11-19 10:00', 'Asia/Manila'), now(), 'the clock is put back');

        // A Document Source's document at every status.
        $bySource = Document::where('submitted_by', User::where('email', 'source@docuflow.test')->value('id'));
        $this->assertEqualsCanonicalizing(
            array_keys(Document::STATUS_LABELS),
            $bySource->distinct()->pluck('status')->all(),
        );
        $this->assertSame([
            'approved_complete' => 2,
            'cancelled_by_source' => 1,
            'pending_l1_review' => 4,
            'pending_l2_review' => 3,
            'pending_l3_review' => 3,
            'returned_to_source' => 1,
        ], Document::orderBy('status')->get()->countBy('status')->all());

        // An L1's own document starts at Level 2, an L2's at Level 3.
        $byL1 = Document::whereHas('submitter', fn ($q) => $q->where('role', User::ROLE_L1))->sole();
        $this->assertSame([2, 2], [$byL1->first_review_level, $byL1->current_review_level]);
        $byL2 = Document::whereHas('submitter', fn ($q) => $q->where('role', User::ROLE_L2))->sole();
        $this->assertSame([3, Document::STATUS_PENDING_L3], [$byL2->first_review_level, $byL2->status]);

        // Returned at Level 2, resubmitted, back at Level 1 with the same L1.
        $resubmitted = Document::has('revisions')->sole();
        $this->assertSame(Document::STATUS_PENDING_L1, $resubmitted->status);
        $this->assertSame($resubmitted->first_reviewer_id, $resubmitted->assigned_reviewer_id);
        $this->assertTrue($resubmitted->reviews()->where('review_level', 2)->where('action', Review::ACTION_RETURN)->exists());

        // An overdue document at each level.
        $tat = app(TatService::class);
        $overdue = Document::all()->filter(fn (Document $d) => $tat->isOverdue($d));
        $this->assertEqualsCanonicalizing([1, 2, 3], $overdue->pluck('current_review_level')->all());

        // Several PDFs; several links with changes marked completed.
        $severalPdfs = Document::withCount('attachments')->get()->firstWhere('attachments_count', 3);
        $this->assertSame(['pdf'], $severalPdfs->attachments->map->extension()->unique()->values()->all());
        $withLinks = Document::whereHas('attachments', fn ($q) => $q->where('kind', Attachment::KIND_LINK))->sole();
        $this->assertSame(2, $withLinks->attachments()->count());
        $this->assertSame(
            ['note' => 'Updated the figures in the summary sheet.'],
            AuditLog::where('action', AuditLog::CHANGES_MARKED_COMPLETED)->where('document_id', $withLinks->id)->sole()->details,
        );

        // A duplicate warning, against the first approved report.
        $original = $this->ref('Annual Research Output Report 2025.pdf');
        $this->assertSame(
            "Possible duplicate of {$original->reference_number}",
            Document::whereNotNull('duplicate_warning')->sole()->duplicate_warning,
        );

        // The cancellation keeps its reason.
        $cancelled = Document::where('status', Document::STATUS_CANCELLED)->sole();
        $this->assertSame('Wrong file attached', AuditLog::where('action', AuditLog::SUBMISSION_CANCELLED)->sole()->details['reason']);
        $this->assertNull($cancelled->assigned_reviewer_id);

        // New and Ongoing both appear; every L1 and L2 has reviewed something.
        $this->assertGreaterThan(0, Document::where('review_state', Document::REVIEW_STATE_NEW)->count());
        $this->assertGreaterThan(0, Document::where('review_state', Document::REVIEW_STATE_ONGOING)->count());
        foreach (User::whereIn('role', [User::ROLE_L1, User::ROLE_L2])->get() as $reviewer) {
            $this->assertTrue(Review::where('reviewer_id', $reviewer->id)->exists(), "{$reviewer->name} has reviews");
        }

        // TATs are working days (Monday to Thursday). The first approved report:
        // submitted Tue Oct 20; forwarded Thu Oct 22 (Wed, Thu = 2); endorsed
        // Sat Oct 24 (Fri, Sat = 0); approved Wed Oct 28 (Mon, Tue, Wed = 3).
        $this->assertSame([2, 0, 3], $original->reviews()->orderBy('id')->pluck('tat_days')->all());

        // Every file is stored, well formed, with its size and hash.
        foreach (Attachment::where('kind', Attachment::KIND_FILE)->get() as $attachment) {
            $bytes = Storage::get($attachment->file_path);
            $this->assertSame(strlen($bytes), $attachment->file_size);
            $this->assertSame(hash('sha256', $bytes), $attachment->hash);

            if ($attachment->extension() === 'pdf') {
                $this->assertStringStartsWith('%PDF-', $bytes);
            } else {
                $tmp = tempnam(sys_get_temp_dir(), 'zip');
                file_put_contents($tmp, $bytes);
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($tmp) === true, "{$attachment->file_name} is a valid zip");
                $this->assertNotFalse($zip->locateName($attachment->extension() === 'docx' ? 'word/document.xml' : 'xl/worksheets/sheet1.xml'));
                $zip->close();
                unlink($tmp);
            }
        }

        // Whoever acts next has an unread notification (nobody is told of a cancellation).
        foreach (Document::where('status', '!=', Document::STATUS_CANCELLED)->get() as $document) {
            $nextPerson = $document->assigned_reviewer_id ?? $document->submitted_by;
            $this->assertTrue(
                Notification::where('document_id', $document->id)->where('user_id', $nextPerson)->where('is_read', false)->exists(),
                "{$document->reference_number} has an unread notification for whoever acts next",
            );
        }

        // Running it again starts clean instead of piling up.
        $this->seed(DemoSeeder::class);
        $this->assertSame(14, Document::count());
        $this->assertSame(1, AuditLog::where('action', AuditLog::SUBMISSION_CANCELLED)->count());
    }
}
