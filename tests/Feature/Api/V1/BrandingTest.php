<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Models\Employee;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BrandingTest extends TestCase
{
    use RefreshDatabase;

    private Employee $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = Employee::factory()->admin()->create();
    }

    public function test_can_retrieve_branding_with_defaults(): void
    {
        $response = $this->actingAs($this->admin, 'employee')
            ->getJson('/api/v1/branding');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.primary_color', '#002F29')
            ->assertJsonPath('data.safe_mode', false)
            ->assertJsonPath('data.child_theme.enabled', false);
    }

    public function test_branding_respects_child_theme_and_safe_mode_settings(): void
    {
        Setting::create(['key' => 'theme_child_enabled', 'value' => true]);
        Setting::create(['key' => 'theme_child_primary_color', 'value' => '#1A56DB']);
        Setting::create(['key' => 'theme_child_target_scope', 'value' => 'store_only']);
        Setting::create(['key' => 'theme_safe_mode', 'value' => true]);

        $response = $this->actingAs($this->admin, 'employee')
            ->getJson('/api/v1/branding');

        $response->assertOk()
            ->assertJsonPath('data.safe_mode', true)
            ->assertJsonPath('data.child_theme.enabled', true)
            ->assertJsonPath('data.child_theme.primary_color', '#1A56DB')
            ->assertJsonPath('data.child_theme.target_scope', 'store_only');
    }

    public function test_admin_shell_inlines_branding_so_the_first_paint_has_tenant_colors(): void
    {
        Setting::create(['key' => 'theme_child_enabled', 'value' => true]);
        Setting::create(['key' => 'theme_child_primary_color', 'value' => '#1A56DB']);
        Setting::create(['key' => 'theme_child_border_radius', 'value' => '8px']);

        $html = (string) $this->actingAs($this->admin, 'employee')->get(route('admin.spa'))->assertOk()->getContent();

        $this->assertStringContainsString('<style id="tenant-boot-branding">html:root{--tenant-primary:#1A56DB;', $html);
        $this->assertStringContainsString('--app-radius:8px;', $html);
        $this->assertStringContainsString('window.__BOOT_BRANDING__ = {', $html);

        // The login page gets it too.
        $this->assertStringContainsString('tenant-boot-branding', (string) $this->get(route('admin.spa', ['any' => 'login']))->getContent());
    }

    public function test_admin_shell_ignores_store_only_themes_and_unsafe_values(): void
    {
        Setting::create(['key' => 'theme_child_enabled', 'value' => true]);
        Setting::create(['key' => 'theme_child_primary_color', 'value' => 'red;}body{display:none']);
        Setting::create(['key' => 'theme_child_border_radius', 'value' => '1px;}</style><script>alert(1)</script>']);

        $html = (string) $this->actingAs($this->admin, 'employee')->get(route('admin.spa'))->getContent();

        $this->assertStringContainsString('html:root{--tenant-primary:#002F29;', $html);
        $this->assertStringContainsString('--app-radius:12px;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);

        Setting::query()->where('key', 'theme_child_primary_color')->update(['value' => '#1A56DB']);
        Setting::create(['key' => 'theme_child_target_scope', 'value' => 'store_only']);

        $html = (string) $this->actingAs($this->admin, 'employee')->get(route('admin.spa'))->getContent();
        $this->assertStringContainsString('html:root{--tenant-primary:#002F29;', $html);
    }
}
