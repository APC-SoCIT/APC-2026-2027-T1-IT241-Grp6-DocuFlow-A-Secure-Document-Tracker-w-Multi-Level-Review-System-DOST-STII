<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Middleware\EnsureDemoLogin;
use Illuminate\Support\Facades\Route;

// No registration or password reset: the Super Admin adds accounts, and they
// sign in with Google.
Route::middleware('guest')->group(function () {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::get('auth/google', [GoogleLoginController::class, 'redirect'])
        ->name('auth.google');
    Route::get('auth/google/callback', [GoogleLoginController::class, 'callback'])
        ->name('auth.google.callback');

    Route::post('login', [AuthenticatedSessionController::class, 'store'])
        ->middleware(EnsureDemoLogin::class);
});

Route::middleware('auth')->group(function () {
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');
});
