<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Role;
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
        $this->assertSame([$user->id, $user->id], $rows->pluck('actor_id')->all());
        $this->assertNull($rows->first()->document_id);
        $this->assertNotNull($rows->first()->created_at);
        $this->assertNotNull($user->fresh()->last_login_at, 'every successful login is recorded on the account');
    }

    public function test_a_blocked_login_is_recorded(): void
    {
        $backup = User::where('email', 'backupadmin@docuflow.test')->firstOrFail();

        $this->login($backup->email)->assertSessionHasErrors('email');

        $this->assertGuest();
        $row = AuditLog::sole();
        $this->assertSame(AuditLog::LOGIN_BLOCKED, $row->action);
        $this->assertSame($backup->id, $row->actor_id);
        $this->assertSame('The account is disabled.', $row->details);
        $this->assertNull($backup->fresh()->last_login_at, 'a blocked login is not a login');
    }

    public function test_a_wrong_password_is_not_recorded(): void
    {
        $this->login('source@docuflow.test', 'wrong-password')->assertSessionHasErrors('email');

        $this->assertSame(0, AuditLog::count());
    }

    public function test_the_service_saves_the_actor_and_their_role_at_that_moment(): void
    {
        $user = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $target = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->actingAs($target)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/audit/edit'],
            'first_reviewer_id' => $user->id,
        ])->assertSessionHasNoErrors();
        $document = Document::sole();

        $row = app(AuditService::class)->record(AuditLog::ACCOUNT_EDITED, $user, $document, $target,
            old: ['full_name' => 'Old'], new: ['full_name' => 'New'], details: 'Fixed a typo.')->fresh();

        $this->assertSame([$user->id, $user->role_id, $target->id, $document->id], [$row->actor_id, $row->actor_role_id, $row->target_user_id, $row->document_id]);
        $this->assertSame(['full_name' => 'Old'], $row->old_values);
        $this->assertSame(['full_name' => 'New'], $row->new_values);
        $this->assertSame('Fixed a typo.', $row->details);
        $this->assertSame('Edited an account', $row->label());

        // A later role change doesn't rewrite the row.
        $roleThen = $user->role_id;
        $user->update(['role_id' => Role::where('name', Role::SECTION_HEAD)->value('id')]);
        $this->assertSame($roleThen, $row->fresh()->actor_role_id);

        $system = app(AuditService::class)->record(AuditLog::LOGOUT, null)->fresh();
        $this->assertNull($system->actor_id);
        $this->assertNull($system->actor_role_id);
        $this->assertNull($system->details);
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
