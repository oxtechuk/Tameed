<?php

namespace Tests\Feature\Api\V1;

use App\Models\BlockedIp;
use App\Models\Employee;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SecurityAndLogsTest extends TestCase
{
    use RefreshDatabase;

    private Employee $admin;

    private Employee $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        $this->admin = Employee::factory()->admin()->create(['username' => 'sec_admin']);
        $this->sales = Employee::factory()->create(['username' => 'sec_sales']);
        $this->sales->assignRole('employee');
    }

    public function test_successful_login_and_logout_are_logged_with_ip(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson(route('api.v1.auth.login'), [
                'username' => 'sec_admin',
                'password' => 'password',
            ])
            ->assertOk();

        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'auth',
            'event' => 'login_success',
            'causer_id' => $this->admin->id,
        ]);

        $loginLog = Activity::where('log_name', 'auth')->where('event', 'login_success')->latest('id')->first();
        $this->assertSame('203.0.113.10', $loginLog->properties->get('ip'));

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson(route('api.v1.auth.logout'))
            ->assertOk();

        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'auth',
            'event' => 'logout',
            'causer_id' => $this->admin->id,
        ]);
    }

    public function test_ip_is_auto_blocked_after_ten_failed_login_attempts(): void
    {
        $ip = '198.51.100.77';
        Cache::forget("login_failures:{$ip}");
        Cache::forget(BlockedIp::cacheKey($ip));

        foreach (range(1, 10) as $i) {
            // Clear rate limiter between attempts so we specifically test the 10-attempt auto-ban threshold
            RateLimiter::clear("user{$i}|{$ip}");
            RateLimiter::clear("login-ip:{$ip}");

            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson(route('api.v1.auth.login'), [
                    'username' => "user{$i}",
                    'password' => 'wrong',
                ])
                ->assertUnprocessable();
        }

        $this->assertDatabaseHas('blocked_ips', [
            'ip_address' => $ip,
            'attempts_count' => 10,
        ]);

        // Subsequent request from the blocked IP is immediately rejected with 403
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson(route('api.v1.auth.login'), [
                'username' => 'sec_admin',
                'password' => 'password',
            ])
            ->assertForbidden();
    }

    public function test_only_admin_can_access_logs_and_manage_blocked_ips(): void
    {
        $this->actingAs($this->sales, 'employee')
            ->getJson(route('api.v1.logs.index'))
            ->assertForbidden();

        $this->actingAs($this->admin, 'employee')
            ->getJson(route('api.v1.logs.index'))
            ->assertOk()
            ->assertJsonStructure(['data' => ['logs', 'meta', 'stats', 'employees']]);

        $res = $this->actingAs($this->admin, 'employee')
            ->postJson(route('api.v1.logs.blocked-ips.store'), [
                'ip_address' => '192.0.2.55',
                'reason' => 'Manual test ban',
                'duration_minutes' => 60,
            ])
            ->assertOk();

        $blockedId = $res->json('data.id');
        $this->assertTrue(BlockedIp::isBlocked('192.0.2.55'));

        $this->actingAs($this->admin, 'employee')
            ->deleteJson(route('api.v1.logs.blocked-ips.destroy', $blockedId))
            ->assertOk();

        $this->assertFalse(BlockedIp::isBlocked('192.0.2.55'));
    }
}
