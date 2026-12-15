<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking;

use App\Models\Booking;
use App\Models\Lead;
use App\Modules\VisitorTracking\Console\PruneTrackingCommand;
use App\Modules\VisitorTracking\Reports\VisitorTrackingReportSection;
use App\Modules\VisitorTracking\Services\TrackingSettings;
use App\Modules\VisitorTracking\Services\VisitorLinker;
use App\Services\Reports\ReportRegistry;
use App\Services\Storefront\StorefrontSlots;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Visitor tracking & cookie consent (registered by SitekitModuleServiceProvider when installed and enabled).
 *
 * Nothing to wire in the frontend: the consent core + config are inlined in the storefront
 * <head> (before analytics / pixels) and the tracker script is loaded deferred.
 */
class VisitorTrackingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TrackingSettings::class);
        $this->app->singleton(VisitorLinker::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadRoutesFrom(__DIR__.'/routes/api.php');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'visitor-tracking');

        // Link the browser that submitted a storefront form to the lead / booking it created.
        Lead::created(fn (Lead $lead) => $this->app->make(VisitorLinker::class)->leadCreated($lead));
        Booking::created(fn (Booking $booking) => $this->app->make(VisitorLinker::class)->bookingCreated($booking));

        $this->callAfterResolving(StorefrontSlots::class, function (StorefrontSlots $slots): void {
            $slots->push(StorefrontSlots::HEAD, fn () => $this->headSnippet());
        });

        $this->callAfterResolving(ReportRegistry::class, fn (ReportRegistry $reports) => $reports->register(VisitorTrackingReportSection::class));

        if ($this->app->runningInConsole()) {
            $this->commands([PruneTrackingCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('visitor-tracking:prune')->dailyAt('04:30')->withoutOverlapping();
        });
    }

    private function headSnippet(): string
    {
        $config = $this->app->make(TrackingSettings::class)->storefrontConfig(request()->getBasePath());

        if (! $config['enabled']) {
            return '';
        }

        $scripts = __DIR__.'/resources/js';

        return view('visitor-tracking::head', [
            'config' => $config,
            'core' => (string) file_get_contents($scripts.'/core.js'),
            'trackerUrl' => route('visitor-tracking.script', ['file' => 'tracking.js', 'v' => substr((string) filemtime($scripts.'/tracking.js'), -8)]),
        ])->render();
    }
}
