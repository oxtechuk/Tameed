<?php

declare(strict_types=1);

namespace App\Services\Modules\Marketplace;

use App\Models\MarketplaceLicense;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Client project side: reads the base project's module catalog and downloads verified packages.
 */
class MarketplaceClient
{
    private const CATALOG_CACHE_KEY = 'sitekit.marketplace.catalog';

    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && $this->licenseKey() !== '';
    }

    /**
     * @return array{license: array<string, mixed>, modules: list<array<string, mixed>>}
     */
    public function catalog(bool $fresh = false): array
    {
        $this->ensureConfigured();

        if ($fresh) {
            Cache::forget(self::CATALOG_CACHE_KEY);
        }

        return Cache::remember(self::CATALOG_CACHE_KEY, (int) config('sitekit.marketplace.catalog_ttl', 600), function (): array {
            $response = $this->send(fn (PendingRequest $http) => $http->acceptJson()->get($this->baseUrl().'/api/v1/marketplace/modules'));
            $data = $response->json('data');

            if (! is_array($data) || ! is_array($data['modules'] ?? null)) {
                throw new MarketplaceException('The marketplace returned an unexpected response.');
            }

            return ['license' => (array) ($data['license'] ?? []), 'modules' => array_values($data['modules'])];
        });
    }

    public function forgetCatalog(): void
    {
        Cache::forget(self::CATALOG_CACHE_KEY);
    }

    /**
     * Download a module package to a temporary file and verify its checksum and signature.
     *
     * @return array{path: string, version: string, sha256: string}
     */
    public function download(string $key): array
    {
        $this->ensureConfigured();

        $directory = storage_path('app'.DIRECTORY_SEPARATOR.'sitekit-modules'.DIRECTORY_SEPARATOR.'downloads');
        File::ensureDirectoryExists($directory);
        $path = $directory.DIRECTORY_SEPARATOR.Str::uuid()->toString().'.zip';

        $response = $this->send(fn (PendingRequest $http) => $http
            ->get($this->baseUrl().'/api/v1/marketplace/modules/'.rawurlencode($key).'/download'));
        File::put($path, $response->body());

        $expected = strtolower((string) $response->header('X-Module-Sha256'));
        $actual = (string) hash_file('sha256', $path);
        $signature = (string) $response->header('X-Module-Signature');
        $expectedSignature = hash_hmac('sha256', $actual, MarketplaceLicense::hashKey($this->licenseKey()));

        if ($expected === '' || ! hash_equals($expected, $actual) || ! hash_equals($expectedSignature, $signature)) {
            File::delete($path);

            throw new MarketplaceException('The downloaded package failed verification (checksum or signature mismatch).');
        }

        return ['path' => $path, 'version' => (string) $response->header('X-Module-Version'), 'sha256' => $actual];
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        try {
            $response = $call(Http::withToken($this->licenseKey())
                ->withHeaders(['X-Sitekit-Version' => (string) config('sitekit.version')])
                ->timeout((int) config('sitekit.marketplace.timeout', 60))
                ->connectTimeout(10));
        } catch (ConnectionException) {
            throw new MarketplaceException('Could not reach the module marketplace.');
        }

        if ($response->successful()) {
            return $response;
        }

        throw new MarketplaceException(match ($response->status()) {
            401 => 'The license key is invalid or expired.',
            403 => 'Your license does not include this module.',
            404 => 'The module (or the marketplace) was not found.',
            429 => 'Too many requests to the marketplace, try again in a minute.',
            default => 'The marketplace answered with HTTP '.$response->status().'.',
        });
    }

    private function ensureConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new MarketplaceException('The marketplace is not configured (SITEKIT_MARKETPLACE_URL and SITEKIT_LICENSE_KEY).');
        }
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) config('sitekit.marketplace.url')), '/');
    }

    private function licenseKey(): string
    {
        return trim((string) config('sitekit.marketplace.license_key'));
    }
}
