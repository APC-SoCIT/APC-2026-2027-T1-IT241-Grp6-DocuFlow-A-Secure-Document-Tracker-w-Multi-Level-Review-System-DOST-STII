<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/**
 * Audit Trail (Super Admin).
 */
class AuditTrailController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/AuditTrail');
    }
}
