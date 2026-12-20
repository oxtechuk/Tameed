<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MarketplaceLicense;
use App\Services\Edition;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Base project only: issue a marketplace license for a client project.
 */
class SitekitLicenseIssueCommand extends Command
{
    protected $signature = 'sitekit:license:issue
        {name : Client / project name}
        {--edition=standard : standard | enterprise (enterprise modules need an enterprise license)}
        {--modules= : Comma separated module keys (default: every module of the edition)}
        {--domain= : The client\'s domain (for your records)}
        {--expires= : Expiry date (YYYY-MM-DD), empty = never}';

    protected $description = 'Issue a module marketplace license key for a client project';

    public function handle(): int
    {
        $edition = (string) $this->option('edition');
        if (! in_array($edition, [Edition::STANDARD, Edition::ENTERPRISE], true)) {
            $this->components->error('--edition must be standard or enterprise.');

            return self::FAILURE;
        }

        $modules = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('modules')))));
        $expires = $this->option('expires') ? Carbon::parse((string) $this->option('expires'))->endOfDay() : null;

        [$license, $key] = MarketplaceLicense::issue(
            (string) $this->argument('name'),
            $edition,
            $modules === [] ? null : $modules,
            $this->option('domain') ? (string) $this->option('domain') : null,
            $expires,
        );

        $this->components->info("License #{$license->id} issued for {$license->name} ({$license->edition}).");
        $this->line('Put these in the client project .env (the key is shown only once):');
        $this->newLine();
        $this->line('SITEKIT_MARKETPLACE_URL='.rtrim((string) config('app.url'), '/'));
        $this->line("SITEKIT_LICENSE_KEY={$key}");

        return self::SUCCESS;
    }
}
