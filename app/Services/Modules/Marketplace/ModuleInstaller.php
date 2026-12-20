<?php

declare(strict_types=1);

namespace App\Services\Modules\Marketplace;

use App\Models\ModuleRegistry;
use App\Services\Modules\ModuleManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * Client project side: installs, updates, removes and restores marketplace modules in app/Modules.
 *
 * Downloaded modules are git-ignored in client projects (the core release adds the rule), so they
 * survive "git reset" deploys; the modules_registry table remembers them for fresh servers.
 */
class ModuleInstaller
{
    private const MAX_ENTRIES = 3000;

    private const MAX_UNCOMPRESSED_BYTES = 50 * 1024 * 1024;

    public function __construct(
        private readonly ModuleManager $modules,
        private readonly MarketplaceClient $client,
    ) {}

    /**
     * Download (or update) a module from the marketplace and install it.
     * A new module is enabled; an update keeps the current enabled state.
     *
     * @return array<string, mixed> the installed module (ModuleManager::find)
     */
    public function install(string $key, ?bool $enable = null): array
    {
        $download = $this->client->download($key);

        try {
            $module = $this->installArchive($download['path'], $key, $enable, $download['sha256']);
        } finally {
            File::delete($download['path']);
        }

        $this->client->forgetCatalog();

        return $module;
    }

    /**
     * @return array<string, mixed>
     */
    public function installArchive(string $zipPath, ?string $expectedKey = null, ?bool $enable = null, ?string $sha256 = null): array
    {
        $workspace = $this->workspace('tmp'.DIRECTORY_SEPARATOR.Str::uuid()->toString());

        try {
            $folder = $this->extract($zipPath, $workspace);
            $manifest = $this->readManifest($workspace.DIRECTORY_SEPARATOR.$folder, $folder);

            if ($expectedKey !== null && $manifest['key'] !== $expectedKey) {
                throw new MarketplaceException("The package contains module [{$manifest['key']}], not [{$expectedKey}].");
            }

            $existing = $this->modules->find($manifest['key']);
            if ($existing !== null && $existing['directory'] !== $folder) {
                throw new MarketplaceException("Module [{$manifest['key']}] is already installed in another folder ({$existing['directory']}).");
            }

            $target = $this->modules->path().DIRECTORY_SEPARATOR.$folder;
            $occupant = is_file($target.DIRECTORY_SEPARATOR.'module.json') ? json_decode((string) File::get($target.DIRECTORY_SEPARATOR.'module.json'), true) : null;
            if (is_array($occupant) && ($occupant['key'] ?? null) !== $manifest['key']) {
                throw new MarketplaceException("The folder app/Modules/{$folder} belongs to another module.");
            }

            $enabled = $enable ?? ($existing !== null ? (bool) $existing['enabled'] : true);
            $backup = File::isDirectory($target) ? $this->workspace('backup').DIRECTORY_SEPARATOR.$folder.'-'.now()->format('YmdHis') : null;

            File::ensureDirectoryExists($this->modules->path());
            if ($backup !== null) {
                File::moveDirectory($target, $backup);
            }

            try {
                File::moveDirectory($workspace.DIRECTORY_SEPARATOR.$folder, $target);
                $this->setStoredEnabled($target, false);

                if ($enabled && ! $this->modules->install($manifest['key'])) {
                    throw new MarketplaceException("Module [{$manifest['key']}] requires the Enterprise edition of this project.");
                }
            } catch (Throwable $e) {
                File::deleteDirectory($target);
                if ($backup !== null) {
                    File::moveDirectory($backup, $target);
                }

                throw $e;
            }

            if ($backup !== null) {
                File::deleteDirectory($backup);
            }

            $this->remember($manifest, $folder, $enabled, $sha256);
            $this->refreshRuntime();

            return (array) $this->modules->find($manifest['key']);
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    /**
     * Delete a disabled marketplace module's files. Its database tables and data are kept.
     */
    public function remove(string $key): void
    {
        $module = $this->modules->find($key);

        if ($module === null || $module['distribution'] !== ModuleManager::DISTRIBUTION_MARKETPLACE) {
            throw new MarketplaceException("Module [{$key}] is not a downloaded module.");
        }
        if ($module['enabled']) {
            throw new MarketplaceException('Disable the module before removing it.');
        }

        File::deleteDirectory((string) $module['path']);
        ModuleRegistry::query()->where('key', $key)->delete();
        $this->client->forgetCatalog();
        $this->refreshRuntime();
    }

    /**
     * Bring back marketplace modules after a deploy or on a new server:
     *  1. modules that were in $backupPath (copied before "git reset") but are gone now are copied back;
     *  2. modules remembered in modules_registry but missing on disk are downloaded again.
     *
     * @return list<array{key: string, action: string, ok: bool, message?: string}>
     */
    public function restore(?string $backupPath = null): array
    {
        $report = [];

        if ($backupPath !== null && File::isDirectory($backupPath)) {
            $present = $this->modules->all();

            foreach (File::directories($backupPath) as $directory) {
                $manifestPath = $directory.DIRECTORY_SEPARATOR.'module.json';
                $manifest = is_file($manifestPath) ? json_decode((string) File::get($manifestPath), true) : null;

                if (! is_array($manifest) || ! isset($manifest['key']) || $present->has($manifest['key'])) {
                    continue;
                }

                $target = $this->modules->path().DIRECTORY_SEPARATOR.basename($directory);
                if (File::isDirectory($target)) {
                    continue;
                }

                File::copyDirectory($directory, $target);
                $this->setStoredEnabled($target, (bool) ($manifest['enabled'] ?? false));
                $this->remember($manifest, basename($directory), (bool) ($manifest['enabled'] ?? false), null);
                $report[] = ['key' => (string) $manifest['key'], 'action' => 'kept', 'ok' => true];
            }
        }

        $present = $this->modules->all();
        foreach (ModuleRegistry::query()->get() as $row) {
            if (($row->config['source'] ?? null) !== ModuleManager::DISTRIBUTION_MARKETPLACE || $present->has($row->key)) {
                continue;
            }

            try {
                $this->install($row->key, (bool) $row->enabled);
                $report[] = ['key' => $row->key, 'action' => 'downloaded', 'ok' => true];
            } catch (Throwable $e) {
                $report[] = ['key' => $row->key, 'action' => 'downloaded', 'ok' => false, 'message' => $e->getMessage()];
            }
        }

        if ($report !== []) {
            $this->refreshRuntime();
        }

        return $report;
    }

    /**
     * Extract into $workspace after checking every entry (one top folder, no traversal, size limits).
     *
     * @return string the module's folder name
     */
    private function extract(string $zipPath, string $workspace): string
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new MarketplaceException('The module package is not a valid zip file.');
        }

        try {
            if ($zip->numFiles === 0 || $zip->numFiles > self::MAX_ENTRIES) {
                throw new MarketplaceException('The module package is empty or too large.');
            }

            $folder = null;
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                $total += (int) ($stat['size'] ?? 0);

                if ($name === '' || str_contains($name, '\\') || str_contains($name, ':') || str_starts_with($name, '/')
                    || in_array('..', explode('/', $name), true)) {
                    throw new MarketplaceException('The module package contains an unsafe path.');
                }

                $top = explode('/', $name)[0];
                if (! preg_match('/^[A-Z][A-Za-z0-9]{1,60}$/', $top) || ($folder !== null && $top !== $folder)) {
                    throw new MarketplaceException('The module package must contain exactly one module folder.');
                }
                $folder = $top;
            }

            if ($total > self::MAX_UNCOMPRESSED_BYTES) {
                throw new MarketplaceException('The module package is too large.');
            }
            if ($zip->locateName($folder.'/module.json') === false) {
                throw new MarketplaceException('The module package has no module.json.');
            }

            $zip->extractTo($workspace);
        } finally {
            $zip->close();
        }

