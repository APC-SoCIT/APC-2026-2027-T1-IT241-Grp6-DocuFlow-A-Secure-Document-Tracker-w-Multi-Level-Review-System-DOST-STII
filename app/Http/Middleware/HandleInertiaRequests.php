<?php

namespace App\Http\Middleware;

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
                'user' => $request->user(),
            ],
            // The sidebar's sections for this role (route names, in order).
            'navigation' => fn () => $request->user()?->navigation() ?? [],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // A duplicate or "nothing changed" warning the submit and
                // resubmit forms ask the submitter to confirm.
                'submissionWarning' => fn () => $request->session()->get('submissionWarning'),
            ],
            // Drives the count bubble on the sidebar's Notifications item.
            'unreadNotifications' => fn () => $request->user()
                ? $request->user()->notifications()->where('is_read', false)->count()
                : 0,
        ];
    }
}
