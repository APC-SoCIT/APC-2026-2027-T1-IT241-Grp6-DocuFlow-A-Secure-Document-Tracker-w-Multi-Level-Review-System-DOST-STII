<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * An account disabled while signed in is signed out on its next action, and
 * told why on the login page.
 */
class EnsureAccountIsActive
{
    public const DISABLED = 'Your account is disabled. Please contact the Super Admin.';

    public const SUPER_ADMIN_DISABLED = 'Your account is disabled. Please contact DOST-STII IT.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->isActive()) {
            $message = $user->isSuperAdmin() ? self::SUPER_ADMIN_DISABLED : self::DISABLED;

            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            NoticeExpiredSession::forgetSignIn();

            return redirect()->route('login')->withErrors(['email' => $message]);
        }

        return $next($request);
    }
}
