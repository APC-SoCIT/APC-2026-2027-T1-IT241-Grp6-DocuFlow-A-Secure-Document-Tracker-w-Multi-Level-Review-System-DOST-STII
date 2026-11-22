<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * The audit trail: login, blocked login and logout rows, and rows that can't change.
 */
class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    private function login(string $email, string $password = 'password')
    {
        return $this->from(route('login'))->post(route('login'), [
            'email' => $email,
            'password' => $password,
        ]);
    }

    public function test_login_and_logout_are_recorded(): void
    {
        $user = User::where('email', 'source@docuflow.test')->firstOrFail();

        $this->login($user->email)->assertSessionHasNoErrors();
        $this->post(route('logout'));

        $rows = AuditLog::orderBy('id')->get();
        $this->assertSame([AuditLog::LOGIN, AuditLog::LOGOUT], $rows->pluck('action')->all());
        $this->assertSame([$user->id, $user->id], $rows->pluck('user_id')->all());
        $this->assertNull($rows->first()->document_id);
        $this->assertNotNull($rows->first()->created_at);
    }

    public function test_a_blocked_login_is_recorded(): void
    {
        $backup = User::where('email', 'backupadmin@docuflow.test')->firstOrFail();

        $this->login($backup->email)->assertSessionHasErrors('email');

        $this->assertGuest();
        $row = AuditLog::sole();
        $this->assertSame(AuditLog::LOGIN_BLOCKED, $row->action);
        $this->assertSame($backup->id, $row->user_id);
        $this->assertSame(['reason' => 'account_disabled'], $row->details);
    }

    public function test_a_wrong_password_is_not_recorded(): void
    {
        $this->login('source@docuflow.test', 'wrong-password')->assertSessionHasErrors('email');

        $this->assertSame(0, AuditLog::count());
    }

    public function test_the_service_links_the_user_document_and_details(): void
    {
        $user = User::where('email', 'source@docuflow.test')->firstOrFail();
        $document = Document::create([
            'reference_number' => 'MEMO-2026-00001',
            'document_type' => 'Memo',
            'submitted_by' => $user->id,
            'status' => Document::STATUS_PENDING_L1,
            'current_review_level' => 1,
        ]);

        $row = app(AuditService::class)->record(AuditLog::FILE_DOWNLOADED, $user, $document, ['file' => 'report.pdf']);

        $row = $row->fresh();
        $this->assertSame($document->id, $row->document_id);
        $this->assertSame(['file' => 'report.pdf'], $row->details);
        $this->assertNull(app(AuditService::class)->record(AuditLog::LOGOUT, null)->fresh()->details);
    }

    public function test_rows_cannot_be_updated_or_deleted(): void
    {
        $row = app(AuditService::class)->record(AuditLog::LOGIN, null);

        try {
            $row->update(['action' => AuditLog::LOGOUT]);
            $this->fail('An audit row was updated.');
        } catch (LogicException) {
        }

        try {
            $row->delete();
            $this->fail('An audit row was deleted.');
        } catch (LogicException) {
        }

        $this->assertSame(AuditLog::LOGIN, $row->fresh()->action);
    }
}
