<?php

declare(strict_types=1);

use App\Modules\Agency\Http\Controllers\AgencyCarController;
use App\Modules\Agency\Http\Controllers\AgencyController;
use Illuminate\Support\Facades\Route;

Route::apiResource('agencies', AgencyController::class);

Route::get('agency-cars', [AgencyCarController::class, 'index'])->name('agency-cars.index');
Route::put('agencies/{agency}/cars/{car}', [AgencyCarController::class, 'update'])->name('agencies.cars.update');
Route::delete('agencies/{agency}/cars/{car}', [AgencyCarController::class, 'destroy'])->name('agencies.cars.destroy');
