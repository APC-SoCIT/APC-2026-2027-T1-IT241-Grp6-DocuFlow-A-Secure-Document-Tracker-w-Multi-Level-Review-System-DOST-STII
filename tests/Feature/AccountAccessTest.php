<?php

namespace Tests\Feature;

use App\Http\Middleware\NoticeExpiredSession;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The privacy notice, View Profile, logging out, and an expired session.
 */
class AccountAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
    }

    public function test_the_privacy_notice_is_open_without_logging_in(): void
    {
        $this->get(route('privacy'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Privacy'));

        $this->actingAs($this->source)->get(route('privacy'))->assertOk();
    }

    public function test_the_profile_shows_who_you_are_read_only(): void
    {
        $this->actingAs($this->source)->get(route('profile'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Profile/Show')
                ->where('profile.name', $this->source->full_name)
                ->where('profile.email', $this->source->email)
                ->where('profile.role', Role::DOCUMENT_SOURCE)
                ->where('profile.role_label', 'Document Source')
                ->where('profile.status', User::STATUS_ACTIVE)
                ->where('profile.profile_photo_url', null));

        $admin = User::where('email', 'superadmin@docuflow.test')->firstOrFail();
        $this->actingAs($admin)->get(route('profile'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('profile.role', Role::SUPER_ADMIN)
                ->where('profile.super_admin_type', User::SUPER_ADMIN_PRIMARY));
    }

    public function test_the_profile_needs_a_login(): void
    {
        $this->get(route('profile'))->assertRedirect(route('login'));
    }

    public function test_logging_in_and_out_sets_and_clears_the_signed_in_cookie(): void
    {
        $this->post(route('login'), ['email' => $this->source->email, 'password' => 'password'])
            ->assertCookie(NoticeExpiredSession::COOKIE, (string) $this->source->id);

        $this->post(route('logout'))->assertCookieExpired(NoticeExpiredSession::COOKIE);
        $this->assertSame([AuditLog::LOGIN, AuditLog::LOGOUT], AuditLog::orderBy('id')->pluck('action')->all());
    }

    public function test_an_expired_session_sends_you_to_log_in_with_a_message(): void
    {
        // A guest whose browser was signed in: the session ran out.
        $this->withCookie(NoticeExpiredSession::COOKIE, (string) $this->source->id)
            ->get(route('documents.index'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Your session has expired.')
            ->assertCookieExpired(NoticeExpiredSession::COOKIE);

        $row = AuditLog::where('action', AuditLog::SESSION_EXPIRED)->sole();
        $this->assertSame($this->source->id, $row->actor_id);

        // The login page shows it.
        $this->get(route('login'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('status', 'Your session has expired.'));
    }

    public function test_opening_the_login_page_after_it_expired_shows_the_message_too(): void
    {
        $this->withCookie(NoticeExpiredSession::COOKIE, (string) $this->source->id)
            ->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('status', 'Your session has expired.'));

        $this->assertSame(1, AuditLog::where('action', AuditLog::SESSION_EXPIRED)->count());
    }

    public function test_a_guest_who_never_logged_in_gets_no_message(): void
    {
        $this->get(route('documents.index'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing('status');

        $this->assertSame(0, AuditLog::where('action', AuditLog::SESSION_EXPIRED)->count());
    }

    public function test_a_form_sent_after_the_session_expired_goes_to_log_in(): void
    {
        // A CSRF failure (419): what an expired session does to a form.
        Route::middleware('web')->post('/_test/expired-form', fn () => throw new TokenMismatchException);

        $this->withCookie(NoticeExpiredSession::COOKIE, (string) $this->source->id)
            ->post('/_test/expired-form')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Your session has expired.');

        $this->assertSame(1, AuditLog::where('action', AuditLog::SESSION_EXPIRED)->count());
    }

    public function test_a_live_session_is_left_alone(): void
    {
        $this->actingAs($this->source)
            ->withCookie(NoticeExpiredSession::COOKIE, (string) $this->source->id)
            ->get(route('documents.index'))
            ->assertOk();

        $this->assertSame(0, AuditLog::where('action', AuditLog::SESSION_EXPIRED)->count());
    }
}
