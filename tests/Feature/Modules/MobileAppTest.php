<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use App\Models\Booking;
use App\Models\Car;
use App\Models\Employee;
use App\Models\Lead;
use App\Models\User;
use App\Modules\MobileApp\Console\PruneMobileAnalyticsCommand;
use App\Modules\MobileApp\Contracts\OtpSender;
use App\Modules\MobileApp\MobileAppServiceProvider;
use App\Modules\MobileApp\Models\MobileBanner;
use App\Modules\MobileApp\Models\MobileCustomer;
use App\Modules\MobileApp\Models\MobileDevice;
use App\Modules\MobileApp\Models\MobileEvent;
use App\Modules\MobileApp\Models\MobileFeaturedCar;
use App\Modules\MobileApp\Models\MobileSession;
use App\Modules\MobileApp\Services\MobileSettings;
use App\Services\Modules\ModuleManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\RequiresModule;
use Tests\TestCase;

#[RequiresModule('MobileApp')]
class MobileAppTest extends TestCase
{
    use RefreshDatabase;

    private FakeOtpSender $sms;

    private string $deviceId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['sitekit.edition' => 'enterprise']);

        $this->sms = new FakeOtpSender;
        $this->app->instance(OtpSender::class, $this->sms);

        app(ModuleManager::class)->install('mobile-app');
        $this->app->register(MobileAppServiceProvider::class);
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->deviceId = (string) Str::uuid();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        // install() writes module.json: leave the module shipped disabled.
        app(ModuleManager::class)->disable('mobile-app');

        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private function appHeaders(?string $token = null): array
    {
        return array_filter([
            'X-Device-Id' => $this->deviceId,
            'X-Platform' => 'ios',
            'X-App-Version' => '1.2.0',
            'Accept-Language' => 'ar',
            'Authorization' => $token ? "Bearer {$token}" : null,
        ]);
    }

    private function login(string $phone = '0551234567', array $extra = []): TestResponse
    {
        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.send'), ['phone' => $phone])->assertOk();

        return $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.verify'), [
            'phone' => $phone,
            'code' => $this->sms->lastCode(),
            ...$extra,
        ]);
    }

    private function token(string $phone = '0551234567'): string
    {
        return (string) $this->login($phone, ['name' => 'سعد'])->assertOk()->json('data.token');
    }

    /* ------------------------------------------------------------------ Edition gate */

    public function test_the_module_cannot_be_enabled_on_the_standard_edition(): void
    {
        $manager = app(ModuleManager::class);
        $manager->disable('mobile-app');
        config(['sitekit.edition' => 'standard']);

        $this->assertFalse($manager->isAvailable('mobile-app'));
        $this->assertFalse($manager->enable('mobile-app'));
        $this->assertFalse($manager->find('mobile-app')['enabled']);

        $this->actingAs(Employee::factory()->admin()->create(), 'employee')
            ->postJson(route('api.v1.modules.enable', 'mobile-app'))
            ->assertForbidden();

        config(['sitekit.edition' => 'enterprise']);
        $this->assertTrue($manager->enable('mobile-app'));
        $this->assertTrue($manager->find('mobile-app')['enabled']);
    }

    /* ------------------------------------------------------------------ Login */

    public function test_a_customer_signs_up_with_a_phone_code_and_gets_a_token(): void
    {
        $lead = Lead::factory()->create(['client_phone' => '0551234567']);

        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.send'), ['phone' => '+966 55 123 4567'])
            ->assertOk()
            ->assertJsonPath('data.phone', '0551234567')
            ->assertJsonPath('data.registered', false);

        $this->assertSame('0551234567', $this->sms->phone);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $this->sms->lastCode());

        $token = $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.verify'), [
            'phone' => '0551234567', 'code' => $this->sms->lastCode(), 'name' => 'سعد',
        ])->assertOk()
            ->assertJsonPath('data.is_new', true)
            ->assertJsonPath('data.customer.name', 'سعد')
            ->json('data.token');

        $customer = MobileCustomer::query()->sole();
        $this->assertSame($lead->id, $customer->lead_id);
        $this->assertDatabaseHas('ma_devices', ['uuid' => $this->deviceId, 'customer_id' => $customer->id, 'platform' => 'ios', 'app_version' => '1.2.0']);
        $this->assertDatabaseHas('ma_events', ['customer_id' => $customer->id, 'type' => 'registered']);

        $this->withHeaders($this->appHeaders($token))->getJson(route('v1.mobile.me'))
            ->assertOk()
            ->assertJsonPath('data.phone', '0551234567');

        // The code works once.
        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.verify'), ['phone' => '0551234567', 'code' => $this->sms->lastCode()])
            ->assertUnprocessable();
    }

    public function test_wrong_codes_and_invalid_phones_are_rejected(): void
    {
        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.send'), ['phone' => '12345'])->assertUnprocessable();

        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.send'), ['phone' => '0551234567'])->assertOk();
        // One code a minute per phone.
        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.send'), ['phone' => '0551234567'])->assertStatus(429);

        $wrong = $this->sms->lastCode() === '0000' ? '1111' : '0000';
        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.verify'), ['phone' => '0551234567', 'code' => $wrong])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->assertDatabaseCount('ma_customers', 0);
    }

    public function test_a_failed_sms_gateway_returns_an_error(): void
    {
        $this->sms->fail = true;

        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.send'), ['phone' => '0551234567'])->assertStatus(503);
    }

    public function test_the_store_review_account_logs_in_without_an_sms(): void
    {
        app(MobileSettings::class)->update(['auth' => ['review_phone' => '0500000000', 'review_code' => '2468']]);

        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.send'), ['phone' => '0500000000'])->assertOk();
        $this->assertNull($this->sms->phone);

        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.auth.otp.verify'), ['phone' => '0500000000', 'code' => '2468'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token']]);
    }

    public function test_a_blocked_customer_is_logged_out_and_cannot_log_in(): void
    {
        $token = $this->token();
        $customer = MobileCustomer::query()->sole();

        $this->actingAs(Employee::factory()->admin()->create(), 'employee')
            ->putJson(route('api.v1.mobile-app.customers.update', $customer), ['status' => 'blocked'])
            ->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->app['auth']->forgetGuards();

        $this->withHeaders($this->appHeaders($token))->getJson(route('v1.mobile.me'))->assertUnauthorized();
        $this->travel(2)->minutes();
        $this->login()->assertForbidden();
    }

    public function test_account_endpoints_need_a_customer_token(): void
    {
        $this->getJson(route('v1.mobile.me'))->assertUnauthorized();
        $this->withHeader('Authorization', 'Bearer nope')->getJson(route('v1.mobile.me'))->assertUnauthorized();

        // Another model's token is not a customer token.
        $otherToken = User::factory()->create()->createToken('x')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$otherToken}")->getJson(route('v1.mobile.me'))->assertUnauthorized();
    }

    /* ------------------------------------------------------------------ Account */

    public function test_profile_favorites_logout_and_account_deletion(): void
    {
        $token = $this->token();
        $car = Car::factory()->create();
        $hidden = Car::factory()->create(['is_active' => false]);

        $this->withHeaders($this->appHeaders($token))->putJson(route('v1.mobile.me.update'), ['email' => 'saad@example.com', 'locale' => 'en'])
            ->assertOk()->assertJsonPath('data.email', 'saad@example.com');

        $this->withHeaders($this->appHeaders($token))->postJson(route('v1.mobile.favorites.store', $car))->assertOk();
        $this->withHeaders($this->appHeaders($token))->postJson(route('v1.mobile.favorites.store', $car))->assertOk();
        $this->withHeaders($this->appHeaders($token))->postJson(route('v1.mobile.favorites.store', $hidden))->assertNotFound();

        $this->withHeaders($this->appHeaders($token))->getJson(route('v1.mobile.favorites.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $car->id);
        $this->assertSame(1, MobileEvent::query()->where('type', 'favorite_add')->where('car_id', $car->id)->count());

        $this->withHeaders($this->appHeaders($token))->deleteJson(route('v1.mobile.favorites.destroy', $car))->assertOk();
        $this->withHeaders($this->appHeaders($token))->getJson(route('v1.mobile.favorites.index'))->assertJsonCount(0, 'data');

        $this->withHeaders($this->appHeaders($token))->deleteJson(route('v1.mobile.me.destroy'))->assertOk();
        $this->assertDatabaseCount('ma_customers', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        // Analytics stay, detached from the deleted customer.
        $this->assertDatabaseHas('ma_devices', ['uuid' => $this->deviceId, 'customer_id' => null]);
    }

    public function test_a_finance_request_from_the_app_goes_to_the_crm_with_the_verified_phone(): void
    {
        $token = $this->token();
        $car = Car::factory()->create();

        $this->withHeaders($this->appHeaders($token))->postJson(route('v1.mobile.bookings.store'), [
            'car_id' => $car->id,
            'client_phone' => '0599999999',
            'down_payment' => 10000,
            'duration_years' => 5,
            'booking_type' => 'purchase',
        ])->assertCreated();

        $booking = Booking::query()->sole();
        // The verified phone, whatever the app sent (stored in the CRM format).
        $this->assertSame('966551234567', $booking->client_phone);
        $this->assertSame('سعد', $booking->client_name);
        $this->assertSame('mobile_app', $booking->source);
        $this->assertSame('mobile_app', $booking->utm_source);

        $customer = MobileCustomer::query()->sole();
        $this->assertNotNull($customer->lead_id);
        $this->assertSame(Lead::query()->where('client_phone', '966551234567')->value('id'), $customer->lead_id);
        $this->assertDatabaseHas('ma_events', ['customer_id' => $customer->id, 'type' => 'booking_created', 'car_id' => $car->id]);

        $this->withHeaders($this->appHeaders($token))->getJson(route('v1.mobile.bookings.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $booking->id)
            ->assertJsonPath('data.0.status', 'new')
            ->assertJsonPath('data.0.car.id', $car->id);

        $this->withHeaders($this->appHeaders($token))->postJson(route('v1.mobile.bookings.store'), ['car_id' => 999999])
            ->assertUnprocessable();
    }

    /* ------------------------------------------------------------------ Home & config */

    public function test_the_home_screen_follows_the_admin_banners_and_featured_cars(): void
    {
        $first = Car::factory()->create();
        $second = Car::factory()->create();
        $inactive = Car::factory()->create(['is_active' => false]);

        $slide = MobileBanner::query()->create(['type' => 'slider', 'placement' => 'home', 'title' => ['ar' => 'عرض رمضان', 'en' => 'Ramadan offer'], 'image' => 'mobile-app/banners/a.webp', 'action_type' => 'car', 'action_value' => 'camry']);
        MobileBanner::query()->create(['type' => 'slider', 'placement' => 'home', 'image' => 'mobile-app/banners/old.webp', 'ends_at' => now()->subDay()]);
        MobileBanner::query()->create(['type' => 'banner', 'placement' => 'home_middle', 'image' => 'mobile-app/banners/b.webp', 'is_active' => false]);

        $admin = Employee::factory()->admin()->create();
        $this->actingAs($admin, 'employee')->putJson(route('api.v1.mobile-app.featured.update', 'featured'), ['car_ids' => [$second->id, $inactive->id, $first->id]])
            ->assertOk()
            ->assertJsonPath('data.sections.featured.0.id', $second->id);

        $home = $this->withHeaders($this->appHeaders())->getJson(route('v1.mobile.home'))->assertOk();

        $blocks = collect($home->json('data.blocks'))->keyBy('key');
        $this->assertSame(['slider', 'brands', 'featured'], $blocks->keys()->all());
        $this->assertSame([$slide->id], array_column($blocks['slider']['items'], 'id'));
        $this->assertSame('عرض رمضان', $blocks['slider']['items'][0]['title']);
        $this->assertSame(['type' => 'car', 'value' => 'camry'], $blocks['slider']['items'][0]['action']);
        $this->assertSame([$second->id, $first->id], array_column($blocks['featured']['items'], 'id'));
        $this->assertSame('سيارات مميزة', $blocks['featured']['title']);

        // Changes show up immediately (the cache is flushed).
        $this->actingAs($admin, 'employee')->putJson(route('api.v1.mobile-app.featured.update', 'featured'), ['car_ids' => [$first->id]])->assertOk();
        $this->assertSame([$first->id], array_column(collect($this->getJson(route('v1.mobile.home'))->json('data.blocks'))->keyBy('key')['featured']['items'], 'id'));

        $this->withHeader('Accept-Language', 'en')->getJson(route('v1.mobile.banners', ['type' => 'slider']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Ramadan offer');

        $this->getJson(route('v1.mobile.sections.show', 'featured'))->assertOk()->assertJsonPath('data.0.id', $first->id);
        $this->getJson(route('v1.mobile.sections.show', 'unknown'))->assertNotFound();
    }

    public function test_the_config_tells_old_apps_to_update(): void
    {
        app(MobileSettings::class)->update([
            'versions' => ['ios' => ['min_version' => '1.3.0', 'latest_version' => '1.4.0', 'store_url' => 'https://apps.apple.com/app/id1']],
            'maintenance' => ['enabled' => true],
        ]);

        $this->withHeaders($this->appHeaders())->getJson(route('v1.mobile.config'))
            ->assertOk()
            ->assertJsonPath('data.update', 'force')
            ->assertJsonPath('data.versions.ios.store_url', 'https://apps.apple.com/app/id1')
            ->assertJsonPath('data.maintenance.enabled', true)
            ->assertJsonPath('data.auth.otp_length', 4);

        $this->withHeaders([...$this->appHeaders(), 'X-App-Version' => '1.3.5'])->getJson(route('v1.mobile.config'))->assertJsonPath('data.update', 'optional');
        $this->withHeaders([...$this->appHeaders(), 'X-App-Version' => '1.4.0'])->getJson(route('v1.mobile.config'))->assertJsonPath('data.update', 'none');

        $this->assertDatabaseHas('ma_devices', ['uuid' => $this->deviceId, 'platform' => 'ios']);
    }

    /* ------------------------------------------------------------------ Analytics */

    public function test_the_app_sends_analytics_batches(): void
    {
        $car = Car::factory()->create();
        $banner = MobileBanner::query()->create(['type' => 'slider', 'placement' => 'home', 'image' => 'x.webp']);
        $session = (string) Str::uuid();

        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.devices.register'), [
            'platform' => 'ios', 'app_version' => '1.2.0', 'model' => 'iPhone 15', 'push_token' => 'ExponentPushToken[abc]',
        ])->assertOk();

        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.analytics.events'), [
            'session_id' => $session,
            'events' => [
                ['type' => 'app_open'],
                ['type' => 'screen_view', 'screen' => 'Home'],
                ['type' => 'banner_view', 'banner_id' => $banner->id],
                ['type' => 'banner_click', 'banner_id' => $banner->id],
                ['type' => 'car_view', 'screen' => 'CarDetails', 'car_id' => $car->id, 'name' => 'كامري', 'properties' => ['slug' => 'camry', 'nested' => ['x' => 1]]],
                ['type' => 'search', 'name' => 'كامري 2025'],
                ['type' => 'booking_created'],
            ],
        ])->assertOk()->assertJsonPath('data.stored', 6);

        // Same session id: the same session continues.
        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.analytics.events'), [
            'session_id' => $session,
            'events' => [['type' => 'screen_view', 'screen' => 'Cars']],
        ])->assertOk();

        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.analytics.events'), ['session_id' => $session, 'events' => [['type' => 'Bad Type!']]])
            ->assertUnprocessable();
        $this->withHeaders(['X-Device-Id' => 'not-a-uuid'])->postJson(route('v1.mobile.analytics.events'), ['session_id' => $session, 'events' => [['type' => 'app_open']]])
            ->assertUnprocessable();

        $device = MobileDevice::query()->sole();
        $this->assertSame('ios', $device->platform);
        $this->assertSame('iPhone 15', $device->model);
        $this->assertSame('ExponentPushToken[abc]', $device->push_token);
        $this->assertSame(1, $device->sessions_count);

        $sessionRow = MobileSession::query()->sole();
        $this->assertSame(3, $sessionRow->screens);
        $this->assertSame(7, $sessionRow->events_count);
        $this->assertSame(0, MobileEvent::query()->where('type', 'booking_created')->count());
        $this->assertSame(['slug' => 'camry'], MobileEvent::query()->where('type', 'car_view')->sole()->properties);
        $this->assertSame(1, $banner->fresh()->views_count);
        $this->assertSame(1, $banner->fresh()->clicks_count);
    }

    public function test_admin_sees_the_app_analytics_and_others_need_the_module_permission(): void
    {
        $token = $this->token();
        $car = Car::factory()->create();
        $this->withHeaders($this->appHeaders($token))->postJson(route('v1.mobile.analytics.events'), [
            'session_id' => (string) Str::uuid(),
            'events' => [
                ['type' => 'screen_view', 'screen' => 'Home'],
                ['type' => 'car_view', 'car_id' => $car->id],
                ['type' => 'search', 'name' => 'جيب'],
            ],
        ])->assertOk();
        $this->withHeaders($this->appHeaders($token))->postJson(route('v1.mobile.favorites.store', $car))->assertOk();

        $admin = Employee::factory()->admin()->create();
        $sales = Employee::factory()->create(['role' => 'sales']);

        $this->actingAs($admin, 'employee')->getJson(route('api.v1.mobile-app.stats'))
            ->assertOk()
            ->assertJsonPath('data.totals.customers_total', 1)
            ->assertJsonPath('data.totals.new_customers', 1)
            ->assertJsonPath('data.totals.active_devices', 1)
            ->assertJsonPath('data.totals.active_customers', 1)
            ->assertJsonPath('data.platforms.0.platform', 'ios')
            ->assertJsonPath('data.top_screens.0.screen', 'Home')
            ->assertJsonPath('data.top_cars.0.car_id', $car->id)
            ->assertJsonPath('data.top_cars.0.favorites', 1)
            ->assertJsonPath('data.top_searches.0.query', 'جيب')
            ->assertJsonPath('data.favorites.0.customers', 1);

        $customer = MobileCustomer::query()->sole();
        $this->actingAs($admin, 'employee')->getJson(route('api.v1.mobile-app.customers', ['search' => '0551']))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.platform', 'ios')
            ->assertJsonPath('data.0.favorites_count', 1);

        $this->actingAs($admin, 'employee')->getJson(route('api.v1.mobile-app.customers.show', $customer))
            ->assertOk()
            ->assertJsonPath('data.customer.phone', '0551234567')
            ->assertJsonPath('data.favorites.0.id', $car->id)
            ->assertJsonCount(1, 'data.devices');

        $this->actingAs($sales, 'employee')->getJson(route('api.v1.mobile-app.stats'))->assertForbidden();

        $sales->givePermissionTo(Permission::findByName('manage-module-mobile-app', 'employee'));
        $sales = $sales->fresh();
        $this->actingAs($sales, 'employee')->getJson(route('api.v1.mobile-app.stats'))->assertOk();
        // Settings and blocking customers stay admin-only.
        $this->actingAs($sales, 'employee')->getJson(route('api.v1.mobile-app.settings'))->assertForbidden();
        $this->actingAs($sales, 'employee')->putJson(route('api.v1.mobile-app.customers.update', $customer), ['status' => 'blocked'])->assertForbidden();
    }

    /* ------------------------------------------------------------------ Admin content */

    public function test_admin_manages_banners_with_images(): void
    {
        Storage::fake('public');
        $admin = Employee::factory()->admin()->create();

        $id = $this->actingAs($admin, 'employee')->post(route('api.v1.mobile-app.banners.store'), [
            'type' => 'slider',
            'placement' => 'home',
            'title' => ['ar' => 'عرض', 'en' => 'Offer'],
            'image' => UploadedFile::fake()->image('slide.jpg', 1200, 600),
            'action_type' => 'url',
            'action_value' => 'https://example.com/offer',
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $banner = MobileBanner::query()->findOrFail($id);
        Storage::disk('public')->assertExists($banner->getRawOriginal('image'));

        $this->actingAs($admin, 'employee')->post(route('api.v1.mobile-app.banners.store'), [
            'type' => 'banner', 'placement' => 'home', 'image' => UploadedFile::fake()->image('b.jpg'), 'action_type' => 'url', 'action_value' => 'not a url',
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $oldImage = $banner->getRawOriginal('image');
        $this->actingAs($admin, 'employee')->post(route('api.v1.mobile-app.banners.update', $banner), [
            'image' => UploadedFile::fake()->image('new.jpg'),
            'is_active' => '0',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.is_active', false);
        Storage::disk('public')->assertMissing($oldImage);

        $second = MobileBanner::query()->create(['type' => 'slider', 'placement' => 'home', 'image' => 'x.webp', 'sort_order' => 9]);
        $this->actingAs($admin, 'employee')->putJson(route('api.v1.mobile-app.banners.reorder'), ['ids' => [$second->id, $banner->id]])->assertOk();
        $this->assertSame(1, $second->fresh()->sort_order);

        $this->actingAs($admin, 'employee')->getJson(route('api.v1.mobile-app.banners'))->assertOk()->assertJsonCount(2, 'data.banners');

        $this->actingAs($admin, 'employee')->deleteJson(route('api.v1.mobile-app.banners.destroy', $banner))->assertOk();
        $this->assertDatabaseMissing('ma_banners', ['id' => $banner->id]);
    }

    public function test_admin_saves_settings(): void
    {
        $admin = Employee::factory()->admin()->create();

        $this->actingAs($admin, 'employee')->putJson(route('api.v1.mobile-app.settings.update'), ['settings' => [
            'auth' => ['otp_channel' => 'whatsapp', 'review_phone' => '+966500000000', 'review_code' => '1234'],
            'home' => ['blocks' => ['featured', 'slider'], 'section_titles' => ['featured' => ['ar' => 'اخترنا لك']]],
        ]])->assertOk()
            ->assertJsonPath('data.settings.auth.review_phone', '0500000000')
            ->assertJsonPath('data.settings.home.blocks', ['featured', 'slider'])
            ->assertJsonPath('data.settings.home.section_titles.featured.ar', 'اخترنا لك')
            ->assertJsonPath('data.settings.home.section_titles.featured.en', 'Featured cars');

        $this->actingAs($admin, 'employee')->putJson(route('api.v1.mobile-app.settings.update'), ['settings' => ['auth' => ['otp_channel' => 'pigeon']]])
            ->assertUnprocessable();
        $this->actingAs($admin, 'employee')->putJson(route('api.v1.mobile-app.settings.update'), ['settings' => ['versions' => ['ios' => ['min_version' => 'abc']]]])
            ->assertUnprocessable();
    }

    public function test_prune_deletes_old_analytics_but_keeps_customers(): void
    {
        $this->token();
        $this->withHeaders($this->appHeaders())->postJson(route('v1.mobile.analytics.events'), [
            'session_id' => (string) Str::uuid(), 'events' => [['type' => 'app_open']],
        ])->assertOk();
        MobileEvent::query()->update(['created_at' => now()->subYears(2)]);
        MobileSession::query()->update(['started_at' => now()->subYears(2)]);

        $this->app->make(Kernel::class)->registerCommand($this->app->make(PruneMobileAnalyticsCommand::class));
        $this->artisan('mobile-app:prune')->assertSuccessful();

        $this->assertDatabaseCount('ma_events', 0);
        $this->assertDatabaseCount('ma_sessions', 0);
        $this->assertDatabaseCount('ma_customers', 1);
        $this->assertDatabaseCount('ma_devices', 1);
    }

    public function test_featured_sections_reject_unknown_sections_and_cars(): void
    {
        $admin = Employee::factory()->admin()->create();

        $this->actingAs($admin, 'employee')->putJson(route('api.v1.mobile-app.featured.update', 'nope'), ['car_ids' => []])->assertNotFound();
        $this->actingAs($admin, 'employee')->putJson(route('api.v1.mobile-app.featured.update', 'featured'), ['car_ids' => [999999]])->assertUnprocessable();
        $this->assertSame(0, MobileFeaturedCar::query()->count());
    }
}

/**
 * Captures the login codes instead of sending SMS.
 */
class FakeOtpSender implements OtpSender
{
    public ?string $phone = null;

    public ?string $message = null;

    public bool $fail = false;

    public function send(string $phone, string $message, string $channel): bool
    {
        if ($this->fail) {
            return false;
        }

        $this->phone = $phone;
        $this->message = $message;

        return true;
    }

    public function lastCode(): string
    {
        preg_match('/\d{4,6}/', (string) $this->message, $matches);

        return $matches[0] ?? '';
    }
}
