<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Modules\ModuleException;
use App\Services\Modules\ModuleManager;
use Illuminate\Console\Command;

/**
 * Manage Sitekit modules from the command line (deploy scripts, servers without the admin UI).
 */
class ModuleCommand extends Command
{
    protected $signature = 'sitekit:module
        {action : list | install | uninstall | enable | disable | upgrade}
        {key? : Module key (e.g. visitor-tracking), or a .zip package path for install}
        {--purge : With uninstall: drop the module tables and permissions}
        {--replace : With a .zip package: replace the module if it already exists}
        {--all : With upgrade: upgrade every installed module that has a newer version}';

    protected $description = 'List, install, enable, disable, upgrade or uninstall Sitekit modules';

    public function handle(ModuleManager $modules): int
    {
        $action = (string) $this->argument('action');
        $key = $this->argument('key');

        if ($action === 'list') {
            $this->table(
                ['Key', 'Name', 'Version', 'Installed', 'Enabled', 'Upgrade'],
                $modules->all()->map(fn (array $m) => [
                    $m['key'],
                    $m['name'] ?? '',
                    $m['version'],
                    $m['installed'] ? ($m['installed_version'] ?? 'yes') : 'no',
                    $m['enabled'] ? 'yes' : 'no',
                    $m['upgrade_available'] ? 'available' : '',
                ])->values()->all(),
            );

            return self::SUCCESS;
        }

        if ($action === 'upgrade' && $this->option('all')) {
            foreach ($modules->all()->filter(fn (array $m) => $m['upgrade_available']) as $module) {
                $modules->upgrade($module['key']);
                $this->components->info("Upgraded [{$module['key']}] to {$module['version']}.");
            }

            return self::SUCCESS;
        }

        if (! is_string($key) || $key === '') {
            $this->components->error('Module key is required.');

            return self::FAILURE;
        }

        try {
            match ($action) {
                'install' => str_ends_with(strtolower($key), '.zip')
                    ? $key = $modules->installPackage($key, (bool) $this->option('replace'))
                    : $modules->install($key),
                'uninstall' => $modules->uninstall($key, (bool) $this->option('purge')),
                'enable' => $modules->enable($key) || throw new ModuleException("Module [{$key}] not found."),
                'disable' => $modules->disable($key) || throw new ModuleException("Module [{$key}] not found."),
                'upgrade' => $modules->upgrade($key),
                default => throw new ModuleException("Unknown action [{$action}]."),
            };
        } catch (ModuleException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Module [{$key}]: {$action} done.");

        return self::SUCCESS;
    }
}
