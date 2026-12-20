<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Services;

use App\Modules\MobileApp\Models\MobileCustomer;
use App\Modules\MobileApp\Models\MobileDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The app sends its install id on every request (X-Device-Id, a UUID it generates once),
 * plus X-Platform (ios|android) and X-App-Version. This keeps one row per install.
 */
class DeviceRegistry
{
    public const HEADER_DEVICE = 'X-Device-Id';

    public const HEADER_PLATFORM = 'X-Platform';

    public const HEADER_VERSION = 'X-App-Version';

    public function deviceId(Request $request): ?string
    {
        $uuid = $request->header(self::HEADER_DEVICE);

        return is_string($uuid) && Str::isUuid($uuid) ? strtolower($uuid) : null;
    }

    /**
     * Find or create the device of this request (null when the app sent no valid id).
     *
     * @param  array<string, mixed>  $attributes  platform, app_version, os_version, model, locale, push_token
     */
    public function touch(Request $request, ?MobileCustomer $customer = null, array $attributes = []): ?MobileDevice
    {
        $uuid = $this->deviceId($request);
        if (! $uuid) {
            return null;
        }

        $platform = strtolower((string) ($attributes['platform'] ?? $request->header(self::HEADER_PLATFORM, '')));
        $version = (string) ($attributes['app_version'] ?? $request->header(self::HEADER_VERSION, ''));

        $device = MobileDevice::query()->firstOrNew(['uuid' => $uuid]);
        $device->first_seen_at ??= now();
        $device->last_seen_at = now();

        $device->fill(array_filter([
            'platform' => in_array($platform, MobileDevice::PLATFORMS, true) ? $platform : null,
            'app_version' => $version !== '' ? Str::limit($version, 30, '') : null,
            'os_version' => isset($attributes['os_version']) ? Str::limit((string) $attributes['os_version'], 30, '') : null,
            'model' => isset($attributes['model']) ? Str::limit((string) $attributes['model'], 80, '') : null,
            'locale' => isset($attributes['locale']) ? Str::limit((string) $attributes['locale'], 5, '') : null,
            'push_token' => isset($attributes['push_token']) ? Str::limit((string) $attributes['push_token'], 255, '') : null,
        ], fn ($value) => $value !== null));

        // The device follows whoever is logged in on it now.
        if ($customer) {
            $device->customer_id = $customer->id;
        }

        $device->save();

        return $device;
    }
}
