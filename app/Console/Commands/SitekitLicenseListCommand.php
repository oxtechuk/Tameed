<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MarketplaceLicense;
use Illuminate\Console\Command;

/**
 * Base project only: list marketplace licenses, or revoke / reactivate one.
 */
class SitekitLicenseListCommand extends Command
{
    protected $signature = 'sitekit:license:list
        {--revoke= : License id to revoke}
        {--activate= : License id to reactivate}';

    protected $description = 'List module marketplace licenses (and revoke or reactivate one)';

    public function handle(): int
    {
        foreach (['revoke' => false, 'activate' => true] as $option => $active) {
            $id = $this->option($option);
            if ($id === null) {
                continue;
            }

            $license = MarketplaceLicense::query()->find((int) $id);
            if (! $license) {
                $this->components->error("License #{$id} not found.");

                return self::FAILURE;
            }

            $license->update(['active' => $active]);
            $this->components->info("License #{$license->id} ({$license->name}) ".($active ? 'reactivated.' : 'revoked.'));
        }

        $this->table(
            ['#', 'Name', 'Key', 'Edition', 'Modules', 'Domain', 'Active', 'Expires', 'Last seen'],
            MarketplaceLicense::query()->orderBy('id')->get()->map(fn (MarketplaceLicense $license) => [
                $license->id,
                $license->name,
                $license->key_prefix.'…',
                $license->edition,
                $license->modules === null ? 'all' : implode(', ', $license->modules),
                $license->domain ?? '',
                $license->isUsable() ? 'yes' : 'no',
                $license->expires_at?->toDateString() ?? 'never',
                $license->last_seen_at?->diffForHumans() ?? 'never',
            ])->all(),
        );

        return self::SUCCESS;
    }
}
