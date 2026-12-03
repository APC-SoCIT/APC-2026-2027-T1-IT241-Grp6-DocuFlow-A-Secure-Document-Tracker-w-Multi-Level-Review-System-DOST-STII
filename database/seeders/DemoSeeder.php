<?php

namespace Database\Seeders;

use App\Models\AiKnowledge;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\Role;
use App\Models\User;
use App\Services\AccountStatusService;
use App\Services\AiSettingsService;
use App\Services\AssignmentService;
use App\Services\AttachmentService;
use App\Services\DuplicateCheck;
use App\Services\HolidayService;
use App\Services\OicService;
use App\Services\OverdueService;
use App\Services\UserAccountService;
use App\Services\WorkflowService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Demo data: every case of the review flow, made with the app's own
 * services at past dates, so reference numbers, TATs (working days),
 * notifications, audit records and history are exactly what the app makes.
 *
 * Shows: a Document Source's document at each status (Pending Level 1, 2
 * and 3, Returned to Source, Cancelled by Source, Approved - Complete); an
 * L1's own document starting at Level 2 and an L2's at Level 3; a document
 * returned at Level 2 and resubmitted (back at Level 1); an overdue document
 * at each level; several PDFs, and several links with "changes marked
 * completed"; a document with a duplicate warning; and a cancelled first
 * submission corrected with another type (a new reference number). The
 * admin side too: an ended and an open OIC period, a disabled account whose
 * documents were moved or returned by the system, an added holiday,
 * working-day changes, and pending and approved AI knowledge entries.
 *
 * DESTRUCTIVE: deletes every existing document with its versions,
 * assignments, reviews, notifications and audit records, the reference
 * counters, and the uploaded files.
 *   php artisan db:seed --class=DemoSeeder
 * A fresh local database gets it from `php artisan migrate:fresh --seed`.
 */
class DemoSeeder extends Seeder
{
    private const DEMO_HOLIDAY = 'Work suspension (flooding, demo)';

    /** Set while this seeder runs, so DatabaseSeeder doesn't start it again. */
    public static bool $running = false;

    private WorkflowService $workflow;

    /** "Today" for the demo, in Philippine time. */
    private Carbon $today;

    private User $source;

    private User $l1;

    private User $l1b;

    private User $l2;

    private User $l2b;

    private User $l3;

    public function run(): void
    {
        // Seeding never sends emails.
        config(['docuflow.send_emails' => false]);

        self::$running = true;
        $clock = Carbon::getTestNow();

        try {
            $this->call(DatabaseSeeder::class);
            $this->reset();

            $this->workflow = app(WorkflowService::class);
            $this->today = now('Asia/Manila');
            $this->source = User::where('email', config('docuflow.source_email'))->firstOrFail();
            $this->l1 = User::where('email', config('docuflow.l1_email'))->firstOrFail();     // Sofia
            $this->l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();   // Carlo
            $this->l2 = User::where('email', config('docuflow.l2_email'))->firstOrFail();     // Nairb
            $this->l2b = User::where('email', 'l2b@docuflow.test')->firstOrFail();   // Beejay
            $this->l3 = User::where('email', config('docuflow.l3_email'))->firstOrFail();     // RomeoJr

            $this->documents();
            $this->adminSide();
            $this->leaveTheLatestNotificationUnread();
        } finally {
            Carbon::setTestNow($clock);
            self::$running = false;
        }

        // As the daily check would: mark the documents overdue today.
        app(OverdueService::class)->refreshFlags();
    }

