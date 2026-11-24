<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells someone their session expired. When a session expires its data is
 * gone, so a separate cookie remembers that this browser was signed in: set
 * at login, cleared at logout. A request from a guest that still carries it
 * means the session ran out. It is recorded once (session_expired), and the
 * login page says "Your session has expired."
 */
class NoticeExpiredSession
{
    public const COOKIE = 'docuflow_signed_in';

    public const MESSAGE = 'Your session has expired.';

    // Long enough to outlast any session.
    public const COOKIE_MINUTES = 60 * 24 * 30;

    public function __construct(private AuditService $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check() && $request->cookie(self::COOKIE)) {
            $this->expired($request);
        }

        return $next($request);
    }

    /**
     * Record the expiry, forget the cookie, and leave the message for the
     * login page: for this request when it is the login page, otherwise for
     * the next one (the redirect to login).
     */
    public function expired(Request $request): void
    {
        // Once per request, whichever of this middleware or the 419 handler gets there first.
        if ($request->attributes->get('docuflow.session_expired')) {
            return;
        }
        $request->attributes->set('docuflow.session_expired', true);

        $user = User::find((int) $request->cookie(self::COOKIE));
        $this->audit->record(AuditLog::SESSION_EXPIRED, $user);
        Cookie::queue(Cookie::forget(self::COOKIE));

        if ($request->routeIs('login')) {
            $request->session()->now('status', self::MESSAGE);
        } else {
            $request->session()->flash('status', self::MESSAGE);
        }
    }

    public static function rememberSignIn(User $user): void
    {
        Cookie::queue(self::COOKIE, (string) $user->id, self::COOKIE_MINUTES);
    }

    public static function forgetSignIn(): void
    {
        Cookie::queue(Cookie::forget(self::COOKIE));
    }
}
