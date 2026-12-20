<?php

declare(strict_types=1);

namespace App\Modules\MobileApp;

use App\Models\Car;
use App\Modules\MobileApp\Console\PruneMobileAnalyticsCommand;
use App\Modules\MobileApp\Contracts\OtpSender;
use App\Modules\MobileApp\Services\HomeBuilder;
use App\Modules\MobileApp\Services\MobileSettings;
use App\Modules\MobileApp\Services\TwilioOtpSender;
use App\Services\Edition;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Backend of the store's mobile app (Expo / React Native). Enterprise edition only:
 * registered by SitekitModuleServiceProvider when enabled, and does nothing on a standard install.
 */
class MobileAppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MobileSettings::class);
        $this->app->bindIf(OtpSender::class, TwilioOtpSender::class);
    }

    public function boot(): void
    {
        if (! Edition::isEnterprise()) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadRoutesFrom(__DIR__.'/routes/api.php');
        $this->loadTranslationsFrom(__DIR__.'/lang', 'mobile-app');

        // A car edited / hidden in the catalog shows up correctly on the app home right away.
        Car::saved(fn () => HomeBuilder::flush());
        Car::deleted(fn () => HomeBuilder::flush());

        if ($this->app->runningInConsole()) {
            $this->commands([PruneMobileAnalyticsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('mobile-app:prune')->dailyAt('04:45')->withoutOverlapping();
        });
    }
}
