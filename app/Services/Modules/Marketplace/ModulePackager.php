<?php

declare(strict_types=1);

namespace App\Services\Modules\Marketplace;

use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use ZipArchive;

/**
 * Base project only: turns app/Modules/<Name> into a downloadable zip.
 * The archive holds one folder "<Name>/" with module.json reset to "enabled": false.
 * Zips are cached per content fingerprint, so a changed file produces a new package
 * even when the developer forgot to bump the version.
 */
class ModulePackager
{
    /**
     * @param  array<string, mixed>  $module  ModuleManager::all() entry
     * @return array{path: string, sha256: string, size: int, version: string, file_name: string}
     */
    public function package(array $module): array
    {
        $directory = (string) $module['path'];
        $files = $this->files($directory);
        $version = (string) ($module['version'] ?? '1.0.0');
        $fingerprint = substr(sha1(implode("\n", array_map(
            fn (SplFileInfo $file) => $this->relative($directory, $file).'|'.$file->getSize().'|'.$file->getMTime(),
            $files,
        ))), 0, 12);

        $storage = $this->storagePath();
        $fileName = "{$module['key']}-{$version}.zip";
        $path = $storage.DIRECTORY_SEPARATOR."{$module['key']}-{$version}-{$fingerprint}.zip";

        if (! is_file($path)) {
            File::ensureDirectoryExists($storage);
            foreach (File::glob($storage.DIRECTORY_SEPARATOR."{$module['key']}-*.zip") as $old) {
                File::delete($old);
            }
            $this->build($directory, (string) $module['directory'], $files, $path);
        }

        return [
            'path' => $path,
            'sha256' => (string) hash_file('sha256', $path),
            'size' => (int) filesize($path),
            'version' => $version,
            'file_name' => $fileName,
        ];
    }

    public function storagePath(): string
    {
        return storage_path('app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'marketplace');
    }

    /**
     * @param  list<SplFileInfo>  $files
     */
    private function build(string $directory, string $folder, array $files, string $target): void
    {
        $temporary = $target.'.tmp';
        $zip = new ZipArchive;
        if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new MarketplaceException('Could not create the module package.');
        }

        foreach ($files as $file) {
            $relative = $this->relative($directory, $file);
            $entry = $folder.'/'.$relative;

            if ($relative === 'module.json') {
                $zip->addFromString($entry, $this->cleanManifest((string) file_get_contents($file->getPathname())));

                continue;
            }

            $zip->addFile($file->getPathname(), $entry);
        }

        $zip->close();
        File::move($temporary, $target);
    }

    /**
     * Clients start with the module disabled; the installer enables it after its migrations run.
     */
    private function cleanManifest(string $json): string
    {
        $manifest = json_decode($json, true) ?: [];
        $manifest['enabled'] = false;

        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    }

    /**
     * Every file of the module except dotfiles, sorted for a stable fingerprint.
     *
     * @return list<SplFileInfo>
     */
    private function files(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if (! $file->isFile() || str_contains('/'.$this->relative($directory, $file), '/.')) {
                continue;
            }
            $files[] = $file;
        }

        usort($files, fn (SplFileInfo $a, SplFileInfo $b) => strcmp($a->getPathname(), $b->getPathname()));

        return $files;
    }

    private function relative(string $directory, SplFileInfo $file): string
    {
        return str_replace('\\', '/', ltrim(substr($file->getPathname(), strlen($directory)), '\\/'));
    }
}
