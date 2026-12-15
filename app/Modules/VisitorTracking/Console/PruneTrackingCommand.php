<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Console;

use App\Modules\VisitorTracking\Models\TrackingConsent;
use App\Modules\VisitorTracking\Models\TrackingEvent;
use App\Modules\VisitorTracking\Models\TrackingVisitor;
use App\Modules\VisitorTracking\Services\TrackingSettings;
use Illuminate\Console\Command;

/**
 * Data minimisation: anonymous visitors are deleted after the retention period; visitors linked
 * to a lead keep their profile but lose events older than the period. Consent proofs are kept 3 years.
 */
class PruneTrackingCommand extends Command
{
    protected $signature = 'visitor-tracking:prune {--days= : Override the retention period from the settings}';

    protected $description = 'Delete visitor tracking data older than the retention period';

    public function handle(TrackingSettings $settings): int
    {
        $days = (int) ($this->option('days') ?: $settings->get('retention_days', 180));
        $cutoff = now()->subDays(max(1, $days));

        $visitors = 0;
        TrackingVisitor::query()
            ->whereNull('lead_id')
            ->where(fn ($query) => $query->where('last_seen_at', '<', $cutoff)->orWhere(fn ($q) => $q->whereNull('last_seen_at')->where('created_at', '<', $cutoff)))
            ->chunkById(500, function ($chunk) use (&$visitors): void {
                $visitors += TrackingVisitor::query()->whereKey($chunk->modelKeys())->delete();
            });

        $events = TrackingEvent::query()->where('created_at', '<', $cutoff)->delete();
        $consents = TrackingConsent::query()->where('created_at', '<', now()->subYears(3))->delete();

        $this->components->info("Pruned {$visitors} visitors, {$events} events, {$consents} consent records (retention {$days} days).");

        return self::SUCCESS;
    }
}
