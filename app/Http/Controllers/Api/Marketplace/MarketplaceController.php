<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Marketplace;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Models\MarketplaceLicense;
use App\Services\Modules\Marketplace\ModulePackager;
use App\Services\Modules\ModuleManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Base project only (config sitekit.marketplace.serve): the module catalog and the module
 * packages, for client projects holding a license key (Authorization: Bearer <key>).
 *
 * Every download carries X-Module-Sha256 and X-Module-Signature = HMAC-SHA256(sha256, sha256(license key)),
 * so the client can check the package is complete and really comes from this project.
 */
class MarketplaceController extends ApiBaseController
{
    public function catalog(Request $request, ModuleManager $modules, ModulePackager $packager): ApiResponse
    {
        $license = $this->license($request);

        $catalog = $modules->marketplaceModules()->map(function (array $module) use ($license, $packager): array {
            $package = $packager->package($module);

            return [
                'key' => $module['key'],
                'name' => $module['name'] ?? $module['key'],
                'description' => $module['description'] ?? null,
                'version' => $package['version'],
                'edition' => $module['edition'] ?? 'standard',
                'entitled' => $license->allows($module),
                'size' => $package['size'],
                'sha256' => $package['sha256'],
            ];
        })->values();

        return $this->respondSuccess([
            'license' => ['name' => $license->name, 'edition' => $license->edition, 'expires_at' => $license->expires_at?->toIso8601String()],
            'modules' => $catalog,
        ]);
    }

    public function download(Request $request, string $key, ModuleManager $modules, ModulePackager $packager): BinaryFileResponse
    {
        $license = $this->license($request);
        $module = $modules->marketplaceModules()->get($key);

        abort_unless($module !== null, 404, 'Module not found.');
        abort_unless($license->allows($module), 403, 'Your license does not include this module.');

        $package = $packager->package($module);

        logger()->info('Marketplace module downloaded', ['module' => $key, 'version' => $package['version'], 'license' => $license->key_prefix]);

        return response()->download($package['path'], $package['file_name'], [
            'Content-Type' => 'application/zip',
            'X-Module-Key' => $key,
            'X-Module-Version' => $package['version'],
            'X-Module-Sha256' => $package['sha256'],
            'X-Module-Signature' => hash_hmac('sha256', $package['sha256'], $license->key_hash),
        ]);
    }

    private function license(Request $request): MarketplaceLicense
    {
        abort_unless((bool) config('sitekit.marketplace.serve'), 404);

        $license = MarketplaceLicense::findByKey($request->bearerToken() ?? $request->header('X-Sitekit-License'));

        abort_unless($license !== null && $license->isUsable(), 401, 'Invalid or expired license.');

        $license->forceFill(['last_seen_at' => now(), 'last_ip' => $request->ip()])->saveQuietly();

        return $license;
    }
}
