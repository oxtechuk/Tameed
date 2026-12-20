<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Http\Controllers;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Modules\MobileApp\Models\MobileBanner;
use App\Modules\MobileApp\Models\MobileCustomer;
use App\Modules\MobileApp\Models\MobileDevice;
use App\Modules\MobileApp\Models\MobileFeaturedCar;
use App\Modules\MobileApp\Services\DeviceRegistry;
use App\Modules\MobileApp\Services\EventCollector;
use App\Modules\MobileApp\Services\HomeBuilder;
use App\Modules\MobileApp\Services\MobileSettings;
use App\Services\Api\Store\SettingApiService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Public app endpoints: boot config, home screen, banners, featured cars, device registration and analytics.
 * The car catalog itself (list, filters, details, compare, brands, offers, calculator) is the store API: /api/v1/store/*.
 */
class AppController extends ApiBaseController
{
    /**
     * First call on app start: force-update / maintenance flags, contact info, login options.
     */
    public function config(Request $request, MobileSettings $settings, DeviceRegistry $devices, SettingApiService $storeSettings): ApiResponse
    {
        $devices->touch($request, $this->customer($request));

        $locale = app()->getLocale();
        $fallback = $locale === 'ar' ? 'en' : 'ar';
        $all = $settings->cached();
        $platform = strtolower((string) $request->header(DeviceRegistry::HEADER_PLATFORM, ''));
        $appVersion = (string) $request->header(DeviceRegistry::HEADER_VERSION, '');

        $versions = collect(['ios', 'android'])->mapWithKeys(fn (string $os) => [$os => [
            'min_version' => (string) data_get($all, "versions.{$os}.min_version"),
            'latest_version' => (string) data_get($all, "versions.{$os}.latest_version"),
            'store_url' => (string) data_get($all, "versions.{$os}.store_url"),
        ]])->all();

        $current = $versions[$platform] ?? null;
        $update = 'none';
        if ($current && $appVersion !== '') {
            $update = match (true) {
                version_compare($appVersion, $current['min_version'], '<') => 'force',
                version_compare($appVersion, $current['latest_version'], '<') => 'optional',
                default => 'none',
            };
        }

        // Same branding / contact block the web store uses (logos, site name, phones, social links).
        $store = rescue(fn () => $storeSettings->footer(), [], false);

        return $this->respondSuccess([
            'app_name' => data_get($all, "app_name.{$locale}") ?: data_get($all, "app_name.{$fallback}") ?: (data_get($store, 'site_name') ?: config('app.name')),
            'primary_color' => $all['primary_color'],
            'versions' => $versions,
            'update' => $update,
            'maintenance' => [
                'enabled' => (bool) data_get($all, 'maintenance.enabled'),
                'message' => data_get($all, "maintenance.message.{$locale}") ?: data_get($all, "maintenance.message.{$fallback}"),
            ],
            'auth' => [
                'guest_browsing' => (bool) data_get($all, 'auth.guest_browsing'),
                'otp_length' => (int) data_get($all, 'auth.otp_length'),
            ],
            'contact' => [
                'phone' => data_get($all, 'contact.phone') ?: (data_get($store, 'contact.phone') ?: null),
                'whatsapp' => data_get($all, 'contact.whatsapp') ?: (data_get($store, 'contact.whatsapp') ?: null),
                'email' => data_get($all, 'contact.email') ?: (data_get($store, 'contact.email') ?: null),
            ],
            'store' => $store,
            'sections' => MobileFeaturedCar::SECTIONS,
            'placements' => MobileBanner::PLACEMENTS,
            'store_api' => url('/api/v1/store'),
        ]);
    }

    public function home(HomeBuilder $home): ApiResponse
    {
        return $this->respondSuccess($home->home(app()->getLocale()));
    }

    public function banners(Request $request, HomeBuilder $home): ApiResponse
    {
        $validated = $request->validate([
            'placement' => ['nullable', Rule::in(MobileBanner::PLACEMENTS)],
            'type' => ['nullable', Rule::in(MobileBanner::TYPES)],
        ]);

        return $this->respondSuccess($home->banners(app()->getLocale(), $validated['placement'] ?? null, $validated['type'] ?? null));
    }

    public function section(string $section, HomeBuilder $home): ApiResponse
    {
        abort_unless(in_array($section, MobileFeaturedCar::SECTIONS, true), 404);

        return $this->respondSuccess($home->sectionCars($section, 50));
    }

    /**
     * Register / refresh this install (platform, versions, Expo push token).
     */
    public function registerDevice(Request $request, DeviceRegistry $devices): ApiResponse
    {
        $validated = $request->validate([
            'platform' => ['required', Rule::in(MobileDevice::PLATFORMS)],
            'app_version' => ['nullable', 'string', 'max:30'],
            'os_version' => ['nullable', 'string', 'max:30'],
            'model' => ['nullable', 'string', 'max:80'],
            'locale' => ['nullable', 'string', 'max:5'],
            'push_token' => ['nullable', 'string', 'max:255'],
        ]);

        $device = $devices->touch($request, $this->customer($request), $validated);

        if (! $device) {
            return $this->respondError('A valid X-Device-Id header (UUID) is required.', 422);
        }

        return $this->respondSuccess(['device_id' => $device->uuid, 'registered' => true]);
    }

    /**
     * Analytics batch: {session_id, events: [{type, name?, screen?, car_id?, banner_id?, properties?, ts?}]}.
     */
    public function collect(Request $request, DeviceRegistry $devices, EventCollector $collector): ApiResponse
    {
        $validated = $request->validate([
            'session_id' => ['required', 'uuid'],
            'events' => ['required', 'array', 'min:1', 'max:50'],
            'events.*.type' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,39}$/'],
            'events.*.name' => ['nullable', 'string', 'max:500'],
            'events.*.screen' => ['nullable', 'string', 'max:100'],
            'events.*.car_id' => ['nullable', 'integer', 'min:1'],
            'events.*.banner_id' => ['nullable', 'integer', 'min:1'],
            'events.*.properties' => ['nullable', 'array'],
            'events.*.ts' => ['nullable', 'integer'],
        ]);

        $device = $devices->touch($request, $this->customer($request));

        if (! $device) {
            return $this->respondError('A valid X-Device-Id header (UUID) is required.', 422);
        }

        return $this->respondSuccess(['stored' => $collector->collect($device, $this->customer($request), $validated)]);
    }

    private function customer(Request $request): ?MobileCustomer
    {
        $user = $request->user();

        return $user instanceof MobileCustomer ? $user : null;
    }
}
