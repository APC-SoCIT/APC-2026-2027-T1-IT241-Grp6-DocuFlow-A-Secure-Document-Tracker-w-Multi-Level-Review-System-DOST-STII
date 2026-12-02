<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/**
 * AI Settings (Super Admin).
 */
class AiSettingsController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/AiSettings');
    }
}
