<?php

use App\Http\Controllers\AiSettingsController;
use App\Http\Controllers\AuditTrailController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\HolidayCalendarController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SubmissionController;
use App\Http\Controllers\UserAccountController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Guests are sent to login by the auth middleware; signed-in users to their home screen.
Route::redirect('/', '/dashboard');

// The privacy notice, linked from the login page: open to everyone.
Route::inertia('/privacy', 'Privacy')->name('privacy');

// Login lands here; send each role to its home screen.
Route::get('/dashboard', function (Request $request) {
    return redirect()->route($request->user()->homeRoute());
})->middleware('auth')->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/documents', [DocumentController::class, 'index'])
        ->name('documents.index');
    Route::get('/documents/search', [DocumentController::class, 'search'])
        ->name('documents.search');
    Route::get('/documents/create', [SubmissionController::class, 'create'])
        ->name('documents.create');
    Route::post('/documents', [SubmissionController::class, 'store'])
        ->name('documents.store');
    Route::get('/documents/{document}', [DocumentController::class, 'show'])
        ->name('documents.show');
    Route::get('/attachments/{attachment}/view', [DocumentController::class, 'viewAttachment'])
        ->name('attachments.view');
    Route::get('/attachments/{attachment}/download', [DocumentController::class, 'downloadAttachment'])
        ->name('attachments.download');
    Route::post('/documents/{document}/reviews', [ReviewController::class, 'store'])
        ->name('reviews.store');
    Route::get('/documents/{document}/resubmit', [SubmissionController::class, 'editResubmission'])
        ->name('documents.resubmit.edit');
    Route::post('/documents/{document}/resubmit', [SubmissionController::class, 'resubmit'])
        ->name('documents.resubmit');
    Route::post('/documents/{document}/cancel', [SubmissionController::class, 'cancel'])
        ->name('documents.cancel');
    Route::post('/documents/{document}/changes-completed', [SubmissionController::class, 'markChangesCompleted'])
        ->name('documents.changes-completed');
    Route::get('/documents/{document}/edit-cancelled', [SubmissionController::class, 'editCancelled'])
        ->name('documents.cancelled.edit');
    Route::post('/documents/{document}/edit-cancelled', [SubmissionController::class, 'updateCancelled'])
        ->name('documents.cancelled.update');
    Route::get('/profile', [ProfileController::class, 'show'])
        ->name('profile');
    Route::get('/review-queue', [DocumentController::class, 'reviewQueue'])
        ->name('reviews.index');
    Route::get('/all-documents', [DocumentController::class, 'all'])
        ->name('documents.all');
    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');
    Route::get('/notifications/recent', [NotificationController::class, 'recent'])
        ->name('notifications.recent');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])
        ->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])
        ->name('notifications.read');

    // The admin side: Super Admin only.
    Route::middleware('super_admin')->group(function () {
        Route::get('/audit-trail', [AuditTrailController::class, 'index'])
            ->name('audit-trail.index');
        Route::get('/audit-trail/export', [AuditTrailController::class, 'export'])
            ->name('audit-trail.export');
        Route::get('/users', [UserAccountController::class, 'index'])
            ->name('users.index');
        Route::post('/users', [UserAccountController::class, 'store'])
            ->name('users.store');
        Route::put('/users/{user}', [UserAccountController::class, 'update'])
            ->name('users.update');
        Route::post('/users/{user}/disable', [UserAccountController::class, 'disable'])
            ->name('users.disable');
        Route::post('/users/{user}/reactivate', [UserAccountController::class, 'reactivate'])
            ->name('users.reactivate');
        Route::post('/users/{user}/role', [UserAccountController::class, 'changeRole'])
            ->name('users.role');
        Route::post('/users/{user}/oic', [UserAccountController::class, 'assignOic'])
            ->name('users.oic');
        Route::post('/users/{user}/oic/end', [UserAccountController::class, 'endOic'])
            ->name('users.oic.end');
        Route::get('/holiday-calendar', [HolidayCalendarController::class, 'index'])
            ->name('holiday-calendar.index');
        Route::post('/holiday-calendar', [HolidayCalendarController::class, 'store'])
            ->name('holiday-calendar.store');
        Route::put('/holiday-calendar/{holiday}', [HolidayCalendarController::class, 'update'])
            ->name('holiday-calendar.update');
        Route::delete('/holiday-calendar/{holiday}', [HolidayCalendarController::class, 'destroy'])
            ->name('holiday-calendar.destroy');
        Route::post('/working-days', [HolidayCalendarController::class, 'workingDays'])
            ->name('working-days.update');
        Route::get('/ai-settings', [AiSettingsController::class, 'index'])
            ->name('ai-settings.index');
        Route::post('/ai-settings/types', [AiSettingsController::class, 'saveTypes'])
            ->name('ai-settings.types');
        Route::post('/ai-settings/turn-on', [AiSettingsController::class, 'turnOn'])
            ->name('ai-settings.turn-on');
        Route::post('/ai-settings/turn-off', [AiSettingsController::class, 'turnOff'])
            ->name('ai-settings.turn-off');
        Route::post('/ai-knowledge/{knowledge}/approve', [AiSettingsController::class, 'approve'])
            ->name('ai-knowledge.approve');
        Route::post('/ai-knowledge/{knowledge}/reject', [AiSettingsController::class, 'reject'])
            ->name('ai-knowledge.reject');
        Route::put('/ai-knowledge/{knowledge}', [AiSettingsController::class, 'update'])
            ->name('ai-knowledge.update');
        Route::post('/ai-knowledge/{knowledge}/disable', [AiSettingsController::class, 'disable'])
            ->name('ai-knowledge.disable');
        Route::post('/ai-knowledge/{knowledge}/enable', [AiSettingsController::class, 'enable'])
            ->name('ai-knowledge.enable');
    });
});

require __DIR__.'/auth.php';