    private function documents(): void
    {
        // --- Approved - Complete ---------------------------------------------

        // A. Through all three levels.
        $annualReport = $this->pdf('Annual Research Output Report 2025', [
            'Summary of research outputs across all STII divisions.',
            'Section 1: Publications and citations',
            'Section 2: Technology transfers',
            'Section 3: Recommendations for 2026',
        ]);
        $this->at(30);
        $approved = $this->submit($this->source, $this->l1, 'Report', $this->files($annualReport),
            'Research outputs across all STII divisions, with recommendations for 2026.');
        $this->at(28);
        $this->review($approved, $this->l1, 'forward', 'Complete and well documented.', $this->l2, markForAi: true);
        $this->at(26);
        $this->review($approved, $this->l2, 'endorse', 'Endorsed for approval.', markForAi: true);
        $this->at(22);
        $this->review($approved, $this->l3, 'approve', 'Approved for publication.', markForAi: true);

        // B. Through the second L1 and L2 (an Excel file).
        $this->at(27);
        $doc = $this->submit($this->source, $this->l1b, 'Financial Record', $this->files($this->xlsx('Q2 Expenses', [
            ['Month', 'Supplies', 'Travel', 'Total'],
            ['April', 18000, 9500, 27500],
            ['May', 21000, 4000, 25000],
            ['June', 16500, 12000, 28500],
        ])));
        $this->at(26);
        $this->review($doc, $this->l1b, 'forward', 'Totals reconcile with the ledger.', $this->l2b, markForAi: true);
        $this->at(24);
        $this->review($doc, $this->l2b, 'endorse', 'Endorsed.');
        $this->at(20);
        $this->review($doc, $this->l3, 'approve', 'Approved.');

        // --- Waiting for review ----------------------------------------------

        // C. Pending Level 1 with Sofia: several PDFs, not opened yet (New).
        $this->at(2);
        $this->submit($this->source, $this->l1, 'Project Proposal', $this->files(
            $this->pdf('Project Proposal: Digital Archive Pilot', [
                'Objective: digitize 10,000 archival records in 12 months.',
                'Timeline: January to December 2027',
            ]),
            $this->pdf('Annex A: Budget', ['Scanning equipment: PHP 650,000', 'Staff: PHP 550,000', 'Total: PHP 1,200,000']),
            $this->pdf('Annex B: Work Plan', ['Q1: procurement', 'Q2 to Q4: scanning and indexing']),
        ), 'Digitize 10,000 archival records in 12 months.');

        // D. Pending Level 2 with Nairb, opened (Ongoing).
        $this->at(4);
        $doc = $this->submit($this->source, $this->l1, 'Financial Record', $this->files($this->xlsx('Budget', [
            ['Item', 'Quantity', 'Unit cost', 'Total'],
            ['Laptop', 2, 45000, 90000],
            ['Printer', 1, 12500, 12500],
            ['Scanner', 1, 18000, 18000],
            ['', '', 'Grand total', 120500],
        ])), 'Proposed purchase of laptops, a printer and a scanner.');
        $this->at(2);
        $this->review($doc, $this->l1, 'forward', 'Figures match the purchase requests.', $this->l2);
        $this->open($doc, $this->l2);

        // E. Pending Level 3: several Google Workspace links, and the
        //    submitter marked changes to them as completed.
        $this->at(5);
        $doc = $this->submit($this->source, $this->l1b, 'Report', $this->links(
            'https://docs.google.com/document/d/DEMO-library-usage-report/edit',
            'https://docs.google.com/spreadsheets/d/DEMO-library-usage-figures/edit',
        ), 'Visits, loans and database sessions for July to September 2026.');
        $this->at(4);
        $this->review($doc, $this->l1b, 'forward', 'Data is complete.', $this->l2b);
        $this->at(3);
        $this->review($doc, $this->l2b, 'endorse', 'Endorsed.');
        $this->at(2);
        $this->workflow->markChangesCompleted($doc->fresh(), $this->source, 'Updated the figures in the summary sheet.');

        // F. Returned to Source by the Division Chief.
        $this->at(12);
        $doc = $this->submit($this->source, $this->l1b, 'Report', $this->files($this->pdf('Library Usage Report: Q3 2026', [
            'Visits, loans and database sessions for July to September 2026.',
        ])));
        $this->at(11);
        $this->review($doc, $this->l1b, 'forward', 'Data is complete.', $this->l2b);
        $this->at(10);
        $this->review($doc, $this->l2b, 'endorse', 'Endorsed.');
        $this->at(8);
        $this->review($doc, $this->l3, 'return', 'Please compare against Q3 2025 before this goes out.', markForAi: true);

        // G. Returned at Level 2 and resubmitted: back with Sofia at Level 1, opened.
        $this->at(9);
        $doc = $this->submit($this->source, $this->l1, 'Other', $this->files($this->pdf('Equipment Inventory Summary', [
            'Inventory of laboratory equipment as of September 2026.',
            'Totals per division are listed below.',
        ])), 'Laboratory equipment on hand as of September 2026.', 'Equipment Inventory');
        $this->at(8);
        $this->review($doc, $this->l1, 'forward', 'Looks complete.', $this->l2);
        $this->at(6);
        $this->review($doc, $this->l2, 'return', 'Please add the serial numbers for each item.');
        $this->at(3);
        $this->workflow->resubmit($doc->fresh(), $this->source, $this->files($this->pdf('Equipment Inventory Summary (rev. 1)', [
            'Inventory of laboratory equipment as of September 2026.',
            'Serial numbers added for every item.',
        ])), 'Added serial numbers for all items.');
        $this->open($doc, $this->l1);

        // H. Cancelled by Source before Carlo opened it.
        $this->at(1, 9);
        $doc = $this->submit($this->source, $this->l1b, 'Memo', $this->files($this->docx('Memorandum: Training Schedule', [
            'Training on research databases, December 2026.',
        ])));
        $this->at(1, 11);
        $this->workflow->cancel($doc->fresh(), $this->source, 'Wrong file attached');

        // H2. Cancelled, then corrected as another type: version 1, attempt 2,
        //     with a new reference number (the old one is never used again).
        $this->at(6, 9);
        $doc = $this->submit($this->source, $this->l1, 'Memo', $this->files($this->pdf('Travel Report: Regional Science Fair', [
            'Attendance and outcomes of the regional science fair.',
        ])));
        $this->at(6, 10);
        $this->workflow->cancel($doc->fresh(), $this->source, 'Should be filed as a Report, not a Memo');
        $this->at(6, 11);
        $this->workflow->resendCancelledSubmission($doc->fresh(), $this->source, $this->type('Report'), null,
            'Attendance and outcomes of the regional science fair.', null, $this->l1->id);

        // --- Overdue: more than 5 working days with one reviewer -------------

        // I. At Level 1 with Carlo (a Word file), not opened.
        $this->at(21);
        $this->submit($this->source, $this->l1b, 'Memo', $this->files($this->docx('Memorandum: Office Relocation', [
            'To: All STII personnel',
            'Subject: Temporary relocation of the Records Section',
            'The Records Section will move to the 3rd floor from October 15 to October 30.',
            'Please coordinate document requests through the division secretaries.',
        ])));

        // J. At Level 2 with Beejay, opened.
        $this->at(24);
        $doc = $this->submit($this->source, $this->l1b, 'Policy Draft', $this->files($this->pdf('Draft Policy: Remote Work Guidelines', [
            'Eligibility, schedules and reporting for remote work.',
        ])), 'Eligibility, schedules and reporting for remote work.');
        $this->at(21);
        $this->review($doc, $this->l1b, 'forward', 'Ready for the Section Head.', $this->l2b);
        $this->open($doc, $this->l2b);

        // K. At Level 3 with the Division Chief.
        $this->at(26);
        $doc = $this->submit($this->source, $this->l1, 'Policy Draft', $this->files($this->pdf('Draft Policy: Records Retention', [
            'Purpose: define retention periods for official records.',
            'Scope: all divisions of DOST-STII.',
        ])), 'Retention periods for official records across DOST-STII.');
        $this->at(25);
        $this->review($doc, $this->l1, 'forward', 'Good basis for the policy.', $this->l2);
        $this->at(21);
        $this->review($doc, $this->l2, 'endorse', 'Recommend approval.');

        // --- Submitted by reviewers: they start above their own level -------

        // L. Sofia (L1): starts at Level 2 with Beejay, opened.
        $this->at(2);
        $doc = $this->submit($this->l1, $this->l2b, 'Memo', $this->files($this->docx('Memorandum: Section A Leave Schedule', [
            'Planned leave for Section A staff, November to December 2026.',
        ])));
        $this->open($doc, $this->l2b);

        // M. Nairb (L2): starts at Level 3 with the Division Chief.
        $this->at(3);
        $this->submit($this->l2, null, 'Project Proposal', $this->files($this->pdf('Project Proposal: Shared Lab Booking System', [
            'Objective: one booking calendar for all laboratory rooms.',
            'Budget: PHP 350,000',
        ])), 'One booking calendar for all laboratory rooms.');

        // --- A possible duplicate, submitted anyway --------------------------

        // N. The same file as A: the reviewer sees the warning.
        $this->at(1);
        $this->submit($this->source, $this->l1b, 'Report', $this->files($annualReport),
            'Annual research output report, for the division meeting.',
            duplicates: new DuplicateCheck(duplicateOf: $approved, matches: [hash('sha256', $annualReport[0]) => $approved->reference_number]));
    }