        return (string) $folder;
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $directory, string $folder): array
    {
        $manifest = json_decode((string) File::get($directory.DIRECTORY_SEPARATOR.'module.json'), true);

        if (! is_array($manifest) || ! is_string($manifest['key'] ?? null) || ! preg_match('/^[a-z0-9][a-z0-9-]{1,60}$/', $manifest['key'])) {
            throw new MarketplaceException('The module package has an invalid module.json.');
        }

        // A module may only register a service provider from its own namespace.
        $provider = $manifest['provider'] ?? null;
        if ($provider !== null && (! is_string($provider) || ! str_starts_with($provider, "App\\Modules\\{$folder}\\"))) {
            throw new MarketplaceException('The module package declares a service provider outside its own folder.');
        }

        return $manifest;
    }

    private function setStoredEnabled(string $directory, bool $enabled): void
    {
        $path = $directory.DIRECTORY_SEPARATOR.'module.json';
        $manifest = json_decode((string) File::get($path), true) ?: [];
        $manifest['enabled'] = $enabled;
        $manifest['distribution'] = ModuleManager::DISTRIBUTION_MARKETPLACE;

        File::put($path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function remember(array $manifest, string $folder, bool $enabled, ?string $sha256): void
    {
        ModuleRegistry::query()->updateOrCreate(['key' => (string) $manifest['key']], [
            'name' => mb_substr((string) ($manifest['name'] ?? $manifest['key']), 0, 150),
            'version' => (string) ($manifest['version'] ?? '1.0.0'),
            'enabled' => $enabled,
            'config' => ['source' => ModuleManager::DISTRIBUTION_MARKETPLACE, 'directory' => $folder, 'sha256' => $sha256],
            'installed_at' => now(),
        ]);
    }

    /**
     * New module routes, config and code must be picked up on the next request.
     */
    private function refreshRuntime(): void
    {
        if (app()->routesAreCached() || app()->configurationIsCached()) {
            rescue(fn () => Artisan::call('optimize:clear'), report: false);
        }

        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    private function workspace(string $name): string
    {
        $path = storage_path('app'.DIRECTORY_SEPARATOR.'sitekit-modules'.DIRECTORY_SEPARATOR.$name);
        File::ensureDirectoryExists($path);

        return $path;
    }
}
