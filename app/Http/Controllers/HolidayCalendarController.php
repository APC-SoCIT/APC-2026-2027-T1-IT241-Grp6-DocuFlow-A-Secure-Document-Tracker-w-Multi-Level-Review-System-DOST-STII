<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/**
 * Holiday Calendar (Super Admin).
 */
class HolidayCalendarController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/HolidayCalendar');
    }
}