    /**
     * Clear what an earlier run made: documents (with their revisions,
     * reviews and attachments), their notifications and audit records,
     * and the uploaded files.
     */
    private function reset(): void
    {
        // Children first: no foreign key deletes in cascade.
        foreach (['ai_knowledge', 'ai_suggestions', 'ai_feedback', 'reviews', 'review_assignments', 'attachments', 'document_versions', 'notifications'] as $table) {
            DB::table($table)->delete();
        }
        DB::table('oic_periods')->delete();
        AuditLog::query()->toBase()->delete();
        DB::table('documents')->delete();
        DB::table('reference_counters')->delete();
        // What the admin side changed: working-day changes, the added holiday, the disabled account.
        DB::table('working_day_settings')->whereNotNull('changed_by_id')->delete();
        DB::table('holidays')->where('name', self::DEMO_HOLIDAY)->delete();
        User::whereIn('email', ['lorna@docuflow.test', 'miguel@docuflow.test'])->update(['status' => User::STATUS_ACTIVE]);
        Storage::deleteDirectory('documents');
    }

    /**
     * The admin side, done as the Super Admin would: two more accounts, a
     * working-days change, an added non-working day, an ended and an open
     * OIC period, a document moved and one returned by the system when an
     * account is disabled, and approved AI knowledge entries.
     */
    private function adminSide(): void
    {
        $admin = User::where('email', config('docuflow.super_admin_email'))->firstOrFail();
        $holidays = app(HolidayService::class);
        $oics = app(OicService::class);

        // Two more accounts. (Demo only: they get the demo password, so they can log in.)
        $this->at(40);
        $lorna = $this->demoAccount($admin, 'lorna@docuflow.test', 'Lorna Reyes', Role::IMMEDIATE_SUPERVISOR);
        $miguel = $this->demoAccount($admin, 'miguel@docuflow.test', 'Miguel Santos', Role::SECTION_HEAD);

        // The working days changed to Monday to Friday and back the next day.
        $this->at(60);
        $holidays->changeWorkingDays($admin, ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']);
        $this->at(59);
        $holidays->changeWorkingDays($admin, ['monday', 'tuesday', 'wednesday', 'thursday']);

        // A work suspension added by the Super Admin (before any demo document).
        $this->at(55);
        $date = $this->today->copy()->subDays(50)->toDateString();
        if (Holiday::where('holiday_date', $date)->doesntExist()) {
            $holidays->add($admin, $date, self::DEMO_HOLIDAY, Holiday::TYPE_WORK_SUSPENSION);
        }

        // Beejay covers for Lorna (ended OIC period). A document sent to Lorna
        // meanwhile goes to Beejay, who forwards it to Miguel.
        $this->at(16);
        $oics->assign($admin, $lorna, $this->l2b->id, 'On leave, per Office Order No. 7');
        $this->at(15);
        $viaOic = $this->submit($this->source, $lorna, 'Memo', $this->files($this->pdf('Memorandum: Vehicle Use Policy', [
            'Rules for booking and using the service vehicles.',
        ])));
        $this->at(14);
        $this->review($viaOic, $this->l2b, 'forward', 'Complete. Reviewed as OIC for Lorna Reyes.', $miguel);
        $this->at(13);
        $moved = $this->submit($this->source, $this->l1b, 'Report', $this->files($this->pdf('Seminar Attendance Report: November 2026', [
            'Attendance and evaluation results of the November seminars.',
        ])));
        $this->at(12);
        $this->review($moved, $this->l1b, 'forward', 'Ready for the Section Head.', $miguel);
        $this->at(12, 15);
        $oics->end($admin, $lorna);

        // Miguel resigns: his documents go to Beejay. The memo can't (Beejay
        // reviewed it at Level 1), so the system returns it to its submitter.
        $this->at(5);
        app(AccountStatusService::class)->disable($admin, $miguel, 'Resigned', $this->l2b->id);

        // Carlo covers for Lorna now (open OIC period); a new document for
        // Lorna goes to Carlo.
        $this->at(2);
        $oics->assign($admin, $lorna, $this->l1b->id, 'On leave until next week, per Office Order No. 12');
        $this->at(1);
        $this->submit($this->source, $lorna, 'Project Proposal', $this->files($this->pdf('Project Proposal: Reading Corner', [
            'A reading corner for visiting students.',
        ])), 'A reading corner for visiting students.');

        // AI knowledge: the two oldest marked remarks approved; the rest wait.
        $this->at(20);
        foreach (AiKnowledge::orderBy('id')->limit(2)->get() as $entry) {
            app(AiSettingsService::class)->approve($admin, $entry);
        }
    }

    /**
     * A demo account added by the Super Admin, or the one from an earlier run.
     */
    private function demoAccount(User $admin, string $email, string $name, string $role): User
    {
        $user = User::where('email', $email)->first()
            ?? app(UserAccountService::class)->add($admin, $email, $name, Role::where('name', $role)->firstOrFail())['user'];
        $user->forceFill(['password' => config('docuflow.demo_password'), 'status' => User::STATUS_ACTIVE])->save();

        return $user;
    }

    /**
     * Move the clock to $daysAgo days before today, at $hour (Philippine time).
     */
    private function at(int $daysAgo, int $hour = 10): void
    {
        Carbon::setTestNow($this->today->copy()->subDays($daysAgo)->setTime($hour, 0)->utc());
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     */
    private function submit(
        User $submitter,
        ?User $firstReviewer,
        string $type,
        array $attachments,
        ?string $description = null,
        ?string $otherType = null,
        DuplicateCheck $duplicates = new DuplicateCheck,
    ): Document {
        return $this->workflow->submit($submitter, $this->type($type), $otherType, $description, $attachments, $firstReviewer?->id, $duplicates);
    }

    private function type(string $name): DocumentType
    {
        return DocumentType::where('name', $name)->firstOrFail();
    }

    private function review(Document $document, User $reviewer, string $action, string $remarks, ?User $l2 = null, bool $markForAi = false): void
    {
        $this->workflow->review($document->fresh(), $reviewer, $action, $remarks, $l2?->id, $markForAi);
    }

    /**
     * The assigned reviewer opens it: New becomes Ongoing.
     */
    private function open(Document $document, User $reviewer): void
    {
        app(AssignmentService::class)->markOpened($document->fresh(), $reviewer);
    }

    /**
     * Store the files and return their attachment rows (as AttachmentService
     * does for uploads: location, original name, size and SHA-256 hash).
     *
     * @param  array{0: string, 1: string, 2: string}  ...$files  [contents, extension, original name]
     * @return list<array<string, mixed>>
     */
    private function files(array ...$files): array
    {
        return array_map(function (array $file) {
            [$contents, $extension, $fileName] = $file;
            $path = 'documents/demo-'.Str::random(16).'.'.$extension;
            Storage::put($path, $contents);

            return [
                'kind' => Attachment::KIND_FILE,
                'file_path' => $path,
                'file_name' => $fileName,
                'mime_type' => ['pdf' => 'application/pdf', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'][$extension],
                'size_bytes' => strlen($contents),
                'content_hash' => hash('sha256', $contents),
                'check_result' => Attachment::CHECK_CHECKED,
            ];
        }, $files);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function links(string ...$urls): array
    {
        return app(AttachmentService::class)->linkRows($urls);
    }

    /**
     * Older notifications read; for each document, the latest one to whoever
     * acts next (its reviewer, or the submitter once it is back with them)
     * left unread.
     */
    private function leaveTheLatestNotificationUnread(): void
    {
        Notification::query()->update(['read_at' => now()]);

        foreach (Document::with('openAssignment')->get() as $document) {
            $nextPerson = $document->openAssignment?->reviewer_id ?? $document->submitter_id;
            $document->notifications()->where('receiver_id', $nextPerson)->latest('id')->first()?->update(['read_at' => null]);
        }
    }

    /**
     * A one-page PDF with a title and lines of text.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function pdf(string $title, array $lines): array
    {
        $escape = fn (string $s) => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);

        $content = 'BT /F1 18 Tf 72 730 Td ('.$escape($title).") Tj ET\n";
        $y = 696;
        foreach ($lines as $line) {
            $content .= "BT /F1 11 Tf 72 {$y} Td (".$escape($line).") Tj ET\n";
            $y -= 20;
        }

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($content)." >>\nstream\n{$content}endstream",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        return [$pdf, 'pdf', $this->fileName($title, 'pdf')];
    }

    /**
     * A minimal Word document: a bold title and paragraphs.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function docx(string $title, array $paragraphs): array
    {
        $esc = fn (string $s) => htmlspecialchars($s, ENT_XML1);
        $body = '<w:p><w:r><w:rPr><w:b/><w:sz w:val="32"/></w:rPr><w:t>'.$esc($title).'</w:t></w:r></w:p>';
        foreach ($paragraphs as $paragraph) {
            $body .= '<w:p><w:r><w:t xml:space="preserve">'.$esc($paragraph).'</w:t></w:r></w:p>';
        }

        return [$this->zip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/_rels/document.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'<w:sectPr/></w:body></w:document>',
        ]), 'docx', $this->fileName($title, 'docx')];
    }

    /**
     * A minimal one-sheet Excel workbook.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function xlsx(string $sheetName, array $rows): array
    {
        $esc = fn (string $s) => htmlspecialchars($s, ENT_XML1);
        $sheetRows = '';
        foreach ($rows as $r => $row) {
            $cells = '';
            foreach ($row as $c => $value) {
                $ref = chr(65 + $c).($r + 1);
                $cells .= is_int($value) || is_float($value)
                    ? "<c r=\"{$ref}\"><v>{$value}</v></c>"
                    : "<c r=\"{$ref}\" t=\"inlineStr\"><is><t>".$esc((string) $value).'</t></is></c>';
            }
            $sheetRows .= '<row r="'.($r + 1).'">'.$cells.'</row>';
        }

        return [$this->zip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$esc($sheetName).'" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheetRows.'</sheetData></worksheet>',
        ]), 'xlsx', $this->fileName($sheetName, 'xlsx')];
    }

    /**
     * A readable original file name, e.g. "Draft Policy - Records Retention.pdf".
     */
    private function fileName(string $title, string $extension): string
    {
        return str_replace(':', ' -', $title).'.'.$extension;
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zip(array $files): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'demo');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        $bytes = file_get_contents($tmp);
        unlink($tmp);

        return $bytes;
    }
}
