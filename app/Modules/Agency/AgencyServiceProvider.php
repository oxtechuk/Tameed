<?php

declare(strict_types=1);

namespace App\Modules\Agency;

use App\Models\Car;
use App\Modules\Agency\Models\Agency;
use App\Modules\Agency\Policies\AgencyPolicy;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AgencyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerRelations();
        Gate::policy(Agency::class, AgencyPolicy::class);
    }

    protected function registerRoutes(): void
    {
        Route::prefix('api/v1')
            ->name('api.v1.')
            ->middleware(['web', 'auth:employee', 'guard.employee', 'employee.active'])
            ->group(__DIR__.'/Routes/api.php');
    }

    /**
     * Attach the inverse relation from here so the core Car model stays unaware of the module.
     */
    protected function registerRelations(): void
    {
        Car::resolveRelationUsing('agencies', fn (Car $car): BelongsToMany => $car
            ->belongsToMany(Agency::class, 'agency_car')
            ->withPivot('quantity')
            ->withTimestamps());
    }
}
