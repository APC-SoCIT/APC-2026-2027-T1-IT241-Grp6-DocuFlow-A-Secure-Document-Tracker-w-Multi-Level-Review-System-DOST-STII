<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Role;
use App\Models\User;
use App\Services\WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Disabled accounts, the Super Admin role, and active-only reviewer lists.
 */
class AccountStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    private User $l1;

    private User $l1b;

    private User $l2;

    private User $l2b;

    private User $l3;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->l1 = User::where('email', 'l1@docuflow.test')->firstOrFail();
        $this->l1b = User::where('email', 'l1b@docuflow.test')->firstOrFail();
        $this->l2 = User::where('email', 'l2@docuflow.test')->firstOrFail();
        $this->l2b = User::where('email', 'l2b@docuflow.test')->firstOrFail();
        $this->l3 = User::where('email', 'l3@docuflow.test')->firstOrFail();
        $this->superAdmin = User::where('email', 'superadmin@docuflow.test')->firstOrFail();
    }

    private function login(string $email, string $password = 'password')
    {
        return $this->from(route('login'))->post(route('login'), [
            'email' => $email,
            'password' => $password,
        ]);
    }

    public function test_seeder_creates_the_primary_and_disabled_backup_super_admin(): void
    {
        $this->assertTrue($this->superAdmin->isSuperAdmin());
        $this->assertTrue($this->superAdmin->isActive());
        $this->assertSame(User::SUPER_ADMIN_PRIMARY, $this->superAdmin->super_admin_type);

        $backup = User::where('email', 'backupadmin@docuflow.test')->firstOrFail();
        $this->assertTrue($backup->isSuperAdmin());
        $this->assertFalse($backup->isActive());
        $this->assertSame(User::STATUS_DISABLED, $backup->status);
        $this->assertSame(User::SUPER_ADMIN_BACKUP, $backup->super_admin_type);

        // Everyone else is active and has no Super Admin type.
        $this->assertSame(0, User::whereDoesntHave('role', fn ($q) => $q->where('name', Role::SUPER_ADMIN))
            ->where(fn ($q) => $q->where('status', User::STATUS_DISABLED)->orWhereNotNull('super_admin_type'))
            ->count());
    }

    public function test_users_have_the_erd_account_columns(): void
    {
        $this->assertFalse(Schema::hasColumn('users', 'section'));
        $this->assertFalse(Schema::hasColumn('users', 'is_active'));
        $this->assertFalse(Schema::hasColumn('users', 'email_verified_at'));
        $this->assertTrue(Schema::hasColumns('users', ['role_id', 'full_name', 'status', 'super_admin_type', 'last_login_at', 'profile_photo_url']));
    }

    public function test_super_admin_logs_in_and_lands_on_the_audit_trail(): void
    {
        $this->login('superadmin@docuflow.test')->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($this->superAdmin);

        $this->get(route('dashboard'))->assertRedirect(route('audit-trail.index'));
        $this->get(route('audit-trail.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Admin/AuditTrail'));
    }

    public function test_disabled_backup_super_admin_is_told_to_contact_dost_stii_it(): void
    {
        $this->login('backupadmin@docuflow.test')
            ->assertSessionHasErrors(['email' => 'Your account is disabled. Please contact DOST-STII IT.']);

        $this->assertGuest();
    }

    public function test_disabled_reviewer_is_told_to_contact_the_super_admin(): void
    {
        $this->l1->update(['status' => User::STATUS_DISABLED]);

        $this->login('l1@docuflow.test')
            ->assertSessionHasErrors(['email' => 'Your account is disabled. Please contact the Super Admin.']);

        $this->assertGuest();
    }

    public function test_a_wrong_password_does_not_reveal_that_an_account_is_disabled(): void
    {
        $this->login('backupadmin@docuflow.test', 'wrong-password')
            ->assertSessionHasErrors(['email' => trans('auth.failed')]);

        $this->assertGuest();
    }

    public function test_each_role_lands_on_its_home_screen(): void
    {
        $this->assertSame('documents.index', $this->source->homeRoute());
        $this->assertSame('reviews.index', $this->l1->homeRoute());
        $this->assertSame('reviews.index', $this->l2->homeRoute());
        $this->assertSame('reviews.index', $this->l3->homeRoute());
        $this->assertSame('audit-trail.index', $this->superAdmin->homeRoute());
    }

    public function test_only_the_division_chief_and_the_super_admin_can_open_all_documents(): void
    {
        foreach ([$this->source, $this->l1, $this->l2] as $user) {
            $this->actingAs($user)->get(route('documents.all'))
                ->assertRedirect(route($user->homeRoute()))
                ->assertSessionHas('error', 'Only the Division Chief (L3) and the Super Admin can open All Documents.');
        }

        $this->actingAs($this->l3)->get(route('documents.all'))->assertOk();
        $this->actingAs($this->superAdmin)->get(route('documents.all'))->assertOk();
    }

    public function test_super_admin_cannot_submit_or_use_the_review_queue(): void
    {
        $this->assertFalse($this->superAdmin->canSubmitDocuments());
        $this->assertFalse($this->superAdmin->isReviewer());

        $this->actingAs($this->superAdmin)->get(route('documents.create'))
            ->assertRedirect(route('audit-trail.index'));
        $this->actingAs($this->superAdmin)->get(route('reviews.index'))
            ->assertRedirect(route('audit-trail.index'))
            ->assertSessionHas('error', 'Only reviewers have a Review queue.');
    }

    public function test_disabled_l1_is_not_offered_or_accepted_on_submit(): void
    {
        $this->l1b->update(['status' => User::STATUS_DISABLED]);

        $this->actingAs($this->source)->get(route('documents.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('firstReview.reviewers', 1)
                ->where('firstReview.reviewers.0.id', $this->l1->id));

        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/abc123/edit'],
            'first_reviewer_id' => $this->l1b->id,
        ])->assertSessionHasErrors(['first_reviewer_id' => 'Select a valid Immediate Supervisor (L1).']);

        $this->assertSame(0, Document::count());
    }

    public function test_disabled_l2_is_not_offered_or_accepted_on_forward(): void
    {
        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/abc123/edit'],
            'first_reviewer_id' => $this->l1->id,
        ])->assertSessionHasNoErrors();
        $document = Document::firstOrFail();

        $this->l2b->update(['status' => User::STATUS_DISABLED]);

        $this->actingAs($this->l1)->get(route('documents.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('review.l2Reviewers', 1)
                ->where('review.l2Reviewers.0.id', $this->l2->id));

        $this->actingAs($this->l1)->post(route('reviews.store', $document), [
            'action' => 'forward',
            'remarks' => 'Reviewed.',
            'l2_reviewer_id' => $this->l2b->id,
        ])->assertSessionHasErrors(['l2_reviewer_id' => 'The selected Section Head (L2) is no longer active. Please select another.']);

        $this->assertSame(Document::STATUS_PENDING_L1, $document->fresh()->status);
    }

    public function test_a_disabled_l3_is_not_picked_for_endorse(): void
    {
        $this->l3->update(['status' => User::STATUS_DISABLED]);

        $this->actingAs($this->source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/abc123/edit'],
            'first_reviewer_id' => $this->l1->id,
        ]);
        $document = Document::firstOrFail();

        $this->assertNull(app(WorkflowService::class)->divisionChiefFor($document, $this->l2));
    }
}
