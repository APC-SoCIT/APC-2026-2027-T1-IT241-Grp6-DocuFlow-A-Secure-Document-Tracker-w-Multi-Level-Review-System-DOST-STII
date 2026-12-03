<?php

namespace App\Services;

use App\Exceptions\GoogleLoginFailed;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\NoticeExpiredSession;
use App\Models\AuditLog;
use App\Models\User;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Exception\ServerException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\User as GoogleUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Throwable;

/**
 * UC-01: Sign in with Google. Only the basic openid, email and profile scopes
 * are asked for, and no Google token is ever stored.
 */
class GoogleLoginService
{
    public const FAILED = "Signing in with Google didn't work. Please try again.";

    public const UNAVAILABLE = "Google sign-in isn't available right now. Please try again later.";

    public const NOT_REGISTERED = "This Google account isn't registered in DocuFlow. Please contact the Super Admin.";

    public const SESSION_ERROR = "DocuFlow couldn't start your session. Please try again.";

    private const SCOPES = ['openid', 'email', 'profile'];

    public function __construct(private AuditService $audit) {}

    /**
     * Send the person to Google.
     *
     * @throws GoogleLoginFailed
     */
    public function redirect(): RedirectResponse
    {
        $this->ensureConfigured();

        try {
            return Socialite::driver('google')->setScopes(self::SCOPES)->redirect();
        } catch (Throwable $e) {
            throw $this->failure($e, self::UNAVAILABLE);
        }
    }

    /**
     * Finish the sign-in when Google sends the person back. Null when they
     * cancelled at Google.
     *
     * @throws GoogleLoginFailed
     */
    public function handle(Request $request): ?User
    {
        if ($request->query('error') === 'access_denied') {
            return null;
        }

        $google = $this->googleUser($request);
        $email = strtolower(trim((string) $google->getEmail()));

        $user = User::whereRaw('lower(email) = ?', [$email])->first();

        if (! $user) {
            // Nothing from Google is saved: only the time and the action.
            $this->audit->record(AuditLog::LOGIN_BLOCKED, null);

            throw new GoogleLoginFailed(self::NOT_REGISTERED);
        }

        if (! $user->isActive()) {
            $this->audit->record(AuditLog::LOGIN_BLOCKED, $user, target: $user, details: 'The account is disabled.');

            throw new GoogleLoginFailed($user->isSuperAdmin()
                ? EnsureAccountIsActive::SUPER_ADMIN_DISABLED
                : EnsureAccountIsActive::DISABLED);
        }

        $this->startSession($request, $user, $google);

        return $user;
    }

    /**
     * Who signed in at Google, with an email address Google has verified.
     */
    private function googleUser(Request $request): GoogleUser
    {
        $this->ensureConfigured();

        if (! is_string($request->query('code')) || $request->query('code') === '') {
            throw new GoogleLoginFailed(self::FAILED);
        }

        try {
            $google = Socialite::driver('google')->user();
        } catch (NetworkException|ResponseTransferException|ServerException $e) {
            // No connection, a timeout, a cut-off answer, or an error at Google.
            throw $this->failure($e, self::UNAVAILABLE);
        } catch (Throwable $e) {
            throw $this->failure($e, self::FAILED);
        }

        if (($google->getRaw()['email_verified'] ?? false) !== true || blank($google->getEmail())) {
            throw new GoogleLoginFailed(self::FAILED);
        }

        return $google;
    }

    /**
     * Log in, all or nothing: a session that can't start leaves the account
     * and the audit trail as they were.
     */
    private function startSession(Request $request, User $user, GoogleUser $google): void
    {
        try {
            DB::transaction(function () use ($request, $user, $google) {
                $user->forceFill([
                    'full_name' => $this->name($google) ?? $user->full_name,
                    'profile_photo_url' => $this->photo($google) ?? $user->profile_photo_url,
                    'last_login_at' => now(),
                ])->save();
                $this->audit->record(AuditLog::LOGIN, $user);

                // Never "remember me": the session must always time out.
                Auth::login($user, false);
                $request->session()->regenerate();
            });
        } catch (Throwable $e) {
            Auth::guard('web')->forgetUser();
            rescue(fn () => $request->session()->invalidate(), report: false);

            throw $this->failure($e, self::SESSION_ERROR);
        }

        NoticeExpiredSession::rememberSignIn($user);
    }

    /**
     * Google's name, or null when there is none (or it can't be saved).
     */
    private function name(GoogleUser $google): ?string
    {
        $name = trim((string) $google->getName());

        return $name !== '' && mb_strlen($name) <= 150 ? $name : null;
    }

    /**
     * Google's photo, or null when there is none (or it can't be saved).
     */
    private function photo(GoogleUser $google): ?string
    {
        $url = trim((string) $google->getAvatar());

        return str_starts_with($url, 'https://') && strlen($url) <= 2048 ? $url : null;
    }

    private function ensureConfigured(): void
    {
        foreach (['client_id', 'client_secret', 'redirect'] as $key) {
            if (blank(config("services.google.{$key}"))) {
                throw new GoogleLoginFailed(self::UNAVAILABLE);
            }
        }
    }

    /**
     * Log what kind of error it was (never Google's answer itself).
     */
    private function failure(Throwable $e, string $message): GoogleLoginFailed
    {
        Log::warning('Google sign-in failed: '.$e::class);

        return new GoogleLoginFailed($message);
    }
}
