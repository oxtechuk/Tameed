<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Console;

use App\Modules\MobileApp\Models\MobileEvent;
use App\Modules\MobileApp\Models\MobileSession;
use App\Modules\MobileApp\Services\MobileSettings;
use Illuminate\Console\Command;

/**
 * Deletes app analytics older than the retention period (settings → retention_days).
 * Customers, devices and favorites are kept.
 */
class PruneMobileAnalyticsCommand extends Command
{
    protected $signature = 'mobile-app:prune';

    protected $description = 'Delete mobile app analytics (events, sessions) older than the retention period';

    public function handle(MobileSettings $settings): int
    {
        $cutoff = now()->subDays(max(30, (int) $settings->fresh()->all()['retention_days']));

        $events = 0;
        do {
            $deleted = MobileEvent::query()->where('created_at', '<', $cutoff)->limit(5000)->delete();
            $events += $deleted;
        } while ($deleted > 0);

        $sessions = MobileSession::query()->where('started_at', '<', $cutoff)->delete();

        $this->info("Deleted {$events} events and {$sessions} sessions older than {$cutoff->toDateString()}.");

        return self::SUCCESS;
    }
}
