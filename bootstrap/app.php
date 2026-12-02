<?php

use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\NoticeExpiredSession;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Railway terminates HTTPS at its proxy; trust it so generated URLs use https.
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [
            NoticeExpiredSession::class,
            // A disabled account is signed out on its next action.
            EnsureAccountIsActive::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
        // Before the auth check, which would otherwise send the guest to log
        // in before the expiry is noticed.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: NoticeExpiredSession::class,
        );

        $middleware->alias([
            'super_admin' => EnsureSuperAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A form sent after the session expired fails the CSRF check (419)
        // before anything else runs: send the person to log in again instead.
        // (Laravel has turned the TokenMismatchException into a 419 by now.)
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419 || ! $e->getPrevious() instanceof TokenMismatchException) {
                return null;
            }
            if (Auth::check()) {
                return null; // a stale page in a live session: the usual 419
            }
            if ($request->cookie(NoticeExpiredSession::COOKIE)) {
                app(NoticeExpiredSession::class)->expired($request);
            } else {
                $request->session()->flash('status', NoticeExpiredSession::MESSAGE);
            }

            return redirect()->guest(route('login'));
        });
    })->create();
