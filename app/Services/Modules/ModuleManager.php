<?php

declare(strict_types=1);

namespace App\Services\Modules;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class ModuleManager
{
    private string $modulesPath;

    public function __construct(?string $modulesPath = null)
    {
        $this->modulesPath = $modulesPath ?: app_path('Modules');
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
                    $manifest['enabled'] = (bool) ($manifest['enabled'] ?? true);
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
        return $this->setEnabledState($key, true);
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
        $module['enabled'] = $enabled;
        unset($module['path']);

        File::put($manifestPath, json_encode($module, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");

        return true;
    }
}
