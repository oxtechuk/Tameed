<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Services;

use App\Modules\MobileApp\Models\MobileSettingRecord;
use Illuminate\Support\Facades\Cache;

/**
 * Mobile app configuration (admin → تطبيق الجوال → الإعدادات). Every value has a default.
 */
class MobileSettings
{
    public const OTP_CHANNELS = ['sms', 'whatsapp'];

    public const HOME_BLOCKS = ['slider', 'brands', 'featured', 'banners', 'new_arrivals', 'best_deals', 'home_bottom'];

    public const CACHE_KEY = 'mobile-app.settings';

    private const LIST_KEYS = ['home.blocks'];

    private ?MobileSettingRecord $record = null;

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'app_name' => ['ar' => '', 'en' => ''],
            'primary_color' => '#1877F2',
            'versions' => [
                'ios' => ['min_version' => '1.0.0', 'latest_version' => '1.0.0', 'store_url' => ''],
                'android' => ['min_version' => '1.0.0', 'latest_version' => '1.0.0', 'store_url' => ''],
            ],
            'maintenance' => [
                'enabled' => false,
                'message' => ['ar' => 'التطبيق تحت الصيانة، نرجع لك قريباً.', 'en' => 'The app is under maintenance, back soon.'],
            ],
            'auth' => [
                'guest_browsing' => true,
                'otp_channel' => 'sms',
                'otp_length' => 4,
                // Fixed login for the App Store / Google Play reviewers (no SMS is sent to this number).
                'review_phone' => '',
                'review_code' => '',
            ],
            'contact' => ['phone' => '', 'whatsapp' => '', 'email' => ''],
            'home' => [
                'blocks' => self::HOME_BLOCKS,
                'section_titles' => [
                    'featured' => ['ar' => 'سيارات مميزة', 'en' => 'Featured cars'],
                    'new_arrivals' => ['ar' => 'وصل حديثاً', 'en' => 'New arrivals'],
                    'best_deals' => ['ar' => 'أفضل العروض', 'en' => 'Best deals'],
                ],
            ],
            'retention_days' => 365,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $stored = (array) ($this->record()->data ?? []);
        $settings = array_replace_recursive(self::defaults(), $stored);

        foreach (self::LIST_KEYS as $listKey) {
            if (data_get($stored, $listKey) !== null) {
                data_set($settings, $listKey, array_values((array) data_get($stored, $listKey)));
            }
        }

        return $settings;
    }

    /**
     * Cached copy for the public app endpoints (cleared by update()).
     *
     * @return array<string, mixed>
     */
    public function cached(): array
    {
        return Cache::remember(self::CACHE_KEY, 3600, fn () => $this->all());
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->cached(), $key, $default);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): void
    {
        $record = $this->record();
        $data = array_replace_recursive((array) ($record->data ?? []), $values);

        foreach (self::LIST_KEYS as $listKey) {
            if (data_get($values, $listKey) !== null) {
                data_set($data, $listKey, array_values((array) data_get($values, $listKey)));
            }
        }

        $record->data = $data;
        $record->save();

        Cache::forget(self::CACHE_KEY);
        HomeBuilder::flush();
    }

    public function fresh(): self
    {
        $this->record = null;

        return $this;
    }

    private function record(): MobileSettingRecord
    {
        return $this->record ??= MobileSettingRecord::query()->firstOrNew(['id' => 1]);
    }
}
