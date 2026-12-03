<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditService;
use App\Services\GoogleLoginService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Socialite\Contracts\Factory;
use RuntimeException;
use Tests\TestCase;

/**
 * Sign in with Google, with Google's answers faked: nothing is sent to Google.
 */
class GoogleLoginTest extends TestCase
{
    use RefreshDatabase;

    private const PHOTO = 'https://photos.example.com/new.jpg';

    private User $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->source = User::where('email', 'source@docuflow.test')->firstOrFail();
        $this->source->update(['profile_photo_url' => 'https://photos.example.com/saved.jpg']);
        $this->google([]);
    }

    /** What Google answers, in order. */
    private function google(array $answers): void
    {
        config(['services.google.guzzle' => ['handler' => HandlerStack::create(new MockHandler($answers))]]);
        $this->newRequest();
    }

    /** Socialite keeps its driver for the whole test; a real request has its own. */
    private function newRequest(): void
    {
        app(Factory::class)->forgetDrivers();
    }

    private function profile(array $profile): array
    {
        return [
            new Response(200, [], json_encode(['access_token' => 'secret-token', 'expires_in' => 3600])),
            new Response(200, [], json_encode([
                'sub' => '1',
                'email' => 'source@docuflow.test',
                'email_verified' => true,
                'name' => 'Raniel From Google',
                'picture' => self::PHOTO,
                ...$profile,
            ])),
        ];
    }

    /** Go to Google, and come back with these answers waiting. */
    private function signIn(array $answers, array $query = []): TestResponse
    {
        $this->google($answers);
        $this->get(route('auth.google'))->assertRedirectContains('https://accounts.google.com/');
        $this->newRequest();

        return $this->get(route('auth.google.callback', [
            'code' => 'a-code',
            'state' => session('state'),
            ...$query,
        ]));
    }

    private function assertBlocked(TestResponse $response, string $message): void
    {
        $response->assertRedirect(route('login'))->assertSessionHasErrors(['google' => $message]);
        $this->assertGuest();
    }

    public function test_google_is_only_asked_for_the_basic_scopes(): void
    {
        parse_str(parse_url($this->get(route('auth.google'))->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame('openid email profile', $query['scope']);
        $this->assertSame('test-client', $query['client_id']);
        $this->assertSame('http://localhost/auth/google/callback', $query['redirect_uri']);
    }

    public function test_a_registered_active_account_signs_in_whatever_the_letter_case(): void
    {
        $this->signIn($this->profile(['email' => 'Source@DocuFlow.test']))->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($this->source);
        $user = $this->source->fresh();
        $this->assertSame(['source@docuflow.test', 'Raniel From Google', self::PHOTO], [$user->email, $user->full_name, $user->profile_photo_url]);
        $this->assertNotNull($user->last_login_at);
        $this->assertNull($user->remember_token);

        $row = AuditLog::sole();
        $this->assertSame([AuditLog::LOGIN, $user->id, $user->role_id], [$row->action, $row->actor_id, $row->actor_role_id]);

        $this->assertStringNotContainsString('secret-token', json_encode(session()->all()).json_encode($user->getAttributes()));
    }

    public function test_each_role_lands_on_its_main_page(): void
    {
        $pages = ['source' => 'documents.index', 'l1' => 'reviews.index', 'l2' => 'reviews.index', 'l3' => 'reviews.index', 'superadmin' => 'audit-trail.index'];

        foreach ($pages as $name => $page) {
            $this->signIn($this->profile(['email' => "{$name}@docuflow.test"]))->assertRedirect('/dashboard');
            $this->get('/dashboard')->assertRedirect(route($page));
            $this->post(route('logout'));
        }
    }

    public function test_the_session_id_changes_and_the_page_asked_for_opens(): void
    {
        $this->get(route('profile'))->assertRedirect(route('login'));
        $before = session()->getId();

        $this->signIn($this->profile([]))->assertRedirect(route('profile'));

        $this->assertNotSame($before, session()->getId());
    }

    public function test_the_saved_name_and_photo_stay_when_google_sends_none_or_too_long_ones(): void
    {
        $unusable = [
            ['name' => null, 'picture' => null],
            ['name' => '  ', 'picture' => ''],
            ['name' => str_repeat('a', 151), 'picture' => 'https://x/'.str_repeat('a', 2048)],
        ];

        foreach ($unusable as $profile) {
            $this->signIn($this->profile($profile));
            $this->assertAuthenticatedAs($this->source);
            $user = $this->source->fresh();
            $this->assertSame(['Raniel Dela Cruz', 'https://photos.example.com/saved.jpg'], [$user->full_name, $user->profile_photo_url]);
            $this->post(route('logout'));
        }
    }

    public function test_an_unknown_email_is_blocked_and_nothing_from_google_is_saved(): void
    {
        $users = User::orderBy('id')->get()->toArray();

        $this->assertBlocked(
            $this->signIn($this->profile(['email' => 'stranger@example.com', 'name' => 'A Stranger'])),
            "This Google account isn't registered in DocuFlow. Please contact the Super Admin.",
        );

        $this->assertSame($users, User::orderBy('id')->get()->toArray());
        $row = AuditLog::sole();
        $this->assertSame(
            [AuditLog::LOGIN_BLOCKED, null, null, null, null, null, null],
            [$row->action, $row->actor_id, $row->actor_role_id, $row->target_user_id, $row->details, $row->old_values, $row->new_values],
        );
    }

    public function test_a_disabled_account_is_blocked(): void
    {
        $this->source->update(['status' => User::STATUS_DISABLED]);
        $before = $this->source->fresh()->toArray();

        $this->assertBlocked($this->signIn($this->profile([])), 'Your account is disabled. Please contact the Super Admin.');

        $this->assertSame($before, $this->source->fresh()->toArray());
        $row = AuditLog::sole();
        $this->assertSame([AuditLog::LOGIN_BLOCKED, $this->source->id], [$row->action, $row->target_user_id]);
    }

    public function test_a_disabled_super_admin_is_blocked(): void
    {
        $this->assertBlocked(
            $this->signIn($this->profile(['email' => 'backupadmin@docuflow.test'])),
            'Your account is disabled. Please contact DOST-STII IT.',
        );
    }

    public function test_cancelling_at_google_goes_back_to_login_without_a_message(): void
    {
        $this->get(route('auth.google.callback', ['error' => 'access_denied']))
            ->assertRedirect(route('login'))
            ->assertSessionHasNoErrors();
        $this->assertGuest();
        $this->assertDatabaseEmpty('audit_logs');
    }

    public function test_a_sign_in_that_fails_says_so(): void
    {
        $badCode = new Response(400, [], json_encode(['error' => 'invalid_grant']));

        $this->assertBlocked($this->signIn($this->profile([]), ['state' => 'wrong']), GoogleLoginService::FAILED);
        $this->assertBlocked($this->signIn([$badCode]), GoogleLoginService::FAILED);
        $this->assertBlocked($this->signIn($this->profile(['email_verified' => false])), GoogleLoginService::FAILED);
        $this->assertBlocked($this->signIn($this->profile(['email_verified' => null])), GoogleLoginService::FAILED);
        $this->assertBlocked($this->signIn($this->profile(['email' => null])), GoogleLoginService::FAILED);
        $this->assertBlocked($this->signIn([new Response(200, [], 'not json'), new Response(200, [], 'not json')]), GoogleLoginService::FAILED);
        $this->assertBlocked($this->get(route('auth.google.callback')), GoogleLoginService::FAILED);
        $this->assertBlocked($this->get(route('auth.google.callback', ['error' => 'server_error'])), GoogleLoginService::FAILED);
        $this->assertDatabaseEmpty('audit_logs');
    }

    public function test_google_being_unreachable_says_so(): void
    {
        $down = new ConnectException('Timed out', new GuzzleRequest('POST', 'https://example.com'));
        $slow = new NetworkTimeoutException('Timed out', new GuzzleRequest('POST', 'https://example.com'));

        $this->assertBlocked($this->signIn([$down]), GoogleLoginService::UNAVAILABLE);
        $this->assertBlocked($this->signIn([$slow]), GoogleLoginService::UNAVAILABLE);
        $this->assertBlocked($this->signIn([new Response(503)]), GoogleLoginService::UNAVAILABLE);

        config(['services.google.client_id' => null]);
        $this->assertBlocked($this->get(route('auth.google')), GoogleLoginService::UNAVAILABLE);
    }

    public function test_a_session_that_cannot_start_leaves_the_account_as_it_was(): void
    {
        $before = $this->source->fresh()->toArray();
        $this->mock(AuditService::class)->shouldReceive('record')->andThrow(new RuntimeException('database is down'));

        $this->assertBlocked($this->signIn($this->profile([])), "DocuFlow couldn't start your session. Please try again.");

        $this->assertSame($before, $this->source->fresh()->toArray());
        $this->assertDatabaseEmpty('audit_logs');
    }

    public function test_a_signed_in_account_is_not_sent_to_google_again(): void
    {
        $this->actingAs($this->source)->get(route('auth.google'))->assertRedirect(route('dashboard'));
    }

    public function test_the_demo_login_can_be_turned_off(): void
    {
        $login = ['email' => 'source@docuflow.test', 'password' => 'password'];

        config(['docuflow.demo_login' => false]);
        $this->get(route('login'))->assertInertia(fn (AssertableInertia $page) => $page->component('Auth/Login')->where('demoLogin', false));
        $this->post(route('login'), $login)->assertNotFound();
        $this->assertGuest();

        config(['docuflow.demo_login' => true]);
        $this->get(route('login'))->assertInertia(fn (AssertableInertia $page) => $page->where('demoLogin', true));
        $this->post(route('login'), $login);
        $this->assertAuthenticatedAs($this->source);
    }
}
