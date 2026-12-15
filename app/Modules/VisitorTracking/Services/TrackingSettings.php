<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Services;

use App\Modules\VisitorTracking\Models\TrackingSettingRecord;
use Illuminate\Support\Facades\Cache;

/**
 * Visitor tracking configuration (admin → تتبع الزوار → الإعدادات).
 * Every value has a default, so the banner and tracking work right after install.
 */
class TrackingSettings
{
    /**
     * opt_in:  nothing is tracked until the visitor accepts (recommended, PDPL / GDPR style).
     * opt_out: tracked from the first page; the banner lets the visitor refuse.
     * none:    no banner; everything is tracked (consent handled elsewhere).
     */
    public const MODES = ['opt_in', 'opt_out', 'none'];

    public const POSITIONS = ['bottom', 'bottom-start', 'center'];

    public const CACHE_KEY = 'visitor-tracking.settings';

    private const LIST_KEYS = ['tracking.exclude_paths'];

    private ?TrackingSettingRecord $record = null;

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'enabled' => true,
            'consent_mode' => 'opt_in',
            'policy_version' => '1',
            'banner' => [
                'position' => 'bottom',
                'primary_color' => '#1877F2',
                'show_reopen_button' => true,
                'policy_url' => '/privacy',
                'ar' => [
                    'title' => 'نستخدم ملفات تعريف الارتباط (الكوكيز)',
                    'text' => 'نستخدم الكوكيز لتشغيل الموقع، ولتحليل الزيارات وتحسين تجربتك، ولعرض إعلانات تناسبك. تقدر تختار اللي يناسبك.',
                    'accept' => 'قبول الكل',
                    'reject' => 'رفض',
                    'customize' => 'تخصيص',
                    'save' => 'حفظ الاختيارات',
                    'policy_link' => 'سياسة الخصوصية',
                    'settings_button' => 'إعدادات الكوكيز',
                    'necessary_label' => 'ضرورية',
                    'necessary_desc' => 'لازمة لعمل الموقع وحفظ اختياراتك، ولا يمكن إيقافها.',
                    'analytics_label' => 'تحليلية',
                    'analytics_desc' => 'تساعدنا نفهم كيف تستخدم الموقع (الصفحات والسيارات اللي تشوفها) لنحسن الخدمة.',
                    'marketing_label' => 'تسويقية',
                    'marketing_desc' => 'تُستخدم لقياس الحملات الإعلانية (جوجل، ميتا، سناب، تيك توك) وعرض إعلانات مناسبة.',
                ],
                'en' => [
                    'title' => 'We use cookies',
                    'text' => 'We use cookies to run the site, analyse traffic to improve your experience, and show relevant ads. Choose what suits you.',
                    'accept' => 'Accept all',
                    'reject' => 'Reject',
                    'customize' => 'Customize',
                    'save' => 'Save choices',
                    'policy_link' => 'Privacy policy',
                    'settings_button' => 'Cookie settings',
                    'necessary_label' => 'Necessary',
                    'necessary_desc' => 'Required for the site to work and to remember your choices. Always on.',
                    'analytics_label' => 'Analytics',
                    'analytics_desc' => 'Help us understand how the site is used (pages and cars viewed) to improve it.',
                    'marketing_label' => 'Marketing',
                    'marketing_desc' => 'Used to measure ad campaigns (Google, Meta, Snapchat, TikTok) and show relevant ads.',
                ],
            ],
            'tracking' => [
                'page_views' => true,
                'clicks' => true,
                'exclude_paths' => ['/admin'],
            ],
            'retention_days' => 180,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $stored = (array) ($this->record()->data ?? []);
        $settings = array_replace_recursive(self::defaults(), $stored);

        // Lists are replaced as a whole (a recursive merge would keep default items the owner removed).
        foreach (self::LIST_KEYS as $listKey) {
            if (data_get($stored, $listKey) !== null) {
                data_set($settings, $listKey, array_values((array) data_get($stored, $listKey)));
            }
        }

        return $settings;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->all(), $key, $default);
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
    }

    public function isEnabled(): bool
    {
        return (bool) $this->get('enabled');
    }

    public function mode(): string
    {
        $mode = (string) $this->get('consent_mode');

        return in_array($mode, self::MODES, true) ? $mode : 'opt_in';
    }

    /**
     * What the storefront script needs (inlined in the page head, never contains secrets).
     *
     * @return array<string, mixed>
     */
    public function storefrontConfig(string $basePath = ''): array
    {
        // Read on every storefront page render: cached, cleared by update().
        $settings = Cache::remember(self::CACHE_KEY, 3600, fn () => $this->all());

        return [
            'enabled' => (bool) $settings['enabled'],
            'mode' => $this->mode(),
            'policy_version' => (string) $settings['policy_version'],
            'endpoint' => rtrim($basePath, '/').'/api/v1/store/tracking',
            'banner' => [
                'position' => $settings['banner']['position'],
                'primary_color' => $settings['banner']['primary_color'],
                'show_reopen_button' => (bool) $settings['banner']['show_reopen_button'],
                'policy_url' => $settings['banner']['policy_url'],
            ],
            'texts' => ['ar' => $settings['banner']['ar'], 'en' => $settings['banner']['en']],
            'tracking' => [
                'page_views' => (bool) $settings['tracking']['page_views'],
                'clicks' => (bool) $settings['tracking']['clicks'],
                'exclude_paths' => array_values((array) $settings['tracking']['exclude_paths']),
            ],
        ];
    }

    public function fresh(): self
    {
        $this->record = null;

        return $this;
    }

    private function record(): TrackingSettingRecord
    {
        return $this->record ??= TrackingSettingRecord::query()->firstOrNew(['id' => 1]);
    }
}
