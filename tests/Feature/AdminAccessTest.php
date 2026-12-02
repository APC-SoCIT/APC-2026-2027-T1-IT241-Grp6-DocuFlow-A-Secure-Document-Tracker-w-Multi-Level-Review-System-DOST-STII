<?php

namespace Tests\Feature;

use App\Models\AiKnowledge;
use App\Models\Document;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The admin side is for the Super Admin only, and a disabled account is
 * signed out on its next action.
 */
class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_PAGES = ['audit-trail.index', 'users.index', 'holiday-calendar.index', 'ai-settings.index'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    public function test_the_super_admin_opens_every_admin_page(): void
    {
        $admin = $this->user('superadmin@docuflow.test');

        foreach (self::ADMIN_PAGES as $page) {
            $this->actingAs($admin)->get(route($page))->assertOk();
        }
    }

    public function test_everyone_else_gets_403_on_every_admin_route(): void
    {
        $adminRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('super_admin', $route->gatherMiddleware(), true));
        $this->assertGreaterThanOrEqual(count(self::ADMIN_PAGES), $adminRoutes->count());

        foreach (['source@docuflow.test', 'l1@docuflow.test', 'l2@docuflow.test', 'l3@docuflow.test'] as $email) {
            $user = $this->user($email);
            foreach ($adminRoutes as $route) {
                // A real record for each parameter, so only the role decides.
                $url = url(preg_replace_callback('/\{([^}]+)\}/', fn ($m) => (string) match ($m[1]) {
                    'holiday' => Holiday::value('id'),
                    'knowledge' => $this->knowledgeId(),
                    default => $user->id,
                }, $route->uri()));
                $method = strtolower($route->methods()[0]);
                $this->actingAs($user)->{$method}($url)->assertForbidden();
            }
        }
    }

    /**
     * An AI knowledge entry for the routes that need one.
     */
    private function knowledgeId(): int
    {
        if ($id = AiKnowledge::value('id')) {
            return $id;
        }

        // A reviewer marks their remarks on a Memo review.
        $source = $this->user('source@docuflow.test');
        $l1 = $this->user('l1@docuflow.test');
        $this->actingAs($source)->post(route('documents.store'), [
            'document_type' => 'Memo',
            'source_type' => 'link',
            'links' => ['https://docs.google.com/document/d/knowledge/edit'],
            'first_reviewer_id' => $l1->id,
        ]);
        $this->actingAs($l1)->post(route('reviews.store', Document::sole()), [
            'action' => 'return', 'remarks' => 'Cite the source.', 'mark_for_ai' => true,
        ]);

        return AiKnowledge::sole()->id;
    }

    public function test_a_disabled_account_is_signed_out_on_its_next_action(): void
    {
        $l1 = $this->user('l1@docuflow.test');
        $this->actingAs($l1)->get(route('reviews.index'))->assertOk();

        $l1->update(['status' => User::STATUS_DISABLED]);

        $this->get(route('reviews.index'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Your account is disabled. Please contact the Super Admin.']);
        $this->assertGuest();
    }

    public function test_a_disabled_super_admin_is_told_to_contact_dost_stii_it(): void
    {
        $admin = $this->user('superadmin@docuflow.test');
        $this->actingAs($admin);
        $admin->update(['status' => User::STATUS_DISABLED]);

        $this->get(route('audit-trail.index'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Your account is disabled. Please contact DOST-STII IT.']);
        $this->assertGuest();
    }

    public function test_a_role_change_shows_on_the_next_action(): void
    {
        $l1 = $this->user('l1@docuflow.test');
        $this->actingAs($l1)->get(route('documents.create'))->assertOk();

        $l1->update(['role_id' => Role::where('name', Role::DIVISION_CHIEF)->value('id')]);

        $this->get(route('documents.create'))->assertSessionHas('error');
    }
}
