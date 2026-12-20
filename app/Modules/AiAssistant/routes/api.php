<?php

use App\Modules\AiAssistant\Http\Controllers\AdminAssistantController;
use App\Modules\AiAssistant\Http\Controllers\InternalAssistantController;
use App\Modules\AiAssistant\Http\Controllers\StoreAssistantController;
use Illuminate\Support\Facades\Route;

// Storefront chat widget (public).
Route::prefix('api/v1/store/assistant')
    ->middleware('api')
    ->name('v1.store.api.assistant.')
    ->group(function () {
        Route::get('/config', [StoreAssistantController::class, 'config'])->name('config');
        Route::post('/chat', [StoreAssistantController::class, 'chat'])->middleware('throttle:20,1')->name('chat');
    });

// Admin dashboard (employee session).
Route::prefix('api/v1/modules/ai-assistant')
    ->middleware(['api', 'web', 'auth:employee', 'guard.employee', 'employee.active'])
    ->name('api.v1.ai-assistant.')
    ->group(function () {
        Route::get('/settings', [AdminAssistantController::class, 'settings'])->name('settings');
        Route::put('/settings', [AdminAssistantController::class, 'updateSettings'])->name('settings.update');
        Route::post('/test-connection', [AdminAssistantController::class, 'testConnection'])->name('test-connection');
        Route::post('/playground', [AdminAssistantController::class, 'playground'])->name('playground');
        Route::get('/conversations', [AdminAssistantController::class, 'conversations'])->name('conversations');
        Route::get('/conversations/{conversation}', [AdminAssistantController::class, 'conversation'])->name('conversations.show');
        Route::get('/stats', [AdminAssistantController::class, 'stats'])->name('stats');

        // سالم: internal assistant of the admin and sales team (any active employee; access checked inside).
        Route::prefix('internal')->name('internal.')->group(function () {
            Route::get('/config', [InternalAssistantController::class, 'config'])->name('config');
            Route::post('/chat', [InternalAssistantController::class, 'chat'])->middleware('throttle:30,1')->name('chat');
            Route::get('/conversations', [InternalAssistantController::class, 'conversations'])->name('conversations');
            Route::get('/conversations/{sessionId}', [InternalAssistantController::class, 'conversation'])->whereUuid('sessionId')->name('conversations.show');
            Route::delete('/conversations/{sessionId}', [InternalAssistantController::class, 'destroyConversation'])->whereUuid('sessionId')->name('conversations.destroy');
            Route::get('/reports', [InternalAssistantController::class, 'reports'])->name('reports');
            Route::post('/reports', [InternalAssistantController::class, 'createReport'])->middleware('throttle:10,1')->name('reports.store');
            Route::get('/reports/{report}/download', [InternalAssistantController::class, 'download'])->name('reports.download');
            Route::post('/exports', [InternalAssistantController::class, 'createExport'])->middleware('throttle:10,1')->name('exports.store');
            Route::get('/briefing', [InternalAssistantController::class, 'briefing'])->name('briefing');
        });
    });
