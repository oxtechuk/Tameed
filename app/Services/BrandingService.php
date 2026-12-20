<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyBranding;
use App\Models\Setting;

/**
 * Tenant branding of the admin panel (company colors, logo, child theme).
 * Served by GET /api/v1/branding and inlined in the admin shell so the panel's
 * first paint already uses the tenant's colors and logo.
 */
class BrandingService
{
    private const HEX_PATTERN = '/^#[0-9A-Fa-f]{6}$/';

    private const DEFAULTS = [
        'primary_color' => '#002F29',
        'primary_hover_color' => '#001F1B',
        'secondary_color' => '#D5F500',
        'accent_color' => '#D5F500',
        'sidebar_bg_color' => '#002F29',
    ];

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $company = Company::where('is_active', true)->first();

        $branding = $company
            ? CompanyBranding::where('company_id', $company->id)
                ->where('is_active', true)
                ->latest()
                ->first()
            : null;

        $logoUrl = asset('images/logo.png');
        if ($branding?->logo_path) {
            $logoUrl = str_starts_with($branding->logo_path, 'images/') || str_starts_with($branding->logo_path, 'http')
                ? asset($branding->logo_path)
                : asset('storage/'.$branding->logo_path);
        }

        $settings = Setting::whereIn('key', [
            'theme_child_enabled',
            'theme_child_primary_color',
            'theme_child_secondary_color',
            'theme_child_accent_color',
            'theme_child_sidebar_bg_color',
            'theme_child_border_radius',
            'theme_child_custom_css',
            'theme_child_target_scope',
            'theme_safe_mode',
            'admin_sidebar_color',
        ])->pluck('value', 'key');

        // Settings → Appearance "sidebar color" is the direct control, so it wins over the company and child theme colors.
        $sidebarColor = $this->isHex($settings['admin_sidebar_color'] ?? null) ? (string) $settings['admin_sidebar_color'] : null;

        return [
            'company_name' => $company?->name ?? 'Tameed',
            'logo_url' => $logoUrl,
            'primary_color' => $this->resolveColor($branding?->primary_color, 'primary_color'),
            'primary_hover_color' => $this->resolveColor($branding?->primary_hover_color, 'primary_hover_color'),
            'secondary_color' => $this->resolveColor($branding?->secondary_color, 'secondary_color'),
            'accent_color' => $this->resolveColor($branding?->accent_color, 'accent_color'),
            'sidebar_bg_color' => $sidebarColor ?? $this->resolveColor($branding?->sidebar_bg_color, 'sidebar_bg_color'),
            'safe_mode' => (bool) ($settings['theme_safe_mode'] ?? false),
            'child_theme' => [
                'enabled' => (bool) ($settings['theme_child_enabled'] ?? false),
                'primary_color' => $settings['theme_child_primary_color'] ?? null,
                'secondary_color' => $settings['theme_child_secondary_color'] ?? null,
                'accent_color' => $settings['theme_child_accent_color'] ?? null,
                'sidebar_bg_color' => $sidebarColor ? null : ($settings['theme_child_sidebar_bg_color'] ?? null),
                'border_radius' => $settings['theme_child_border_radius'] ?? '12px',
                'custom_css' => $settings['theme_child_custom_css'] ?? '',
                'target_scope' => $settings['theme_child_target_scope'] ?? 'both',
            ],
        ];
    }

    /**
     * The CSS variables the admin panel uses, resolved exactly like the React BrandingProvider
     * (child theme wins unless it targets the store only). Only safe values are returned.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public function adminCssVariables(array $payload): array
    {
        $child = (array) ($payload['child_theme'] ?? []);
        $childActive = ! empty($child['enabled']) && ($child['target_scope'] ?? 'both') !== 'store_only';
        $pick = fn (string $key): string => $childActive && $this->isHex($child[$key] ?? null) ? (string) $child[$key] : (string) $payload[$key];

        $primary = $pick('primary_color');
        $radius = (string) ($childActive ? ($child['border_radius'] ?? '12px') : '12px');

        return [
            '--tenant-primary' => $primary,
            '--tenant-primary-hover' => $primary,
            '--tenant-secondary' => $pick('secondary_color'),
            '--tenant-accent' => $pick('accent_color'),
            '--tenant-sidebar-bg' => $pick('sidebar_bg_color'),
            '--app-radius' => preg_match('/^\d{1,2}(\.\d+)?(px|rem)$/', $radius) ? $radius : '12px',
        ];
    }

    private function resolveColor(?string $value, string $key): string
    {
        return $this->isHex($value) ? (string) $value : self::DEFAULTS[$key];
    }

    private function isHex(mixed $value): bool
    {
        return is_string($value) && preg_match(self::HEX_PATTERN, $value) === 1;
    }
}
