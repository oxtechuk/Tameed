<?php

use App\Modules\MobileApp\Http\Controllers\AccountController;
use App\Modules\MobileApp\Http\Controllers\AdminMobileController;
use App\Modules\MobileApp\Http\Controllers\AppController;
use App\Modules\MobileApp\Http\Controllers\AuthController;
use App\Modules\MobileApp\Http\Middleware\AuthenticateMobileCustomer;
use Illuminate\Support\Facades\Route;

/*
| Mobile app API (Expo / React Native). Stateless: no session or cookies.
| Headers the app sends on every request: Accept: application/json, Accept-Language: ar|en,
| X-Device-Id: <uuid>, X-Platform: ios|android, X-App-Version: 1.0.0, and Authorization: Bearer <token> once logged in.
| The car catalog (cars, filters, details, brands, offers, calculator, blog) is the store API: /api/v1/store/*.
*/
Route::prefix('api/v1/mobile')
    ->middleware('api')
    ->name('v1.mobile.')
    ->group(function () {
        Route::middleware(AuthenticateMobileCustomer::class.':optional')->group(function () {
            Route::get('/config', [AppController::class, 'config'])->name('config');
            Route::get('/home', [AppController::class, 'home'])->middleware('cache.public:60')->name('home');
            Route::get('/banners', [AppController::class, 'banners'])->middleware('cache.public:60')->name('banners');
            Route::get('/sections/{section}', [AppController::class, 'section'])->middleware('cache.public:60')->name('sections.show');
            Route::post('/devices', [AppController::class, 'registerDevice'])->middleware('throttle:30,1')->name('devices.register');
            Route::post('/analytics/events', [AppController::class, 'collect'])->middleware('throttle:120,1')->name('analytics.events');
        });

        Route::post('/auth/otp/send', [AuthController::class, 'sendCode'])->middleware('throttle:otp')->name('auth.otp.send');
        Route::post('/auth/otp/verify', [AuthController::class, 'verify'])->middleware('throttle:otp-verify')->name('auth.otp.verify');

        Route::middleware(AuthenticateMobileCustomer::class)->group(function () {
            Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
            Route::get('/me', [AccountController::class, 'me'])->name('me');
            Route::put('/me', [AccountController::class, 'update'])->name('me.update');
            Route::delete('/me', [AccountController::class, 'destroy'])->name('me.destroy');
            Route::get('/me/favorites', [AccountController::class, 'favorites'])->name('favorites.index');
            Route::post('/me/favorites/{car}', [AccountController::class, 'addFavorite'])->name('favorites.store');
            Route::delete('/me/favorites/{car}', [AccountController::class, 'removeFavorite'])->name('favorites.destroy');
            Route::get('/me/bookings', [AccountController::class, 'bookings'])->name('bookings.index');
            Route::post('/me/bookings', [AccountController::class, 'storeBooking'])->middleware('throttle:public-forms')->name('bookings.store');
        });
    });

// Admin dashboard (employee session).
Route::prefix('api/v1/modules/mobile-app')
    ->middleware(['api', 'web', 'auth:employee', 'guard.employee', 'employee.active'])
    ->name('api.v1.mobile-app.')
    ->group(function () {
        Route::get('/settings', [AdminMobileController::class, 'settings'])->name('settings');
        Route::put('/settings', [AdminMobileController::class, 'updateSettings'])->name('settings.update');
        Route::get('/stats', [AdminMobileController::class, 'stats'])->name('stats');
        Route::get('/customers', [AdminMobileController::class, 'customers'])->name('customers');
        Route::get('/customers/{customer}', [AdminMobileController::class, 'customer'])->name('customers.show');
        Route::put('/customers/{customer}', [AdminMobileController::class, 'updateCustomer'])->name('customers.update');
        Route::get('/banners', [AdminMobileController::class, 'banners'])->name('banners');
        Route::post('/banners', [AdminMobileController::class, 'storeBanner'])->name('banners.store');
        Route::put('/banners/reorder', [AdminMobileController::class, 'reorderBanners'])->name('banners.reorder');
        Route::match(['put', 'post'], '/banners/{banner}', [AdminMobileController::class, 'updateBanner'])->name('banners.update');
        Route::delete('/banners/{banner}', [AdminMobileController::class, 'destroyBanner'])->name('banners.destroy');
        Route::get('/featured', [AdminMobileController::class, 'featured'])->name('featured');
        Route::put('/featured/{section}', [AdminMobileController::class, 'updateFeatured'])->name('featured.update');
        Route::get('/cars', [AdminMobileController::class, 'searchCars'])->name('cars');
    });
