<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Modules\Marketplace\MarketplaceException;
use App\Services\Modules\Marketplace\ModuleInstaller;
use Illuminate\Console\Command;

class SitekitModulesDownloadCommand extends Command
{
    protected $signature = 'sitekit:modules:download
        {key : Module key, e.g. whatsapp}
        {--disabled : Install without enabling it}';

    protected $description = 'Download a module from the marketplace (base project) and install or update it';

    public function handle(ModuleInstaller $installer): int
    {
        try {
            $module = $installer->install((string) $this->argument('key'), $this->option('disabled') ? false : null);
        } catch (MarketplaceException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Installed [{$module['key']}] {$module['version']}".($module['enabled'] ? ' (enabled).' : ' (disabled).'));

        return self::SUCCESS;
    }
}
