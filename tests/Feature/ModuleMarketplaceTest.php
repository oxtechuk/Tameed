<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\MarketplaceLicense;
use App\Models\ModuleRegistry;
use App\Services\Modules\Marketplace\MarketplaceException;
use App\Services\Modules\Marketplace\ModuleInstaller;
use App\Services\Modules\Marketplace\ModulePackager;
use App\Services\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use ZipArchive;

class ModuleMarketplaceTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const CLIENT_KEY = 'skl_client_test_key';

    /** The base project's app/Modules (what the marketplace serves). */
    private string $hubModules;

    /** The client project's app/Modules (where downloads are installed). */
    private string $clientModules;

    private bool $hubFaked = false;

    private ?string $fakeSignature = null;

    protected function setUp(): void
    {
        parent::setUp();

        $root = storage_path('framework/testing/marketplace-'.uniqid());
        $this->hubModules = $root.'/hub';
        $this->clientModules = $root.'/client';
        File::ensureDirectoryExists($this->clientModules);

        $this->makeModule($this->hubModules, 'DemoWidget', 'demo-widget', '1.2.0');
        $this->makeModule($this->hubModules, 'VipWidget', 'vip-widget', '1.0.0', ['edition' => 'enterprise']);

        config([
            'sitekit.marketplace.url' => self::HUB,
            'sitekit.marketplace.license_key' => self::CLIENT_KEY,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->hubModules));
        File::deleteDirectory(app(ModulePackager::class)->storagePath());

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ base project (server) */

    public function test_catalog_requires_a_valid_license_and_flags_entitlement(): void
    {
        $this->serveFromHub();
        [, $key] = MarketplaceLicense::issue('Client A');
        [$revoked, $revokedKey] = MarketplaceLicense::issue('Client B');
        $revoked->update(['active' => false]);

        $this->getJson(route('api.v1.marketplace.modules'))->assertUnauthorized();
        $this->withToken($revokedKey)->getJson(route('api.v1.marketplace.modules'))->assertUnauthorized();

        $modules = collect($this->withToken($key)->getJson(route('api.v1.marketplace.modules'))
            ->assertOk()
            ->assertJsonPath('data.license.name', 'Client A')
            ->json('data.modules'))->keyBy('key');

        $this->assertTrue($modules['demo-widget']['entitled']);
        $this->assertFalse($modules['vip-widget']['entitled'], 'A standard license does not include enterprise modules.');
        $this->assertSame('1.2.0', $modules['demo-widget']['version']);
        $this->assertGreaterThan(0, $modules['demo-widget']['size']);
        $this->assertNotNull(MarketplaceLicense::query()->where('name', 'Client A')->value('last_seen_at'));
    }

    public function test_download_is_a_signed_package_with_the_module_disabled(): void
    {
        $this->serveFromHub();
        [$license, $key] = MarketplaceLicense::issue('Client A');

        $response = $this->withToken($key)->get(route('api.v1.marketplace.modules.download', 'demo-widget'))->assertOk();

        $bytes = (string) file_get_contents($response->baseResponse->getFile()->getPathname());
        $sha = hash('sha256', $bytes);
        $this->assertSame($sha, $response->headers->get('X-Module-Sha256'));
        $this->assertSame(hash_hmac('sha256', $sha, $license->key_hash), $response->headers->get('X-Module-Signature'));
        $this->assertSame('1.2.0', $response->headers->get('X-Module-Version'));

        $zip = $this->openZip($bytes);
        $manifest = json_decode((string) $zip->getFromName('DemoWidget/module.json'), true);
        $this->assertFalse($manifest['enabled']);
        $this->assertNotFalse($zip->locateName('DemoWidget/Services/Hello.php'));
    }

    public function test_licenses_only_get_their_modules_and_clients_cannot_serve(): void
    {
        $this->serveFromHub();
        [, $standard] = MarketplaceLicense::issue('Standard');
        [, $limited] = MarketplaceLicense::issue('Limited', 'enterprise', ['vip-widget']);

        $this->withToken($standard)->get(route('api.v1.marketplace.modules.download', 'vip-widget'))->assertForbidden();
        $this->withToken($limited)->get(route('api.v1.marketplace.modules.download', 'demo-widget'))->assertForbidden();
        $this->withToken($limited)->get(route('api.v1.marketplace.modules.download', 'vip-widget'))->assertOk();
        $this->withToken($standard)->get(route('api.v1.marketplace.modules.download', 'missing'))->assertNotFound();

        config(['sitekit.marketplace.serve' => false]);
        $this->withToken($standard)->getJson(route('api.v1.marketplace.modules'))->assertNotFound();
    }

    /* ------------------------------------------------------------------ client project */

    public function test_admin_downloads_and_installs_a_module(): void
    {
        $this->useClientModules();
        $this->fakeHubDownload('DemoWidget');

        $this->actingAs(Employee::factory()->admin()->create(), 'employee')
            ->postJson(route('api.v1.modules.download', 'demo-widget'))
            ->assertOk()
            ->assertJsonPath('data.key', 'demo-widget')
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.distribution', 'marketplace');

        $this->assertFileExists($this->clientModules.'/DemoWidget/Services/Hello.php');
        $this->assertTrue(Schema::hasTable('demo_widget_items'), 'The module migrations run on install.');
        $this->assertTrue(Permission::query()->where('name', 'manage-module-demo-widget')->exists());

        $registry = ModuleRegistry::query()->where('key', 'demo-widget')->firstOrFail();
        $this->assertTrue($registry->enabled);
        $this->assertSame('marketplace', $registry->config['source']);
        $this->assertSame('DemoWidget', $registry->config['directory']);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.self::CLIENT_KEY));
    }

    public function test_only_admins_install_and_a_tampered_package_is_rejected(): void
    {
        $this->useClientModules();
        $this->fakeHubDownload('DemoWidget', signature: str_repeat('0', 64));

        $this->actingAs(Employee::factory()->create(), 'employee')
            ->postJson(route('api.v1.modules.download', 'demo-widget'))
            ->assertForbidden();

        $this->actingAs(Employee::factory()->admin()->create(), 'employee')
            ->postJson(route('api.v1.modules.download', 'demo-widget'))
            ->assertStatus(422)
            ->assertJsonPath('message', 'The downloaded package failed verification (checksum or signature mismatch).');

        $this->assertDirectoryDoesNotExist($this->clientModules.'/DemoWidget');
        $this->assertFalse(ModuleRegistry::query()->where('key', 'demo-widget')->exists());
    }

    public function test_unsafe_packages_are_refused(): void
    {
        $this->useClientModules();
        $installer = app(ModuleInstaller::class);

        $cases = [
            'path traversal' => ['DemoWidget/module.json' => '{"key":"demo-widget"}', 'DemoWidget/../../evil.php' => '<?php'],
            'two folders' => ['DemoWidget/module.json' => '{"key":"demo-widget"}', 'Other/module.json' => '{"key":"other"}'],
            'foreign provider' => ['DemoWidget/module.json' => '{"key":"demo-widget","provider":"App\\\\Providers\\\\AppServiceProvider"}'],
            'no manifest' => ['DemoWidget/readme.md' => 'hello'],
        ];

        foreach ($cases as $case => $entries) {
            $zipPath = $this->zipFromEntries($entries);

            try {
                $installer->installArchive($zipPath);
                $this->fail("The [{$case}] package should be refused.");
            } catch (MarketplaceException) {
                $this->assertDirectoryDoesNotExist($this->clientModules.'/DemoWidget', $case);
            } finally {
                File::delete($zipPath);
            }
        }

        $this->assertFileDoesNotExist(storage_path('app/sitekit-modules/evil.php'));
    }

    public function test_update_keeps_the_disabled_state_and_remove_needs_a_disabled_module(): void
    {
        $this->useClientModules();
        $admin = Employee::factory()->admin()->create();
        $this->fakeHubDownload('DemoWidget');
        $this->actingAs($admin, 'employee')->postJson(route('api.v1.modules.download', 'demo-widget'))->assertOk();

        $this->actingAs($admin, 'employee')->deleteJson(route('api.v1.modules.remove', 'demo-widget'))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Disable the module before removing it.');

        $this->actingAs($admin, 'employee')->postJson(route('api.v1.modules.disable', 'demo-widget'))->assertOk();
        $this->assertFalse(ModuleRegistry::query()->where('key', 'demo-widget')->value('enabled'));

        // A newer version on the hub: the update keeps the module disabled.
        File::put($this->hubModules.'/DemoWidget/module.json', json_encode($this->manifest('demo-widget', 'DemoWidget', '1.3.0')));
        $this->fakeHubDownload('DemoWidget');
        $this->actingAs($admin, 'employee')->postJson(route('api.v1.modules.download', 'demo-widget'))
            ->assertOk()
            ->assertJsonPath('data.version', '1.3.0')
            ->assertJsonPath('data.enabled', false);

        $this->actingAs($admin, 'employee')->deleteJson(route('api.v1.modules.remove', 'demo-widget'))->assertOk();
        $this->assertDirectoryDoesNotExist($this->clientModules.'/DemoWidget');
        $this->assertFalse(ModuleRegistry::query()->where('key', 'demo-widget')->exists());
        $this->assertTrue(Schema::hasTable('demo_widget_items'), 'Removing the files keeps the data.');
    }

    public function test_restore_keeps_modules_deleted_by_a_core_release_and_downloads_missing_ones(): void
    {
        $this->useClientModules();

        // Before the deploy the module was tracked in git; the backup taken by deploy.sh still has it.
        $backup = dirname($this->hubModules).'/previous';
        File::copyDirectory($this->hubModules.'/DemoWidget', $backup.'/DemoWidget');

        $this->artisan('sitekit:modules:restore', ['--backup' => $backup])->assertSuccessful();

        $this->assertFileExists($this->clientModules.'/DemoWidget/module.json');
        $this->assertSame('marketplace', app(ModuleManager::class)->find('demo-widget')['distribution']);
        $this->assertTrue(ModuleRegistry::query()->where('key', 'demo-widget')->value('enabled'));

        // A new server: the folder is missing, the registry remembers it, so it is downloaded again.
        File::deleteDirectory($this->clientModules.'/DemoWidget');
        $this->fakeHubDownload('DemoWidget');

        $this->artisan('sitekit:modules:restore')->assertSuccessful();

        $this->assertFileExists($this->clientModules.'/DemoWidget/Services/Hello.php');
        $this->assertTrue(app(ModuleManager::class)->find('demo-widget')['enabled']);
    }

    public function test_marketplace_page_merges_the_catalog_with_installed_modules(): void
    {
        $this->useClientModules();
        $admin = Employee::factory()->admin()->create();
        $this->makeModule($this->clientModules, 'DemoWidget', 'demo-widget', '1.0.0', ['distribution' => 'marketplace']);

        Http::fake([self::HUB.'/api/v1/marketplace/modules' => Http::response(['success' => true, 'data' => [
            'license' => ['name' => 'Client A', 'edition' => 'standard'],
            'modules' => [
                ['key' => 'demo-widget', 'name' => 'Demo', 'version' => '1.2.0', 'edition' => 'standard', 'entitled' => true, 'size' => 1200],
                ['key' => 'vip-widget', 'name' => 'VIP', 'version' => '1.0.0', 'edition' => 'enterprise', 'entitled' => false, 'size' => 900],
            ],
        ]])]);

        $modules = collect($this->actingAs($admin, 'employee')->getJson(route('api.v1.modules.marketplace'))
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.error', null)
            ->json('data.modules'))->keyBy('key');

        $this->assertTrue($modules['demo-widget']['installed']);
        $this->assertSame('1.0.0', $modules['demo-widget']['installed_version']);
        $this->assertTrue($modules['demo-widget']['update_available']);
        $this->assertFalse($modules['vip-widget']['installed']);
        $this->assertFalse($modules['vip-widget']['available'], 'Enterprise modules need SITEKIT_EDITION=enterprise.');

        config(['sitekit.marketplace.license_key' => null]);
        $this->actingAs($admin, 'employee')->getJson(route('api.v1.modules.marketplace'))
            ->assertOk()
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.modules', []);
    }

    public function test_license_commands_issue_list_and_revoke(): void
    {
        $this->artisan('sitekit:license:issue', ['name' => 'Nawaf Auto', '--edition' => 'enterprise', '--modules' => 'whatsapp,mobile-app'])
            ->expectsOutputToContain('SITEKIT_LICENSE_KEY=skl_')
            ->assertSuccessful();

        $license = MarketplaceLicense::query()->firstOrFail();
        $this->assertSame('enterprise', $license->edition);
        $this->assertSame(['whatsapp', 'mobile-app'], $license->modules);

        $this->artisan('sitekit:license:list', ['--revoke' => $license->id])->assertSuccessful();
        $this->assertFalse($license->fresh()->isUsable());
    }

    /* ------------------------------------------------------------------ helpers */

    private function serveFromHub(): void
    {
        config(['sitekit.marketplace.serve' => true]);
        $this->app->instance(ModuleManager::class, new ModuleManager($this->hubModules));
    }

    private function useClientModules(): void
    {
        $this->app->instance(ModuleManager::class, new ModuleManager($this->clientModules));
    }

    /**
     * Fake the hub's download endpoint with a real package of the hub's module.
     */
    private function fakeHubDownload(string $directory, ?string $signature = null): void
    {
        $this->fakeSignature = $signature;
        if ($this->hubFaked) {
            return;
        }
        $this->hubFaked = true;

        // Packaged on every request, so a module changed on the hub is served in its new version.
        Http::fake([self::HUB.'/api/v1/marketplace/modules/*/download' => function () use ($directory) {
            $module = (new ModuleManager($this->hubModules))->all()->firstWhere('directory', $directory);
            $package = app(ModulePackager::class)->package($module);

            return Http::response((string) file_get_contents($package['path']), 200, [
                'Content-Type' => 'application/zip',
                'X-Module-Version' => $package['version'],
                'X-Module-Sha256' => $package['sha256'],
                'X-Module-Signature' => $this->fakeSignature ?? hash_hmac('sha256', $package['sha256'], MarketplaceLicense::hashKey(self::CLIENT_KEY)),
            ]);
        }]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function makeModule(string $root, string $directory, string $key, string $version, array $extra = []): void
    {
        $path = $root.'/'.$directory;
        File::ensureDirectoryExists($path.'/Services');
        File::ensureDirectoryExists($path.'/database/migrations');

        File::put($path.'/module.json', json_encode([...$this->manifest($key, $directory, $version), ...$extra]));
        File::put($path.'/Services/Hello.php', "<?php\n\nnamespace App\\Modules\\{$directory}\\Services;\n\nclass Hello {}\n");

        $table = str_replace('-', '_', $key).'_items';
        File::put($path."/database/migrations/2026_01_01_000000_create_{$table}.php", <<<PHP
            <?php

            use Illuminate\\Database\\Migrations\\Migration;
            use Illuminate\\Database\\Schema\\Blueprint;
            use Illuminate\\Support\\Facades\\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    if (! Schema::hasTable('{$table}')) {
                        Schema::create('{$table}', fn (Blueprint \$table) => \$table->id());
                    }
                }
            };
            PHP);
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(string $key, string $directory, string $version): array
    {
        return [
            'key' => $key,
            'name' => ucfirst($directory),
            'version' => $version,
            'enabled' => true,
            'distribution' => 'marketplace',
            'permissions' => ["manage-module-{$key}"],
        ];
    }

    private function openZip(string $bytes): ZipArchive
    {
        $path = tempnam(sys_get_temp_dir(), 'mkt');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $zip->open($path);

        return $zip;
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function zipFromEntries(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mkt').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }
}
