<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Modules\Marketplace\ModuleInstaller;
use Illuminate\Console\Command;

/**
 * Run by .github/sitekit/deploy.sh after "git reset": keeps downloaded modules that a core release
 * removed from the repository, and downloads remembered modules missing on a new server.
 */
class SitekitModulesRestoreCommand extends Command
{
    protected $signature = 'sitekit:modules:restore
        {--backup= : Folder holding a copy of app/Modules taken before the code update}';

    protected $description = 'Restore downloaded (marketplace) modules after a deploy or on a new server';

    public function handle(ModuleInstaller $installer): int
    {
        $backup = $this->option('backup');
        $report = $installer->restore(is_string($backup) && $backup !== '' ? $backup : null);

        if ($report === []) {
            $this->components->info('All downloaded modules are in place.');

            return self::SUCCESS;
        }

        $this->table(['Module', 'Action', 'Result'], array_map(fn (array $row) => [
            $row['key'],
            $row['action'],
            $row['ok'] ? 'ok' : 'failed: '.($row['message'] ?? ''),
        ], $report));

        // A failed download must not break the deploy: the core keeps working without the module.
        return self::SUCCESS;
    }
}
