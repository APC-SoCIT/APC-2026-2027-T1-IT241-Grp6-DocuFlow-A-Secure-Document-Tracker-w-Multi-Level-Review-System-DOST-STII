<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Notification;
use App\Models\ReferenceCounter;
use App\Models\Review;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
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

    private function documentWithFile(string $fileName): Document
    {
        return Attachment::where('file_name', $fileName)->orderBy('id')->firstOrFail()->version->document;
    }

    public function test_demo_data_covers_every_case(): void
    {
        Storage::fake();
        // A fixed Thursday, so the working-day TATs are the same every time.
        $this->travelTo(Carbon::parse('2026-11-19 10:00', 'Asia/Manila'));

        $this->seed(DemoSeeder::class);

        $this->assertEquals(Carbon::parse('2026-11-19 10:00', 'Asia/Manila'), now(), 'the clock is put back');

        // A Document Source's document at every status.
        $source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->assertEqualsCanonicalizing(Document::STATUSES, Document::where('submitter_id', $source->id)->distinct()->pluck('status')->all());
        $this->assertSame([
            'Approved - Complete' => 2,
            'Cancelled by Source' => 1,
            'Pending Level 1 Review' => 5,
            'Pending Level 2 Review' => 3,
            'Pending Level 3 Review' => 3,
            'Returned to Source' => 1,
        ], Document::orderBy('status')->get()->countBy('status')->all());

        // An L1's own document starts at Level 2, an L2's at Level 3.
        $byL1 = Document::whereHas('submitter', fn ($q) => $q->withRole(Role::IMMEDIATE_SUPERVISOR))->sole();
        $this->assertSame([2, 2], [$byL1->first_review_level, $byL1->current_review_level]);
        $byL2 = Document::whereHas('submitter', fn ($q) => $q->withRole(Role::SECTION_HEAD))->sole();
        $this->assertSame([3, Document::STATUS_PENDING_L3], [$byL2->first_review_level, $byL2->status]);

        // Returned at Level 2, resubmitted (version 2), back at Level 1 with the same L1.
        $resubmitted = Document::whereHas('versions', fn ($q) => $q->where('version_number', 2))->sole();
        $this->assertSame(Document::STATUS_PENDING_L1, $resubmitted->status);
        $this->assertSame(1, $resubmitted->revision_count);
        $this->assertSame($resubmitted->first_reviewer_id, $resubmitted->assigned_reviewer?->id);
        $this->assertTrue($this->reviewsOf($resubmitted)->where('decision', Review::DECISION_RETURNED)
            ->whereHas('assignment', fn ($q) => $q->where('review_level', 2))->exists());

        // Cancelled, then corrected as a Report: version 1 attempt 2 and a new
        // reference number; the given-up Memo number is never reused.
        $corrected = Document::whereHas('versions', fn ($q) => $q->where('attempt_number', 2))->sole();
        $this->assertStringStartsWith('REPORT-', $corrected->reference_number);
        $this->assertSame([1, 2], [$corrected->currentVersion->version_number, $corrected->currentVersion->attempt_number]);
        $this->assertNotNull($corrected->versions()->where('attempt_number', 1)->value('replaced_at'));
        $changed = AuditLog::where('action', AuditLog::REFERENCE_NUMBER_CHANGED)->sole();
        $this->assertStringStartsWith('MEMO-', $changed->old_values['reference_number']);
        $this->assertSame(0, Document::where('reference_number', $changed->old_values['reference_number'])->count());

        // The counters say how many numbers each type gave out this year.
        $this->assertSame(
            ['FINANCIAL' => 2, 'MEMO' => 4, 'OTHER' => 1, 'POLICY' => 2, 'PROPOSAL' => 2, 'REPORT' => 5],
            ReferenceCounter::with('documentType')->get()->mapWithKeys(fn ($c) => [$c->documentType->reference_code => $c->last_number])->sortKeys()->all(),
        );

        // An overdue document at each level, marked by the daily check.
        $overdue = Document::where('is_overdue', true)->get();
        $this->assertEqualsCanonicalizing([1, 2, 3], $overdue->pluck('current_review_level')->all());

        // Several PDFs; several links with changes marked completed.
        $versions = DocumentVersion::withCount('attachments')->get();
        $severalPdfs = $versions->firstWhere('attachments_count', 3);
        $this->assertSame(['pdf'], $severalPdfs->attachments->map->extension()->unique()->values()->all());
        $withLinks = Document::whereHas('versions.attachments', fn ($q) => $q->where('kind', Attachment::KIND_LINK))->sole();
        $this->assertSame(2, $withLinks->currentVersion->attachments()->count());
        $this->assertSame(
            'Updated the figures in the summary sheet.',
            AuditLog::where('action', AuditLog::CHANGES_MARKED_COMPLETED)->where('document_id', $withLinks->id)->sole()->details,
        );

        // A duplicate warning, against the first approved report.
        $original = $this->documentWithFile('Annual Research Output Report 2025.pdf');
        $duplicates = Document::all()->filter(fn (Document $d) => $d->duplicate_warning !== null);
        $this->assertSame(["Possible duplicate of {$original->reference_number}"], $duplicates->pluck('duplicate_warning')->values()->all());

        // The cancellation keeps its reason.
        $cancelled = Document::where('status', Document::STATUS_CANCELLED)->sole();
        $this->assertSame('Wrong file attached', AuditLog::where('action', AuditLog::SUBMISSION_CANCELLED)->where('document_id', $cancelled->id)->sole()->details);
        $this->assertNull($cancelled->assigned_reviewer);

        // New and Ongoing both appear; every L1 and L2 has reviewed something.
        $open = ReviewAssignment::whereNull('ended_at')->get();
        $this->assertTrue($open->contains(fn ($a) => $a->reviewState() === ReviewAssignment::STATE_NEW));
        $this->assertTrue($open->contains(fn ($a) => $a->reviewState() === ReviewAssignment::STATE_ONGOING));
        foreach (User::whereHas('role', fn ($q) => $q->whereIn('name', [Role::IMMEDIATE_SUPERVISOR, Role::SECTION_HEAD]))->get() as $reviewer) {
            $this->assertTrue(ReviewAssignment::where('reviewer_id', $reviewer->id)->has('review')->exists(), "{$reviewer->full_name} has reviews");
        }

        // TATs are working days (Monday to Thursday). The first approved report:
        // submitted Tue Oct 20; forwarded Thu Oct 22 (Wed, Thu = 2); endorsed
        // Sat Oct 24 (Fri, Sat = 0); approved Wed Oct 28 (Mon, Tue, Wed = 3).
        $this->assertSame([2, 0, 3], $this->reviewsOf($original)->with('assignment')->get()->map(fn (Review $r) => $r->assignment->tat_working_days)->all());

        // Every file is stored, well formed, with its type, size and hash.
        foreach (Attachment::where('kind', Attachment::KIND_FILE)->get() as $attachment) {
            $bytes = Storage::get($attachment->file_path);
            $this->assertSame(strlen($bytes), $attachment->size_bytes);
            $this->assertSame(hash('sha256', $bytes), $attachment->content_hash);
            $this->assertNotNull($attachment->mime_type);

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
            $nextPerson = $document->assigned_reviewer?->id ?? $document->submitter_id;
            $this->assertTrue(
                Notification::where('document_id', $document->id)->where('receiver_id', $nextPerson)->whereNull('read_at')->exists(),
                "{$document->reference_number} has an unread notification for whoever acts next",
            );
        }

        // Running it again starts clean instead of piling up.
        $this->seed(DemoSeeder::class);
        $this->assertSame(15, Document::count());
        $this->assertSame(2, AuditLog::where('action', AuditLog::SUBMISSION_CANCELLED)->count());
    }
}
