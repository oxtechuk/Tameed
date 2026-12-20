<?php

declare(strict_types=1);

namespace App\Services\Modules;

use App\Models\ModuleRegistry;
use App\Services\Edition;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class ModuleManager
{
    public const DISTRIBUTION_MARKETPLACE = 'marketplace';

    /** Keys added to module.json in memory only (never written back). */
    private const RUNTIME_KEYS = ['path', 'directory', 'requires_enterprise', 'available'];

    private string $modulesPath;

    public function __construct(?string $modulesPath = null)
    {
        $this->modulesPath = $modulesPath ?: app_path('Modules');
    }

    public function path(): string
    {
        return $this->modulesPath;
    }

    /**
     * Modules published on the marketplace (module.json "distribution": "marketplace").
     *
     * @return Collection<string, array<string, mixed>>
     */
    public function marketplaceModules(): Collection
    {
        return $this->all()->filter(fn (array $m) => $m['distribution'] === self::DISTRIBUTION_MARKETPLACE);
    }

    /**
     * Discover all modules located in app/Modules.
     *
     * @return Collection<string, array<string, mixed>>
     */
    public function all(): Collection
    {
        if (! File::isDirectory($this->modulesPath)) {
            return collect();
        }

        $modules = collect();

        foreach (File::directories($this->modulesPath) as $directory) {
            $manifestPath = $directory.DIRECTORY_SEPARATOR.'module.json';

            if (File::exists($manifestPath)) {
                $content = File::get($manifestPath);
                $manifest = json_decode($content, true);

                if (is_array($manifest) && isset($manifest['key'])) {
                    $manifest['path'] = $directory;
                    $manifest['directory'] = basename($directory);
                    // "marketplace": not shipped with core releases, downloaded from the base project.
                    $manifest['distribution'] = ($manifest['distribution'] ?? null) === self::DISTRIBUTION_MARKETPLACE ? self::DISTRIBUTION_MARKETPLACE : 'bundled';
                    // module.json "edition": "enterprise" → usable only on SITEKIT_EDITION=enterprise.
                    $manifest['requires_enterprise'] = ($manifest['edition'] ?? null) === Edition::ENTERPRISE;
                    $manifest['available'] = ! $manifest['requires_enterprise'] || Edition::isEnterprise();
                    $manifest['enabled'] = (bool) ($manifest['enabled'] ?? true) && $manifest['available'];
                    $modules->put($manifest['key'], $manifest);
                }
            }
        }

        return $modules;
    }

    /**
     * @return Collection<string, array<string, mixed>>
     */
    public function enabled(): Collection
    {
        return $this->all()->filter(fn (array $m) => (bool) ($m['enabled'] ?? false));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $key): ?array
    {
        return $this->all()->get($key);
    }

    public function enable(string $key): bool
    {
        if (! $this->isAvailable($key)) {
            return false;
        }

        return $this->setEnabledState($key, true);
    }

    /**
     * False for an unknown module, or an enterprise module on a standard install.
     */
    public function isAvailable(string $key): bool
    {
        return (bool) ($this->find($key)['available'] ?? false);
    }

    public function install(string $key): bool
    {
        if (! $this->enable($key)) {
            return false;
        }

        $this->migrate($key);

        if (class_exists(Permission::class)) {
            Permission::firstOrCreate([
                'name' => "manage-module-{$key}",
                'guard_name' => 'employee',
            ]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        return true;
    }

    public function disable(string $key): bool
    {
        return $this->setEnabledState($key, false);
    }

    /**
     * Run the module's own migrations (app/Modules/<Name>/database/migrations), if it has any.
     */
    public function migrate(string $key): void
    {
        $path = ($this->find($key)['path'] ?? '').DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations';

        if (File::isDirectory($path)) {
            Artisan::call('migrate', ['--path' => $path, '--realpath' => true, '--force' => true]);
        }
    }

    private function setEnabledState(string $key, bool $enabled): bool
    {
        $module = $this->find($key);
        if (! $module || ! isset($module['path'])) {
            return false;
        }

        $manifestPath = $module['path'].DIRECTORY_SEPARATOR.'module.json';

        // Rewrite the file as stored, without the keys all() computes.
        $stored = json_decode((string) File::get($manifestPath), true) ?: [];
        $stored['enabled'] = $enabled;
        foreach (self::RUNTIME_KEYS as $runtimeKey) {
            unset($stored[$runtimeKey]);
        }

        File::put($manifestPath, json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");

        // Downloaded modules keep their state in the database too, so a redeploy can restore it.
        rescue(fn () => ModuleRegistry::query()->where('key', $key)->update(['enabled' => $enabled]), report: false);

        return true;
    }
}
