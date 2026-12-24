<?php

namespace Tests\Feature;

use App\Models\ApiRequestLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RateLimitingTest extends TestCase
{
    use RefreshDatabase;

    private function createTenantAndUser(array $userOverrides = []): array
    {
        $tenant = Tenant::create([
            'name'                    => 'Rate Limit Store ' . uniqid(),
            'email'                   => 'biz_' . uniqid() . '@example.com',
            'subscription_plan'       => 'business_plus',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(30),
        ]);

        $ownerRole = Role::firstOrCreate(
            ['name' => 'owner', 'tenant_id' => null],
            ['description' => 'Business Owner', 'is_default' => true]
        );

        $user = User::create(array_merge([
            'tenant_id' => $tenant->id,
            'name'      => 'Test Owner',
            'email'     => 'owner_' . uniqid() . '@example.com',
            'username'  => 'owner_' . substr(uniqid(), -6),
            'password'  => Hash::make('CorrectPass1!'),
            'is_active' => true,
        ], $userOverrides));

        $user->roles()->attach($ownerRole->id);

        return [$tenant, $user];
    }

    public function test_five_failed_login_attempts_trigger_immediate_10_minute_lockout(): void
    {
        [, $user] = $this->createTenantAndUser([
            'email'    => 'lockout@example.com',
            'username' => 'lockout_user',
        ]);

        // Attempts 1 to 4 fail with 401 and decrement attempts_remaining
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $res = $this->postJson('/api/login', [
                'login'    => $user->email,
                'password' => 'WrongPass' . $attempt . '!',
            ]);

            $res->assertStatus(401)
                ->assertJsonPath('success', false)
                ->assertJsonPath('attempts_remaining', 5 - $attempt);
        }

        // 5th failed attempt immediately locks the user out for 10 minutes
        $fifth = $this->postJson('/api/login', [
            'login'    => $user->email,
            'password' => 'WrongPass5!',
        ]);

        $fifth->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'LOGIN_RATE_LIMITED')
            ->assertJsonPath('message', 'Too many failed login attempts. Please try again in 10 minutes.')
            ->assertJsonPath('retry_after_minutes', 10)
            ->assertHeader('Retry-After', '600')
            ->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader('X-RateLimit-Remaining', '0');

        // 6th attempt during lockout is blocked even with the CORRECT password
        $sixth = $this->postJson('/api/login', [
            'login'    => $user->email,
            'password' => 'CorrectPass1!',
        ]);

        $sixth->assertStatus(429)
            ->assertJsonPath('code', 'LOGIN_RATE_LIMITED')
            ->assertJsonPath('message', 'Too many failed login attempts. Please try again in 10 minutes.');

        // After 10 minutes pass, login succeeds cleanly
        $this->travel(601)->seconds();

        $afterLockout = $this->postJson('/api/login', [
            'login'    => $user->email,
            'password' => 'CorrectPass1!',
        ]);

        $afterLockout->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['token']);
    }

    public function test_distributed_brute_force_across_different_ips_locks_account_after_five_failures(): void
    {
        [, $user] = $this->createTenantAndUser([
            'email'    => 'distributed@example.com',
            'username' => 'dist_user',
        ]);

        for ($i = 1; $i <= 4; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
                ->postJson('/api/login', [
                    'login'    => $user->email,
                    'password' => 'WrongPass!',
                ])
                ->assertStatus(401);
        }

        // 5th failure from a 5th distinct IP triggers the 10-minute lockout on that account
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->postJson('/api/login', [
                'login'    => $user->email,
                'password' => 'WrongPass!',
            ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'LOGIN_RATE_LIMITED')
            ->assertJsonPath('message', 'Too many failed login attempts. Please try again in 10 minutes.');

        // 6th attempt from yet another IP is also rejected during lockout
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.6'])
            ->postJson('/api/login', [
                'login'    => $user->email,
                'password' => 'CorrectPass1!',
            ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'LOGIN_RATE_LIMITED');
    }

    public function test_successful_login_clears_previous_failed_attempts(): void
    {
        [, $user] = $this->createTenantAndUser([
            'email'    => 'resetcounter@example.com',
            'username' => 'reset_user',
        ]);

        for ($i = 1; $i <= 3; $i++) {
            $this->postJson('/api/login', [
                'login'    => $user->email,
                'password' => 'WrongPass!',
            ])->assertStatus(401);
        }

        // Successful login clears limiter
        $this->postJson('/api/login', [
            'login'    => $user->email,
            'password' => 'CorrectPass1!',
        ])->assertStatus(200);

        // Next failure should have 4 attempts remaining (counter reset)
        $this->postJson('/api/login', [
            'login'    => $user->email,
            'password' => 'WrongPassAgain!',
        ])
            ->assertStatus(401)
            ->assertJsonPath('attempts_remaining', 4);
    }

    public function test_authenticated_api_endpoints_enforce_per_user_rate_limit(): void
    {
        config(['ratelimit.api_per_minute' => 3]);

        [, $userA] = $this->createTenantAndUser();
        [, $userB] = $this->createTenantAndUser();

        $tokenA = $userA->createToken('test-a')->plainTextToken;
        $tokenB = $userB->createToken('test-b')->plainTextToken;

        for ($i = 1; $i <= 3; $i++) {
            $this->withHeader('Authorization', 'Bearer ' . $tokenA)
                ->getJson('/api/categories')
                ->assertStatus(200)
                ->assertHeader('X-RateLimit-Limit', '3');
        }

        // 4th request by userA is throttled with structured JSON 429
        $throttled = $this->withHeader('Authorization', 'Bearer ' . $tokenA)
            ->getJson('/api/categories');

        $throttled->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');

        // Telemetry logs 429 cleanly (not 500)
        $this->assertDatabaseHas('api_requests_log', [
            'endpoint'    => '/api/categories',
            'status_code' => 429,
            'error_type'  => 'RateLimitExceeded',
        ]);

        // Separate userB is unaffected by userA's rate limit
        app('auth')->forgetGuards();
        app()->forgetInstance('current_tenant');
        $this->withHeader('Authorization', 'Bearer ' . $tokenB)
            ->getJson('/api/categories')
            ->assertStatus(200);
    }

    public function test_heavy_and_public_endpoints_enforce_dedicated_rate_limits(): void
    {
        config([
            'ratelimit.exports_per_minute'       => 2,
            'ratelimit.register_max_attempts'    => 2,
            'ratelimit.payments_init_per_minute' => 2,
            'ratelimit.developer_per_minute'     => 2,
        ]);

        [, $user] = $this->createTenantAndUser();
        $token = $user->createToken('exports-test')->plainTextToken;

        // 1. Report export endpoint limit
        for ($i = 1; $i <= 2; $i++) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/reports/overview/export?format=pdf')
                ->assertStatus(200);
        }
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/reports/overview/export?format=pdf')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        // 2. Public registration endpoint limit
        for ($i = 1; $i <= 2; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.168.50.10'])
                ->postJson('/api/register', [])
                ->assertStatus(422);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.50.10'])
            ->postJson('/api/register', [])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        // 3. Payment initiation endpoint limit (authenticated user session)
        for ($i = 1; $i <= 2; $i++) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->withServerVariables(['REMOTE_ADDR' => '192.168.50.11'])
                ->postJson('/api/nexumpay/initiate', [])
                ->assertStatus(422);
        }
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->withServerVariables(['REMOTE_ADDR' => '192.168.50.11'])
            ->postJson('/api/nexumpay/initiate', [])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        // 4. Developer portal endpoint limit
        app('auth')->forgetGuards();
        app()->forgetInstance('current_tenant');
        $devRole = Role::firstOrCreate(
            ['name' => 'developer', 'tenant_id' => null],
            ['description' => 'Platform Developer', 'is_default' => true]
        );
        $devAccessPerm = Permission::firstOrCreate(
            ['name' => 'developer.portal.access'],
            ['description' => 'Access Developer Portal']
        );
        $devRole->permissions()->syncWithoutDetaching([$devAccessPerm->id]);
        [, $devUser] = $this->createTenantAndUser(['email' => 'dev_rl@example.com', 'username' => 'dev_rl']);
        $devUser->roles()->sync([$devRole->id]);
        $devToken = $devUser->createToken('dev-test')->plainTextToken;

        for ($i = 1; $i <= 2; $i++) {
            $this->withHeader('Authorization', 'Bearer ' . $devToken)
                ->getJson('/api/developer/ping')
                ->assertStatus(200);
        }
        $this->withHeader('Authorization', 'Bearer ' . $devToken)
            ->getJson('/api/developer/ping')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    }

    public function test_global_ip_flood_protection_blocks_unauthenticated_floods_before_auth(): void
    {
        config(['ratelimit.global_per_minute' => 3]);

        // Unauthenticated requests to a protected endpoint fail with 401 up to global IP limit
        for ($i = 1; $i <= 3; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
                ->getJson('/api/products')
                ->assertStatus(401);
        }

        // 4th request is blocked immediately with 429 before auth runs
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->getJson('/api/products')
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Limit', '3')
            ->assertHeader('X-RateLimit-Remaining', '0');
    }
}
