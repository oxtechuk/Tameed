<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Api\Response\Builder\ApiResponseBuilder;
use App\Http\Controllers\Api\ApiBaseController;
use App\Models\Employee;
use App\Services\Edition;
use App\Services\Modules\Marketplace\MarketplaceClient;
use App\Services\Modules\Marketplace\MarketplaceException;
use App\Services\Modules\Marketplace\ModuleInstaller;
use App\Services\Modules\ModuleManager;
use Illuminate\Http\Request;

class ModuleController extends ApiBaseController
{
    public function __construct(
        ApiResponseBuilder $responseBuilder,
        private readonly ModuleManager $moduleManager,
    ) {
        parent::__construct($responseBuilder);
    }

    public function index(Request $request): ApiResponse
    {
        /** @var Employee|null $employee */
        $employee = $request->user('employee');
        if (! $employee) {
            abort(401);
        }

        $modules = $this->moduleManager->all();

        if (! $employee->isAdmin()) {
            $modules = $modules->filter(function (array $module) use ($employee): bool {
                if (empty($module['enabled'])) {
                    return false;
                }

                // A module with a page for every employee (module.json "all_employees": true); its settings stay protected server-side.
                if (! empty($module['all_employees'])) {
                    return true;
                }

                try {
                    return $employee->hasPermissionTo("manage-module-{$module['key']}", 'employee');
                } catch (\Throwable) {
                    return false;
                }
            });
        }

        return $this->respondSuccess($modules->values(), 'Modules retrieved successfully');
    }

    public function enable(Request $request, string $key): ApiResponse
    {
        $this->authorizeAdmin($request);

        if ($this->moduleManager->find($key) && ! $this->moduleManager->isAvailable($key)) {
            return $this->respondError("Module [{$key}] requires the Enterprise edition", 403);
        }

        $success = $this->moduleManager->enable($key);
        if (! $success) {
            return $this->respondError("Module [{$key}] could not be found", 404);
        }

        // The module's provider is only registered on the next request, so its tables must be created now.
        $this->moduleManager->migrate($key);

        return $this->respondSuccess(
            $this->moduleManager->find($key),
            "Module [{$key}] enabled successfully"
        );
    }

    public function disable(Request $request, string $key): ApiResponse
    {
        $this->authorizeAdmin($request);

        $success = $this->moduleManager->disable($key);
        if (! $success) {
            return $this->respondError("Module [{$key}] could not be found", 404);
        }

        return $this->respondSuccess(
            $this->moduleManager->find($key),
            "Module [{$key}] disabled successfully"
        );
    }

    /**
     * Modules offered by the base project's marketplace, with this project's installed version.
     */
    public function marketplace(Request $request, MarketplaceClient $client): ApiResponse
    {
        $this->authorizeAdmin($request);

        $payload = [
            'configured' => $client->isConfigured(),
            'serving' => (bool) config('sitekit.marketplace.serve'),
            'edition' => Edition::current(),
            'license' => null,
            'error' => null,
            'modules' => [],
        ];

        if (! $payload['configured']) {
            return $this->respondSuccess($payload);
        }

        try {
            $catalog = $client->catalog($request->boolean('fresh'));
        } catch (MarketplaceException $e) {
            $payload['error'] = $e->getMessage();

            return $this->respondSuccess($payload);
        }

        $local = $this->moduleManager->all();
        $payload['license'] = $catalog['license'];
        $payload['modules'] = array_map(function (array $module) use ($local): array {
            $installed = $local->get((string) ($module['key'] ?? ''));
            $requiresEnterprise = ($module['edition'] ?? null) === Edition::ENTERPRISE;

            return [
                ...$module,
                'requires_enterprise' => $requiresEnterprise,
                'available' => ! $requiresEnterprise || Edition::isEnterprise(),
                'installed' => $installed !== null,
                'installed_version' => $installed['version'] ?? null,
                'enabled' => (bool) ($installed['enabled'] ?? false),
                'update_available' => $installed !== null && version_compare((string) $module['version'], (string) ($installed['version'] ?? '0'), '>'),
            ];
        }, $catalog['modules']);

        return $this->respondSuccess($payload);
    }

    /**
     * Download a module from the marketplace and install it (or update it to the latest version).
     */
    public function download(Request $request, string $key, ModuleInstaller $installer): ApiResponse
    {
        $this->authorizeAdmin($request);

        try {
            $module = $installer->install($key);
        } catch (MarketplaceException $e) {
            return $this->respondError($e->getMessage(), 422);
        }

        return $this->respondSuccess($module, "Module [{$key}] installed");
    }

    /**
     * Delete a disabled downloaded module's files (its data stays in the database).
     */
    public function remove(Request $request, string $key, ModuleInstaller $installer): ApiResponse
    {
        $this->authorizeAdmin($request);

        try {
            $installer->remove($key);
        } catch (MarketplaceException $e) {
            return $this->respondError($e->getMessage(), 422);
        }

        return $this->respondSuccess(null, "Module [{$key}] removed");
    }

    private function authorizeAdmin(Request $request): void
    {
        /** @var Employee|null $employee */
        $employee = $request->user('employee');

        if (! $employee || ! $employee->isAdmin()) {
            abort(403, 'Unauthorized. Admin access required.');
        }
    }
}
