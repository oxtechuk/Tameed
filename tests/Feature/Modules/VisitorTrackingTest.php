<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use App\Models\Employee;
use App\Models\Lead;
use App\Modules\VisitorTracking\Console\PruneTrackingCommand;
use App\Modules\VisitorTracking\Models\TrackingConsent;
use App\Modules\VisitorTracking\Models\TrackingEvent;
use App\Modules\VisitorTracking\Models\TrackingSession;
use App\Modules\VisitorTracking\Models\TrackingVisitor;
use App\Modules\VisitorTracking\Services\TrackingSettings;
use App\Modules\VisitorTracking\VisitorTrackingServiceProvider;
use App\Services\Modules\ModuleManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\RequiresModule;
use Tests\TestCase;

#[RequiresModule('VisitorTracking')]
class VisitorTrackingTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private string $visitorId;

    protected function setUp(): void
    {
        parent::setUp();

        // The module ships "not installed": install it the way the admin does, then load it in this app.
        app(ModuleManager::class)->install('visitor-tracking');
        $this->app->register(VisitorTrackingServiceProvider::class);
        // Registered after boot: index the new route names (done by the router at boot in real requests).
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->visitorId = (string) Str::uuid();
        RateLimiter::clear('127.0.0.1');
    }

    protected function tearDown(): void
    {
        File::delete(config('sitekit.modules.state_path'));

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function batch(array $overrides = []): array
    {
        return array_merge([
            'visitor_id' => $this->visitorId,
            'session_id' => (string) Str::uuid(),
            'sent_at' => now()->getTimestampMs(),
            'consent' => ['analytics' => true, 'marketing' => false],
            'context' => ['landing' => '/', 'utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'ramadan', 'language' => 'ar'],
            'events' => [
                ['type' => 'page_view', 'path' => '/', 'title' => 'الرئيسية', 'ts' => now()->getTimestampMs()],
                ['type' => 'car_view', 'name' => 'كامري 2025', 'path' => '/cars/camry-2025', 'properties' => ['slug' => 'camry-2025', 'nested' => ['x' => 1]]],
                ['type' => 'page_view', 'path' => '/cars/camry-2025?ref=home'],
            ],
        ], $overrides);
    }

    private function collect(array $payload, string $userAgent = self::BROWSER): TestResponse
    {
        return $this->withHeader('User-Agent', $userAgent)->postJson(route('v1.store.api.tracking.collect'), $payload);
    }

    public function test_the_storefront_shell_loads_consent_defaults_before_the_pixels(): void
    {
        $this->withoutVite();

        $html = $this->get(route('store.home'))->assertOk()->getContent();

        $this->assertStringContainsString('window.__SK_TRACKING__', $html);
        $this->assertStringContainsString("gtag('consent', 'default'", $html);
        $this->assertStringContainsString('/api/v1/store/tracking/tracking.js?v=', $html);
    }

    public function test_the_shell_has_no_tracking_when_disabled_in_the_settings(): void
    {
        $this->withoutVite();
        app(TrackingSettings::class)->update(['enabled' => false]);

        $this->assertStringNotContainsString('__SK_TRACKING__', $this->get(route('store.home'))->assertOk()->getContent());
    }

    public function test_the_tracker_script_is_served_from_the_module(): void
    {
        $this->get(route('visitor-tracking.script', ['file' => 'tracking.js', 'v' => '1']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/javascript; charset=utf-8');

        $this->get('/api/v1/store/tracking/secret.js')->assertNotFound();
    }

    public function test_nothing_is_stored_without_analytics_consent_in_opt_in_mode(): void
    {
        $this->collect($this->batch(['consent' => ['analytics' => false]]))->assertOk()->assertJsonPath('data.stored', 0);
        $this->collect($this->batch(['consent' => null]))->assertOk()->assertJsonPath('data.stored', 0);

        $this->assertDatabaseCount('vt_visitors', 0);
    }

    public function test_opt_out_mode_tracks_until_the_visitor_refuses(): void
    {
        app(TrackingSettings::class)->update(['consent_mode' => 'opt_out']);

        $this->collect($this->batch(['consent' => null]))->assertOk()->assertJsonPath('data.stored', 3);
        $this->collect($this->batch(['consent' => ['analytics' => false]]))->assertOk()->assertJsonPath('data.stored', 0);
    }

    public function test_a_batch_creates_the_visitor_session_and_events_with_the_traffic_source(): void
    {
        $this->collect($this->batch())->assertOk()->assertJsonPath('data.stored', 3);

        $visitor = TrackingVisitor::query()->sole();
        $this->assertSame($this->visitorId, $visitor->uuid);
        $this->assertSame('mobile', $visitor->device);
        $this->assertSame('iOS', $visitor->os);
        $this->assertSame('Google Ads', $visitor->first_channel);
        $this->assertSame('ramadan', $visitor->first_utm_campaign);
        $this->assertSame(1, $visitor->sessions_count);
        $this->assertSame(2, $visitor->pageviews_count);

        $session = TrackingSession::query()->sole();
        $this->assertSame(2, $session->pageviews);
        $this->assertSame('/', $session->landing_page);
        $this->assertSame('/cars/camry-2025', $session->exit_page);

        $carView = TrackingEvent::query()->where('type', 'car_view')->sole();
        // Only scalar properties are kept.
        $this->assertSame(['slug' => 'camry-2025'], $carView->properties);
    }

    public function test_a_second_batch_of_the_same_session_does_not_open_a_new_visit(): void
    {
        $sessionId = (string) Str::uuid();
        $this->collect($this->batch(['session_id' => $sessionId]))->assertOk();
        $this->collect($this->batch(['session_id' => $sessionId, 'events' => [['type' => 'page_view', 'path' => '/offers'], ['type' => 'heartbeat']]]))->assertOk()
            ->assertJsonPath('data.stored', 1);

        $this->assertDatabaseCount('vt_sessions', 1);
        $this->assertSame(3, TrackingSession::query()->sole()->pageviews);
        $this->assertSame('/offers', TrackingSession::query()->sole()->exit_page);
    }

    public function test_a_session_id_from_another_browser_is_not_shared(): void
    {
        $sessionId = (string) Str::uuid();
        $this->collect($this->batch(['session_id' => $sessionId]))->assertOk();
        $this->collect($this->batch(['session_id' => $sessionId, 'visitor_id' => (string) Str::uuid()]))->assertOk();

        $this->assertDatabaseCount('vt_sessions', 2);
        $this->assertSame(1, TrackingSession::query()->where('uuid', $sessionId)->count());
    }

    public function test_bots_and_server_only_events_are_ignored(): void
    {
        $this->collect($this->batch(), 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')
            ->assertOk()->assertJsonPath('data.stored', 0);

        $this->collect($this->batch(['events' => [['type' => 'lead_created', 'name' => 'fake']]]))->assertOk()->assertJsonPath('data.stored', 0);

        $this->collect($this->batch(['events' => [['type' => 'Bad Type!']]]))->assertUnprocessable();
    }

    public function test_consent_decisions_are_logged_and_a_visitor_is_kept_only_with_analytics(): void
    {
        $this->withHeader('User-Agent', self::BROWSER)->postJson(route('v1.store.api.tracking.consent'), [
            'visitor_id' => $this->visitorId, 'action' => 'reject_all', 'analytics' => false, 'marketing' => false,
        ])->assertOk();
        $this->assertDatabaseCount('vt_visitors', 0);

        $this->withHeader('User-Agent', self::BROWSER)->postJson(route('v1.store.api.tracking.consent'), [
            'visitor_id' => $this->visitorId, 'action' => 'custom', 'analytics' => true, 'marketing' => false, 'policy_version' => '2',
        ])->assertOk();

        $this->assertTrue(TrackingVisitor::query()->sole()->consent_analytics);
        $this->assertSame(['reject_all', 'custom'], TrackingConsent::query()->orderBy('id')->pluck('action')->all());
        $this->assertSame('2', TrackingConsent::query()->latest('id')->first()->policy_version);
        $this->assertNotNull(TrackingConsent::query()->first()->ip_hash);
    }

    public function test_a_lead_created_from_the_storefront_is_linked_to_the_visitor(): void
    {
        $this->collect($this->batch())->assertOk();

        $this->app->instance('request', Request::create('/api/v1/store/contact', 'POST', [], ['sk_vid' => $this->visitorId]));
        $lead = Lead::factory()->create(['client_name' => 'سعد', 'client_phone' => '0501234567']);

        $visitor = TrackingVisitor::query()->sole();
        $this->assertSame($lead->id, $visitor->lead_id);
        $this->assertSame('سعد', $visitor->name);
        $this->assertDatabaseHas('vt_events', ['visitor_id' => $visitor->id, 'type' => 'lead_created']);
    }

    public function test_the_visitor_header_links_leads_for_storefronts_on_another_origin(): void
    {
        $this->collect($this->batch())->assertOk();

        $request = Request::create('/api/v1/store/calculator/lead', 'POST');
        $request->headers->set('X-Sitekit-Visitor', $this->visitorId);
        $this->app->instance('request', $request);
        $lead = Lead::factory()->create();

        $this->assertSame($lead->id, TrackingVisitor::query()->sole()->lead_id);
    }

    public function test_a_lead_typed_in_the_admin_is_never_linked_to_the_employees_browser(): void
    {
        $this->collect($this->batch())->assertOk();

        $this->app->instance('request', Request::create('/api/v1/leads', 'POST', [], ['sk_vid' => $this->visitorId]));
        Lead::factory()->create();

        $this->assertNull(TrackingVisitor::query()->sole()->lead_id);
    }

    public function test_admin_sees_stats_and_visitors_and_others_need_the_module_permission(): void
    {
        $this->collect($this->batch())->assertOk();
        $admin = Employee::factory()->admin()->create();
        $sales = Employee::factory()->create(['role' => 'sales']);

        $this->actingAs($admin, 'employee')->getJson(route('api.v1.visitor-tracking.stats'))
            ->assertOk()
            ->assertJsonPath('data.totals.visitors', 1)
            ->assertJsonPath('data.totals.pageviews', 2)
            ->assertJsonPath('data.channels.0.channel', 'Google Ads')
            ->assertJsonPath('data.top_cars.0.name', 'كامري 2025');

        $this->actingAs($admin, 'employee')->getJson(route('api.v1.visitor-tracking.visitors'))
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $this->visitorId)
            ->assertJsonPath('meta.total', 1);

        $visitor = TrackingVisitor::query()->sole();
        $this->actingAs($admin, 'employee')->getJson(route('api.v1.visitor-tracking.visitors.show', $visitor))
            ->assertOk()
            ->assertJsonCount(3, 'data.events')
            ->assertJsonCount(1, 'data.sessions');

        $this->actingAs($sales, 'employee')->getJson(route('api.v1.visitor-tracking.stats'))->assertForbidden();
        $this->actingAs($sales, 'employee')->getJson(route('api.v1.visitor-tracking.settings'))->assertForbidden();

        $sales->givePermissionTo(Permission::findByName('manage-module-visitor-tracking', 'employee'));
        $this->actingAs($sales->fresh(), 'employee')->getJson(route('api.v1.visitor-tracking.stats'))->assertOk();
    }

    public function test_the_lead_journey_follows_the_lead_policy(): void
    {
        $this->collect($this->batch())->assertOk();
        $lead = Lead::factory()->create();
        TrackingVisitor::query()->update(['lead_id' => $lead->id]);

        $this->actingAs(Employee::factory()->admin()->create(), 'employee')
            ->getJson(route('api.v1.visitor-tracking.leads.journey', $lead))
            ->assertOk()
            ->assertJsonPath('data.visitors.0.first_channel', 'Google Ads')
            ->assertJsonCount(3, 'data.events');

        $this->actingAs(Employee::factory()->create(['role' => 'sales']), 'employee')
            ->getJson(route('api.v1.visitor-tracking.leads.journey', $lead))
            ->assertForbidden();
    }

    public function test_admin_updates_the_banner_and_the_storefront_config_follows(): void
    {
        $admin = Employee::factory()->admin()->create();

        $this->actingAs($admin, 'employee')->putJson(route('api.v1.visitor-tracking.settings.update'), [
            'settings' => [
                'consent_mode' => 'opt_out',
                'banner' => ['position' => 'center', 'ar' => ['title' => 'خصوصيتك تهمنا']],
                'tracking' => ['exclude_paths' => ['/checkout']],
            ],
        ])->assertOk()->assertJsonPath('data.settings.banner.ar.title', 'خصوصيتك تهمنا');

        $this->getJson(route('v1.store.api.tracking.config'))
            ->assertOk()
            ->assertJsonPath('data.mode', 'opt_out')
            ->assertJsonPath('data.banner.position', 'center')
            ->assertJsonPath('data.texts.ar.title', 'خصوصيتك تهمنا')
            ->assertJsonPath('data.texts.ar.accept', 'قبول الكل')
            ->assertJsonPath('data.tracking.exclude_paths', ['/checkout']);

        $this->actingAs($admin, 'employee')->putJson(route('api.v1.visitor-tracking.settings.update'), [
            'settings' => ['consent_mode' => 'track_everyone', 'banner' => ['primary_color' => 'red']],
        ])->assertUnprocessable();
    }

    public function test_prune_deletes_old_anonymous_visitors_but_keeps_customers(): void
    {
        $this->collect($this->batch())->assertOk();
        $lead = Lead::factory()->create();
        $customer = TrackingVisitor::query()->create(['uuid' => (string) Str::uuid(), 'lead_id' => $lead->id, 'last_seen_at' => now()->subYear()]);
        TrackingVisitor::query()->where('uuid', $this->visitorId)->update(['last_seen_at' => now()->subYear()]);
        $recent = TrackingVisitor::query()->create(['uuid' => (string) Str::uuid(), 'last_seen_at' => now()]);

        // The provider was registered after the console kernel started: add its command by hand.
        $this->app->make(Kernel::class)->registerCommand($this->app->make(PruneTrackingCommand::class));
        $this->artisan('visitor-tracking:prune')->assertSuccessful();

        $this->assertDatabaseMissing('vt_visitors', ['uuid' => $this->visitorId]);
        $this->assertDatabaseHas('vt_visitors', ['id' => $customer->id]);
        $this->assertDatabaseHas('vt_visitors', ['id' => $recent->id]);
        $this->assertDatabaseCount('vt_events', 0);
    }
}
