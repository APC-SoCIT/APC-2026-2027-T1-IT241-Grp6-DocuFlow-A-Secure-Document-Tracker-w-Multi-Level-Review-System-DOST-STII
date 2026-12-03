<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * UC-03.1: View Audit Trail and Export.
 */
class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $source;

    private User $l1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Storage::fake();

        $this->admin = User::where('email', 'superadmin@docuflow.test')->firstOrFail();
        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
    }

    private function submitFile(string $name): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'file',
            'files' => [UploadedFile::fake()->createWithContent($name, "%PDF-1.4 {$name}")],
            'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    /** @return list<array<string, mixed>> */
    private function records(array $query = []): array
    {
        $records = [];
        $this->actingAs($this->admin)->get(route('audit-trail.index', $query))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$records) {
                $records = $page->toArray()['props']['records']['data'];
            });

        return $records;
    }

    public function test_the_table_shows_date_account_role_action_and_target_newest_first(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 09:00', 'Asia/Manila'));
        $document = $this->submitFile('secret-plan.pdf');
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'Asia/Manila'));
        $attachment = $document->currentVersion->attachments()->sole();
        $this->actingAs($this->l1)->get(route('attachments.download', $attachment))->assertOk();

        $records = $this->records();
        $this->assertSame(['Downloaded a file', 'Submitted a document'], array_column($records, 'action'));
        $this->assertSame([$this->l1->full_name, 'Immediate Supervisor (L1)', $document->reference_number], [
            $records[0]['account'], $records[0]['role'], $records[0]['target'],
        ]);
    }

    public function test_no_file_name_or_link_appears_on_the_page_or_in_the_exports(): void
    {
        $document = $this->submitFile('secret-plan.pdf');
        $this->actingAs($this->l1)->get(route('attachments.download', $document->currentVersion->attachments()->sole()))->assertOk();
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Report',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/very-private-link/edit'],
            'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();

        $page = json_encode($this->actingAs($this->admin)->get(route('audit-trail.index'))->viewData('page'));
        $csv = $this->actingAs($this->admin)->get(route('audit-trail.export', ['format' => 'csv']))->assertOk()->getContent();

        foreach ([$page, $csv] as $output) {
            $this->assertStringNotContainsString('secret-plan', $output);
            $this->assertStringNotContainsString('very-private-link', $output);
            $this->assertStringNotContainsString('docs.google.com', $output);
        }
    }

    public function test_filters_combine(): void
    {
        $this->travelTo(Carbon::parse('2026-11-30 09:00', 'Asia/Manila'));
        $old = $this->submitFile('a.pdf');
        $this->travelTo(Carbon::parse('2026-12-01 09:00', 'Asia/Manila'));
        $new = $this->submitFile('b.pdf');
        $this->actingAs($this->l1)->post(route('reviews.store', $new), ['action' => 'return', 'remarks' => 'Fix it.']);

        $sourceRole = Role::where('name', Role::DOCUMENT_SOURCE)->value('id');

        $this->assertCount(1, $this->records(['from' => '2026-12-01', 'account' => $this->source->id]));
        $this->assertCount(2, $this->records(['role' => $sourceRole]));
        $this->assertCount(1, $this->records(['action' => AuditLog::REVIEW_RETURN]));
        $this->assertCount(1, $this->records(['reference' => $old->reference_number]));
        $this->assertCount(0, $this->records(['reference' => $old->reference_number, 'from' => '2026-12-01']));

        $this->actingAs($this->admin)->get(route('audit-trail.index', ['action' => AuditLog::OIC_ASSIGNED]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('records.data', 0)->where('loadError', false));
    }

    public function test_the_list_shows_50_per_page(): void
    {
        foreach (range(1, 55) as $i) {
            app(AuditService::class)->record(AuditLog::LOGIN, $this->source);
        }

        $this->actingAs($this->admin)->get(route('audit-trail.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('records.data', 50)
                ->where('records.last_page', 2));
        $this->actingAs($this->admin)->get(route('audit-trail.index', ['page' => 2]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('records.data', 5));
    }

    public function test_the_export_has_exactly_the_filtered_records_and_is_recorded(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 09:00', 'Asia/Manila'));
        foreach (range(1, 60) as $i) {
            app(AuditService::class)->record(AuditLog::LOGIN, $this->source);
        }
        app(AuditService::class)->record(AuditLog::LOGOUT, $this->l1);

        $response = $this->actingAs($this->admin)->get(route('audit-trail.export', ['format' => 'csv', 'action' => AuditLog::LOGIN]))
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="docuflow-audit-trail-2026-12-02.csv"');

        $lines = array_values(array_filter(explode("\n", trim($response->getContent()))));
        $this->assertSame("\u{FEFF}\"Date and time\",\"Account name\",Role,Action,\"Affected Account or Document\"", $lines[0]);
        $this->assertCount(61, $lines, 'the header and all 60 filtered records, not just one page');
        $this->assertStringContainsString('Logged in', $lines[1]);

        $export = AuditLog::where('action', AuditLog::AUDIT_TRAIL_EXPORTED)->sole();
        $this->assertSame($this->admin->id, $export->actor_id);
        $this->assertSame('Format: CSV. Filters: Action Logged in.', $export->details);
        $this->assertSame(['format' => 'CSV', 'filters' => ['action' => AuditLog::LOGIN], 'records' => 60], $export->new_values);

        // The export itself shows in the trail.
        $this->assertSame('Exported the audit trail', $this->records()[0]['action']);
    }

    public function test_the_pdf_export_is_a_pdf(): void
    {
        $this->submitFile('a.pdf');

        $response = $this->actingAs($this->admin)->get(route('audit-trail.export', ['format' => 'pdf']))->assertOk();

        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('.pdf"', $response->headers->get('content-disposition'));
        $this->assertSame(1, AuditLog::where('action', AuditLog::AUDIT_TRAIL_EXPORTED)->count());
    }

    public function test_the_export_needs_a_format(): void
    {
        $this->actingAs($this->admin)->get(route('audit-trail.export', ['format' => 'xls']))->assertSessionHasErrors('format');
        $this->assertSame(0, AuditLog::where('action', AuditLog::AUDIT_TRAIL_EXPORTED)->count());
    }
}
