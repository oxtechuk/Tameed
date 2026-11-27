<?php

use App\Http\Controllers\AdminSpaController;
use App\Http\Controllers\LanguageController;
use App\Http\Controllers\Store\SitemapController;
use App\Http\Controllers\Store\StoreSpaController;
use Illuminate\Support\Facades\Route;

// =============================================
//  Language Switcher & SEO
// =============================================
Route::get('/lang/{lang}', [LanguageController::class, 'switchLang'])->name('lang.switch');
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::get('/llms.txt', [SitemapController::class, 'llms'])->name('llms');

// =============================================
//  React Storefront SPA (with Server-Side Meta & HTTP 404)
// =============================================
Route::get('/', [StoreSpaController::class, 'home'])->name('store.home');
Route::get('/cars', [StoreSpaController::class, 'cars'])->name('store.cars');

Route::get('/cars-catalog', function () {
    return redirect()->route('store.cars');
})->name('store.cars.index');

Route::get('/cars/{slug}', [StoreSpaController::class, 'car'])->name('store.cars.show');
Route::get('/offers', [StoreSpaController::class, 'offers'])->name('store.offers');
Route::get('/about', [StoreSpaController::class, 'about'])->name('store.about');
Route::get('/contact', [StoreSpaController::class, 'contact'])->name('store.contact');
Route::get('/blog', [StoreSpaController::class, 'blogIndex'])->name('store.blog');
Route::get('/blog/{slug}', [StoreSpaController::class, 'blogShow'])->name('store.blog.show');
Route::get('/finance-calculator', [StoreSpaController::class, 'financeCalculator'])->name('store.finance-calculator');
Route::get('/request-car', [StoreSpaController::class, 'requestCar'])->name('store.request-car');
Route::get('/brands', [StoreSpaController::class, 'brands'])->name('store.brands');
Route::get('/brands/{brandSlug}', [StoreSpaController::class, 'brand'])->name('store.brands.show');
Route::get('/compare', [StoreSpaController::class, 'compare'])->name('store.compare');
Route::get('/terms', [StoreSpaController::class, 'terms'])->name('store.terms');
Route::get('/privacy', [StoreSpaController::class, 'privacy'])->name('store.privacy');

// =============================================
//  React Admin Dashboard SPA
// =============================================
Route::get('/admin/{any?}', AdminSpaController::class)->middleware('block.ip')->where('any', '.*')->name('admin.spa');
Route::redirect('/login', '/admin/login')->name('login');
Route::redirect('/manager-login', '/admin/login');

Route::get('/{any}', [StoreSpaController::class, 'fallback'])
    ->where('any', '^(?!admin|login|docs|manager-login|api|store-api|storage|thumbs/).*$');
