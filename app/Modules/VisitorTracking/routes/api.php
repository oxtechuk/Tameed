<?php

use App\Modules\VisitorTracking\Http\Controllers\AdminTrackingController;
use App\Modules\VisitorTracking\Http\Controllers\StoreTrackingController;
use Illuminate\Support\Facades\Route;

// Storefront scripts (no middleware: no session or cookies on the response; long cache with ?v=).
// Under /api so the storefront SPA catch-all route never shadows it.
Route::get('/api/v1/store/tracking/{file}', [StoreTrackingController::class, 'script'])
    ->where('file', '[a-z]+\.js')
    ->name('visitor-tracking.script');

// Storefront (public).
Route::prefix('api/v1/store/tracking')
    ->middleware('api')
    ->name('v1.store.api.tracking.')
    ->group(function () {
        Route::get('/config', [StoreTrackingController::class, 'config'])->middleware('cache.public:300')->name('config');
        Route::post('/consent', [StoreTrackingController::class, 'consent'])->middleware('throttle:30,1')->name('consent');
        Route::post('/collect', [StoreTrackingController::class, 'collect'])->middleware('throttle:120,1')->name('collect');
        Route::post('/identify', [StoreTrackingController::class, 'identify'])->middleware('throttle:10,1')->name('identify');
    });

// Admin dashboard (employee session).
Route::prefix('api/v1/modules/visitor-tracking')
    ->middleware(['api', 'web', 'auth:employee', 'guard.employee', 'employee.active'])
    ->name('api.v1.visitor-tracking.')
    ->group(function () {
        Route::get('/settings', [AdminTrackingController::class, 'settings'])->name('settings');
        Route::put('/settings', [AdminTrackingController::class, 'updateSettings'])->name('settings.update');
        Route::get('/stats', [AdminTrackingController::class, 'stats'])->name('stats');
        Route::get('/visitors', [AdminTrackingController::class, 'visitors'])->name('visitors');
        Route::get('/visitors/{visitor}', [AdminTrackingController::class, 'visitor'])->name('visitors.show');
        Route::get('/leads/{lead}/journey', [AdminTrackingController::class, 'leadJourney'])->name('leads.journey');
    });
