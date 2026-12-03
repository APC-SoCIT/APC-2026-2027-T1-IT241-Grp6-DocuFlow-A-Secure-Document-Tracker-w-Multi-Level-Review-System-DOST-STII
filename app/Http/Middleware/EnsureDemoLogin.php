<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Email and password login only exists while the demo login is on.
 */
class EnsureDemoLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('docuflow.demo_login'), 404);

        return $next($request);
    }
}
