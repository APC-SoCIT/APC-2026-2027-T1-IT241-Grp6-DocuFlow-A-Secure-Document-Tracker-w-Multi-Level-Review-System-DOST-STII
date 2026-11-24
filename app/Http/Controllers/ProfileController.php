<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * View Profile: read-only. Only the Super Admin can change an email
 * address, role or account status.
 */
class ProfileController extends Controller
{
    public function show(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Profile/Show', [
            'profile' => [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'super_admin_type' => $user->super_admin_type,
                'is_active' => $user->is_active,
            ],
        ]);
    }
}
