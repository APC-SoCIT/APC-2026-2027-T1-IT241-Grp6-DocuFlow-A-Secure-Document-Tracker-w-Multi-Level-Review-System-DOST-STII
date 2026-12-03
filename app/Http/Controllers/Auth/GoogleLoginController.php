<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\GoogleLoginFailed;
use App\Http\Controllers\Controller;
use App\Services\GoogleLoginService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse as GoogleRedirect;

class GoogleLoginController extends Controller
{
    public function __construct(private GoogleLoginService $google) {}

    /**
     * Send the person to Google.
     */
    public function redirect(): GoogleRedirect
    {
        try {
            return $this->google->redirect();
        } catch (GoogleLoginFailed $e) {
            return $this->backToLogin($e);
        }
    }

    /**
     * Google sends the person back here.
     */
    public function callback(Request $request): RedirectResponse
    {
        try {
            $user = $this->google->handle($request);
        } catch (GoogleLoginFailed $e) {
            return $this->backToLogin($e);
        }

        return $user
            ? redirect()->intended(route('dashboard', absolute: false))
            : redirect()->route('login');
    }

    private function backToLogin(GoogleLoginFailed $e): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['google' => $e->getMessage()]);
    }
}
