<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\OicPeriod;
use App\Models\ReviewAssignment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * UC-03.2: the User Accounts list, Add Account, Edit, and replacing the
 * Division Chief (L3).
 */
class UserAccountsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $source;

    private User $l1;

    private User $l2;

    private User $l3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->admin = User::where('email', 'superadmin@docuflow.test')->firstOrFail();
        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
        $this->l3 = User::where('email', 'l3@docuflow.test')->firstOrFail();
    }

    private function add(array $data)
    {
        return $this->actingAs($this->admin)->post(route('users.store'), [
            'email' => 'new.person@dost.gov.ph',
            'full_name' => 'New Person',
            'role' => Role::DOCUMENT_SOURCE,
            ...$data,
        ]);
    }

    /** A Document Source document taken to Level 3. */
    private function atLevelThree(): Document
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
            'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();
        $document = Document::latest('id')->firstOrFail();
        $this->actingAs($this->l1)->post(route('reviews.store', $document), ['action' => 'forward', 'remarks' => 'OK', 'l2_reviewer_id' => $this->l2->id]);
        $this->actingAs($this->l2)->post(route('reviews.store', $document), ['action' => 'endorse', 'remarks' => 'OK']);

        return $document->fresh();
    }

    public function test_the_list_shows_every_account_and_the_counts(): void
    {
        $this->l1->forceFill(['last_login_at' => now()])->save();

        $this->actingAs($this->admin)->get(route('users.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Users/Index')
                ->has('users', 8)
                ->where('summary.0.items.1', ['key' => 'role', 'label' => 'Immediate Supervisor (L1)', 'value' => 2, 'unit' => 'active'])
                ->where('summary.0.items.5', ['key' => 'disabled', 'label' => 'Disabled', 'value' => 1, 'unit' => null])
                ->where('divisionChief.id', $this->l3->id));

        $this->actingAs($this->admin)->get(route('users.index', ['search' => 'padua']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('users', 1)->where('users.0.email', 'l1@docuflow.test'));
        $this->actingAs($this->admin)->get(route('users.index', ['role' => Role::SECTION_HEAD, 'status' => User::STATUS_ACTIVE]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('users', 2));
        $this->actingAs($this->admin)->get(route('users.index', ['search' => 'nobody-like-this']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('users', 0));
    }

    public function test_add_account_saves_an_active_account_without_a_password(): void
    {
        $this->add(['role' => Role::IMMEDIATE_SUPERVISOR])
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success', 'Account added. New Person can now sign in with Google using new.person@dost.gov.ph.');

        $user = User::where('email', 'new.person@dost.gov.ph')->sole();
        $this->assertSame([User::STATUS_ACTIVE, Role::IMMEDIATE_SUPERVISOR, null, null], [$user->status, $user->roleName(), $user->password, $user->last_login_at]);

        $row = AuditLog::where('action', AuditLog::ACCOUNT_ADDED)->sole();
        $this->assertSame([$this->admin->id, $user->id], [$row->actor_id, $row->target_user_id]);
        $this->assertEquals(['email' => 'new.person@dost.gov.ph', 'full_name' => 'New Person', 'role' => Role::IMMEDIATE_SUPERVISOR, 'status' => 'Active'], $row->new_values);
    }

    public function test_only_dost_gmail_and_demo_addresses_are_accepted(): void
    {
        foreach (['someone@yahoo.com', 'someone@dost.gov.ph.evil.com', 'someone@notdost.gov.ph'] as $email) {
            $this->add(['email' => $email])->assertSessionHasErrors(['email' => 'Use a DOST email address or a personal Gmail address.']);
        }
        foreach (['a@'.'gmail.com', 'b@dost.gov.ph', 'c@stii.dost.gov.ph', 'd@docuflow.test'] as $email) {
            $this->add(['email' => $email])->assertSessionHasNoErrors();
        }
    }

    public function test_a_super_admin_cannot_be_added_and_the_name_is_required(): void
    {
        $this->add(['role' => Role::SUPER_ADMIN])->assertSessionHasErrors('role');
        $this->add(['full_name' => ''])->assertSessionHasErrors(['full_name' => 'Enter the temporary full name.']);
        $this->add(['full_name' => str_repeat('a', 151)])->assertSessionHasErrors('full_name');
    }

    public function test_an_email_already_used_even_by_a_disabled_account_is_rejected(): void
    {
        $this->add(['email' => 'BackupAdmin@docuflow.test'])
            ->assertSessionHasErrors(['email' => 'BackupAdmin@docuflow.test is already used by Backup Super Admin (Super Admin, Disabled). To give this account a different role, use Change Role.']);
        $this->assertSame(8, User::count());
    }

    public function test_edit_changes_the_email_and_the_name_only_before_the_first_login(): void
    {
        $this->actingAs($this->admin)->put(route('users.update', $this->l1), ['email' => 'sofia.padua@dost.gov.ph', 'full_name' => 'Sofia P. Padua'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Account updated.');
        $row = AuditLog::where('action', AuditLog::ACCOUNT_EDITED)->sole();
        $this->assertEquals(['email' => 'l1@docuflow.test', 'full_name' => 'Sofia Padua'], $row->old_values);
        $this->assertEquals(['email' => 'sofia.padua@dost.gov.ph', 'full_name' => 'Sofia P. Padua'], $row->new_values);

        $this->l1->forceFill(['last_login_at' => now()])->save();
        $this->actingAs($this->admin)->put(route('users.update', $this->l1), ['email' => 'sofia.padua@dost.gov.ph', 'full_name' => 'Someone Else'])
            ->assertSessionHasErrors(['full_name' => 'The full name can only be changed before the first login.']);
        $this->assertSame('Sofia P. Padua', $this->l1->fresh()->full_name);

        // The email can still change.
        $this->actingAs($this->admin)->put(route('users.update', $this->l1), ['email' => 's.padua@dost.gov.ph', 'full_name' => 'Sofia P. Padua'])
            ->assertSessionHasNoErrors();
        $this->assertSame('s.padua@dost.gov.ph', $this->l1->fresh()->email);
    }

    public function test_super_admin_accounts_cannot_be_edited(): void
    {
        $this->actingAs($this->admin)->put(route('users.update', $this->admin), ['email' => 'x@dost.gov.ph', 'full_name' => 'X'])
            ->assertSessionHas('error', 'Super Admin accounts cannot be edited here.');
        $this->assertSame('superadmin@docuflow.test', $this->admin->fresh()->email);
    }

    public function test_adding_a_second_division_chief_needs_confirmation(): void
    {
        $this->add(['role' => Role::DIVISION_CHIEF])
            ->assertSessionHasErrors(['role' => "{$this->l3->full_name} is the Division Chief (L3). Confirm the replacement to continue."]);
        $this->assertSame(0, User::where('email', 'new.person@dost.gov.ph')->count());
    }

    public function test_adding_a_second_division_chief_runs_the_full_replacement(): void
    {
        $withChief = $this->atLevelThree();
        $withOic = $this->atLevelThree();
        // A Section Head's own document: the Division Chief is its first reviewer.
        $this->actingAs($this->l2)->post(route('documents.store'), [
            'document_type' => 'Report', 'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/'.Str::random(12).'/edit'],
        ])->assertSessionHasNoErrors();
        $own = Document::latest('id')->firstOrFail();

        // The Division Chief has an OIC (the other Section Head), holding one document.
        $oic = User::where('email', 'l2b@docuflow.test')->firstOrFail();
        $period = OicPeriod::create(['absent_reviewer_id' => $this->l3->id, 'oic_id' => $oic->id, 'reason' => 'On leave', 'start_date' => today()->toDateString()]);
        $open = $withOic->openAssignment;
        $open->update(['ended_at' => now(), 'end_reason' => ReviewAssignment::END_OIC_STARTED, 'tat_working_days' => 0]);
        $open->version->reviewAssignments()->create(['reviewer_id' => $oic->id, 'covered_reviewer_id' => $this->l3->id, 'review_level' => 3, 'assigned_at' => now()]);

        $this->add(['role' => Role::DIVISION_CHIEF, 'full_name' => 'Maria Santos', 'email' => 'maria.santos@dost.gov.ph', 'confirm_replace' => true])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Account added. Maria Santos can now sign in with Google using maria.santos@dost.gov.ph. Maria Santos is now the Division Chief (L3): 3 documents waiting for Level 3 review moved to them.');

        $new = User::where('email', 'maria.santos@dost.gov.ph')->sole();
        $this->assertSame($new->id, User::activeDivisionChief()->id);
        $this->assertSame(User::STATUS_DISABLED, $this->l3->fresh()->status);
        $this->assertTrue($this->l3->fresh()->hasRole(Role::DIVISION_CHIEF), 'the old Division Chief keeps the role while disabled');

        foreach ([$withChief, $withOic, $own] as $document) {
            $this->assertSame($new->id, $document->fresh()->assigned_reviewer->id);
        }
        $this->assertSame($new->id, $own->fresh()->first_reviewer_id, 'a permanent change of the first reviewer');
        $this->assertSame(3, ReviewAssignment::where('end_reason', ReviewAssignment::END_NEW_DIVISION_CHIEF)->count());

        $this->assertNotNull($period->fresh()->end_date, 'the old Division Chief\'s OIC period ends');
        $this->assertSame(1, AuditLog::where('action', AuditLog::OIC_ENDED)->count());
        $this->assertSame($this->l3->id, AuditLog::where('action', AuditLog::ACCOUNT_DISABLED)->sole()->target_user_id);
        $this->assertSame(3, AuditLog::where('action', AuditLog::DOCUMENT_MOVED)->count());
        $this->assertSame('Moved to Maria Santos because the Division Chief (L3) was replaced.', AuditLog::where('action', AuditLog::DOCUMENT_MOVED)->first()->details);

        $this->assertSame(3, Notification::where('receiver_id', $new->id)->where('type', Notification::TYPE_NEW_ASSIGNMENT)->count());
        $this->assertTrue(Notification::where('receiver_id', $this->l3->id)->where('type', Notification::TYPE_ACCOUNT_DISABLED)->where('channel', Notification::CHANNEL_EMAIL_ONLY)->exists());
        $this->assertTrue(Notification::where('receiver_id', $oic->id)->where('type', Notification::TYPE_MOVED)->exists());
    }
}
