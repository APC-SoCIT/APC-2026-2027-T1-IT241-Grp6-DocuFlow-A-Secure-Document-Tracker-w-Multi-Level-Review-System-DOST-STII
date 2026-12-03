<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => fn () => $this->user($request->user()),
            ],
            // The sidebar's sections for this role (route names, in order).
            'navigation' => fn () => $request->user()?->navigation() ?? [],
            // Shown as a toast: the first line is bold, the rest is smaller.
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'info' => fn () => $request->session()->get('info'),
                'error' => fn () => $request->session()->get('error'),
                // A duplicate or "nothing changed" warning the submit and
                // resubmit forms ask the submitter to confirm.
                'submissionWarning' => fn () => $request->session()->get('submissionWarning'),
            ],
            // Drives the count bubble on the sidebar's Notifications item.
            'unreadNotifications' => fn () => $request->user()
                ? $request->user()->notifications()->shownInSystem()->whereNull('read_at')->count()
                : 0,
        ];
    }

    /**
     * The signed-in account as every page sees it.
     *
     * @return array<string, mixed>|null
     */
    private function user(?User $user): ?array
    {
        return $user ? [
            'id' => $user->id,
            'name' => $user->full_name,
            'email' => $user->email,
            'role' => $user->roleName(),
            'role_label' => $user->roleLabel(),
            'profile_photo_url' => $user->profile_photo_url,
        ] : null;
    }
}
