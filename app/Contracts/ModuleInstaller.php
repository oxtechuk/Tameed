<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Optional install hooks of a module, named by "installer" in its module.json.
 * Migrations and permissions are handled by ModuleManager; use this for anything else
 * (default settings, seed rows, cleaning up files).
 */
interface ModuleInstaller
{
    /** Runs after the module's migrations, on first install and on every upgrade. */
    public function installed(?string $previousVersion): void;

    /** Runs before uninstalling. With $purge the module's tables are dropped right after. */
    public function uninstalling(bool $purge): void;
}
