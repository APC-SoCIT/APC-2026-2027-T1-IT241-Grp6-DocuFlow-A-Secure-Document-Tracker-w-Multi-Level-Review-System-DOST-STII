<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/**
 * User Accounts (Super Admin).
 */
class UserAccountController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/Users/Index');
    }
}
