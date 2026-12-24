<?php

namespace Tests\Feature;

use App\Models\MomoTransaction;
use App\Models\NexumPayTransaction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NexumPayImmediateUssdTest extends TestCase
{
    use RefreshDatabase;

    private function createTenantAndOwner(array $tenantOverrides = []): array
    {
        $tenant = Tenant::create(array_merge([
            'name'                    => 'Shop ' . uniqid(),
            'email'                   => 'shop_' . uniqid() . '@example.com',
            'phone'                   => '+256772111222',
            'subscription_plan'       => 'starter',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(20),
        ], $tenantOverrides));

        $ownerRole = Role::firstOrCreate(
            ['name' => 'owner', 'tenant_id' => null],
            ['description' => 'Owner', 'is_default' => true]
        );

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Jane Owner',
            'email'     => 'owner_' . uniqid() . '@example.com',
            'username'  => 'owner_' . uniqid(),
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);
        $owner->roles()->attach($ownerRole->id);

        return [$tenant, $owner];
    }

    private function createDeveloperUser(array $permissions = ['developer.portal.access', 'developer.subscriptions.view']): User
    {
        $tenant = Tenant::create([
            'name'  => 'Host Dev Tenant',
            'email' => 'host_' . uniqid() . '@example.com',
        ]);

        $dev = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Platform Dev',
            'email'     => 'dev_' . uniqid() . '@example.com',
            'username'  => 'dev_' . uniqid(),
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);

        $role = Role::firstOrCreate(
            ['name' => 'developer', 'tenant_id' => null],
            ['description' => 'Platform Developer', 'is_default' => true]
        );

        $permIds = [];
        foreach ($permissions as $permName) {
            $perm = Permission::firstOrCreate(
                ['name' => $permName, 'tenant_id' => null],
                ['display_name' => $permName, 'group' => 'developer', 'is_default' => true]
            );
            $permIds[] = $perm->id;
        }
        $role->permissions()->sync($permIds);
        $dev->roles()->attach($role->id);

        return $dev;
    }

    public function test_failed_payment_initiation_returns_immediate_error_with_try_again_later_and_appears_in_developer_portal(): void
    {
        config([
            'queue.default'            => 'database',
            'nexumpay.base_url'        => 'https://nexumpay.test',
            'nexumpay.wallet_address'  => 'WALLET_123456',
            'nexumpay.auth_token'      => 'AUTH_SECRET_TOKEN',
            'nexumpay.simulation_mode' => false,
        ]);

        Http::fake([
            'https://nexumpay.test/platform/api/generate_api_key' => Http::response([
                'status'  => 'OK',
                'details' => ['api_key' => 'SHORT_KEY_123'],
            ], 200),
            'https://nexumpay.test/platform/api/request_payment' => Http::response([
                'status'  => 'Fail',
                'message' => 'Insufficient mobile money balance on subscriber wallet',
            ], 400),
        ]);

        [$tenant, $owner] = $this->createTenantAndOwner(['name' => 'Kampala Electronics']);

        $res = $this->actingAs($owner, 'sanctum')->postJson('/api/nexumpay/initiate', [
            'phone'          => '0772123456',
            'plan_id'        => 'business',
            'billing_cycle'  => 'monthly',
            'customer_name'  => 'Jane Owner',
            'customer_email' => $tenant->email,
            'business_name'  => $tenant->name,
        ]);

        $res->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('status', 'FAILED');

        $this->assertStringContainsString('try again later', strtolower((string) $res->json('message')));
        $this->assertStringContainsString('insufficient mobile money balance', strtolower((string) $res->json('message')));

        // Saved as FAILED in database
        $tx = NexumPayTransaction::where('client_ref', $res->json('client_ref'))->first();
        $this->assertNotNull($tx);
        $this->assertSame('FAILED', $tx->status);

        // Also create a failed MTN MoMo attempt to verify unified developer visibility
        MomoTransaction::create([
            'reference_id'   => (string) Str::uuid(),
            'external_id'    => 'ORD-MOMOFAIL',
            'tenant_id'      => $tenant->id,
            'user_id'        => $owner->id,
            'customer_name'  => 'Moses Buyer',
            'customer_email' => 'moses@shop.ug',
            'customer_phone' => '256771000999',
            'plan_id'        => 'starter',
            'plan_name'      => 'Starter Plan',
            'billing_cycle'  => 'monthly',
            'amount'         => 10000,
            'currency'       => 'UGX',
            'status'         => 'REJECTED',
            'failure_reason' => 'Subscriber rejected MoMo prompt. Please try again later.',
        ]);

        // Unauthenticated developer payments endpoint is denied
        app('auth')->forgetGuards();
        $this->getJson('/api/developer/payments')->assertStatus(401);

        // Developer without subscriptions.view permission is denied
        $limitedDev = $this->createDeveloperUser(['developer.portal.access']);
        Sanctum::actingAs($limitedDev);
        $this->getJson('/api/developer/payments')->assertStatus(403);

        // Authorized developer sees BOTH failed payments in /api/developer/payments and /api/developer/dashboard/stats
        $dev = $this->createDeveloperUser(['developer.portal.access', 'developer.subscriptions.view']);
        Sanctum::actingAs($dev);

        $paymentsRes = $this->getJson('/api/developer/payments?status=failed');
        $paymentsRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('summary.failed', 2);

        $returnedRefs = collect($paymentsRes->json('data'))->pluck('client_ref')->all();
        $this->assertContains($tx->client_ref, $returnedRefs);
        $this->assertContains('ORD-MOMOFAIL', $returnedRefs);

        $statsRes = $this->getJson('/api/developer/dashboard/stats');
        $statsRes->assertStatus(200)
            ->assertJsonPath('data.payments.failed', 2);
        $this->assertCount(2, $statsRes->json('data.recent_failed_payments'));
    }

    public function test_polling_failed_or_timed_out_transaction_marks_it_failed_without_overwriting_success(): void
    {
        config([
            'nexumpay.base_url'        => 'https://nexumpay.test',
            'nexumpay.wallet_address'  => 'WALLET_123456',
            'nexumpay.auth_token'      => 'AUTH_SECRET_TOKEN',
            'nexumpay.simulation_mode' => false,
        ]);

        Http::fake([
            'https://nexumpay.test/platform/api/generate_api_key' => Http::response([
                'status'  => 'OK',
                'details' => ['api_key' => 'SHORT_KEY_456'],
            ], 200),
            'https://nexumpay.test/platform/api/transaction_status' => Http::response([
                'status'  => 'Fail',
                'message' => 'User cancelled the USSD payment prompt',
            ], 200),
        ]);

        [$tenant, $owner] = $this->createTenantAndOwner();

        $pendingTx = NexumPayTransaction::create([
            'reference_id'   => (string) Str::uuid(),
            'client_ref'     => 'NXP-POLL-FAIL-1',
            'tenant_id'      => $tenant->id,
            'user_id'        => $owner->id,
            'customer_name'  => $owner->name,
            'customer_email' => $tenant->email,
            'business_name'  => $tenant->name,
            'phone_number'   => '0772123456',
            'msisdn'         => '256772123456',
            'network'        => 'MTN Mobile Money',
            'plan_id'        => 'business',
            'plan_name'      => 'Business Plan',
            'billing_cycle'  => 'monthly',
            'amount'         => 2000,
            'currency'       => 'UGX',
            'status'         => 'PENDING',
        ]);

        $statusRes = $this->actingAs($owner, 'sanctum')->getJson('/api/nexumpay/status/NXP-POLL-FAIL-1');
        $statusRes->assertStatus(200)
            ->assertJsonPath('status', 'FAILED');
        $this->assertStringContainsString('try again later', strtolower((string) $statusRes->json('message')));
        $this->assertSame('FAILED', $pendingTx->fresh()->status);

        // Timeout endpoint marks a PENDING transaction as TIMEOUT
        $timeoutTx = NexumPayTransaction::create([
            'reference_id'   => (string) Str::uuid(),
            'client_ref'     => 'NXP-TIMEOUT-1',
            'tenant_id'      => $tenant->id,
            'user_id'        => $owner->id,
            'customer_name'  => $owner->name,
            'customer_email' => $tenant->email,
            'business_name'  => $tenant->name,
            'phone_number'   => '0772123456',
            'msisdn'         => '256772123456',
            'network'        => 'MTN Mobile Money',
            'plan_id'        => 'starter',
            'plan_name'      => 'Starter Plan',
            'billing_cycle'  => 'monthly',
            'amount'         => 1000,
            'currency'       => 'UGX',
            'status'         => 'PENDING',
        ]);

        $this->actingAs($owner, 'sanctum')->postJson('/api/nexumpay/fail/NXP-TIMEOUT-1', [
            'status' => 'TIMEOUT',
            'reason' => 'USSD PIN prompt timed out after 120 seconds',
        ])->assertStatus(200)->assertJsonPath('status', 'TIMEOUT');

        $this->assertSame('TIMEOUT', $timeoutTx->fresh()->status);

        // Calling fail on an already SUCCESSFUL transaction must NOT overwrite SUCCESSFUL
        $successTx = NexumPayTransaction::create([
            'reference_id'   => (string) Str::uuid(),
            'client_ref'     => 'NXP-SUCCESS-1',
            'tenant_id'      => $tenant->id,
            'user_id'        => $owner->id,
            'customer_name'  => $owner->name,
            'customer_email' => $tenant->email,
            'business_name'  => $tenant->name,
            'phone_number'   => '0772123456',
            'msisdn'         => '256772123456',
            'network'        => 'MTN Mobile Money',
            'plan_id'        => 'starter',
            'plan_name'      => 'Starter Plan',
            'billing_cycle'  => 'monthly',
            'amount'         => 1000,
            'currency'       => 'UGX',
            'status'         => 'SUCCESSFUL',
        ]);

        $this->actingAs($owner, 'sanctum')->postJson('/api/nexumpay/fail/NXP-SUCCESS-1', [
            'status' => 'TIMEOUT',
        ])->assertStatus(200)->assertJsonPath('status', 'SUCCESSFUL');

        $this->assertSame('SUCCESSFUL', $successTx->fresh()->status);
    }

    public function test_switching_packages_cancels_all_previous_plan_days_and_applies_only_new_plan_days(): void
    {
        config([
            'nexumpay.wallet_address'  => '',
            'nexumpay.auth_token'      => '',
            'nexumpay.username'        => '',
            'nexumpay.password'        => '',
            'nexumpay.simulation_mode' => true,
        ]);

        // Case 1: Annual Business (300 days remaining!) switches to Business Plus Monthly (30 days) -> must cancel 300 days and leave ONLY 30 days
        [$tenant1, $owner1] = $this->createTenantAndOwner([
            'subscription_plan'       => 'Business Plan',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(300),
        ]);
        $this->assertSame(300, $tenant1->remainingSubscriptionDays());

        $init1 = $this->actingAs($owner1, 'sanctum')->postJson('/api/nexumpay/initiate', [
            'phone'          => '0772123456',
            'plan_id'        => 'business_plus',
            'billing_cycle'  => 'monthly',
            'customer_name'  => $owner1->name,
            'customer_email' => $tenant1->email,
            'business_name'  => $tenant1->name,
        ])->assertStatus(200)
          ->assertJsonPath('amount', 50000);

        $this->actingAs($owner1, 'sanctum')
            ->postJson('/api/nexumpay/simulate/' . $init1->json('client_ref'), ['action' => 'SUCCESS'])
            ->assertStatus(200)
            ->assertJsonPath('transaction.tenant_subscription.subscription_plan', 'business_plus')
            ->assertJsonPath('transaction.tenant_subscription.remaining_days', 30);

        $tenant1->refresh();
        $this->assertSame('business_plus', $tenant1->subscription_plan);
        $this->assertSame(30, $tenant1->remainingSubscriptionDays());

        // Case 2: Business Plus (25 days remaining) switches to Business Max Annual (365 days) -> must cancel 25 days and leave ONLY 365 days
        [$tenant2, $owner2] = $this->createTenantAndOwner([
            'subscription_plan'       => 'business_plus',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(25),
        ]);

        $init2 = $this->actingAs($owner2, 'sanctum')->postJson('/api/nexumpay/initiate', [
            'phone'          => '0701123456',
            'plan_id'        => 'business_max',
            'billing_cycle'  => 'annual',
            'customer_name'  => $owner2->name,
            'customer_email' => $tenant2->email,
            'business_name'  => $tenant2->name,
        ])->assertStatus(200)
          ->assertJsonPath('amount', 1000000);

        $this->actingAs($owner2, 'sanctum')
            ->postJson('/api/nexumpay/simulate/' . $init2->json('client_ref'), ['action' => 'SUCCESS'])
            ->assertStatus(200)
            ->assertJsonPath('transaction.tenant_subscription.subscription_plan', 'business_max')
            ->assertJsonPath('transaction.tenant_subscription.remaining_days', 365);

        $tenant2->refresh();
        $this->assertSame('business_max', $tenant2->subscription_plan);
        $this->assertSame(365, $tenant2->remainingSubscriptionDays());

        // Case 3: Free plan (28 days remaining) switches to Business Monthly (30 days) -> must cancel 28 days and leave ONLY 30 days
        [$tenant3] = $this->createTenantAndOwner([
            'subscription_plan'       => 'free',
            'subscription_status'     => 'trial',
            'subscription_expires_at' => now()->addDays(28),
        ]);

        $tenant3->applySubscriptionPurchase('business', 'monthly');
        $tenant3->refresh();
        $this->assertSame('business', $tenant3->subscription_plan);
        $this->assertSame(30, $tenant3->remainingSubscriptionDays());
    }

    public function test_unauthenticated_payment_requests_are_rejected_and_cross_tenant_access_is_blocked(): void
    {
        config([
            'nexumpay.wallet_address'  => '',
            'nexumpay.auth_token'      => '',
            'nexumpay.username'        => '',
            'nexumpay.password'        => '',
            'nexumpay.simulation_mode' => true,
        ]);

        [$tenantA, $ownerA] = $this->createTenantAndOwner();
        [$tenantB, $ownerB] = $this->createTenantAndOwner();

        // Owner A creates a valid authenticated payment
        $initA = $this->actingAs($ownerA, 'sanctum')->postJson('/api/nexumpay/initiate', [
            'phone'          => '0772123456',
            'plan_id'        => 'business',
            'billing_cycle'  => 'monthly',
            'customer_name'  => $ownerA->name,
            'customer_email' => $tenantA->email,
            'business_name'  => $tenantA->name,
        ])->assertStatus(200);

        $refA = $initA->json('client_ref');

        // Clear auth guard so subsequent requests are truly unauthenticated guests
        app('auth')->forgetGuards();

        $this->getJson('/api/nexumpay/plans')->assertStatus(401);
        $this->getJson('/api/nexumpay/config-check')->assertStatus(401);
        $this->postJson('/api/nexumpay/initiate', [
            'phone'          => '0772123456',
            'plan_id'        => 'business',
            'billing_cycle'  => 'monthly',
            'customer_name'  => 'Guest',
            'customer_email' => 'guest@example.com',
        ])->assertStatus(401);
        $this->getJson("/api/nexumpay/status/{$refA}")->assertStatus(401);
        $this->postJson("/api/nexumpay/fail/{$refA}", ['status' => 'TIMEOUT'])->assertStatus(401);
        $this->postJson("/api/nexumpay/simulate/{$refA}", ['action' => 'SUCCESS'])->assertStatus(401);

        // MTN MoMo user-facing endpoints also reject unauthenticated requests
        $this->getJson('/api/momo/plans')->assertStatus(401);
        $this->getJson('/api/momo/config-check')->assertStatus(401);
        $this->postJson('/api/momo/initiate', [
            'phone'          => '0772123456',
            'plan_id'        => 'business',
            'billing_cycle'  => 'monthly',
            'customer_name'  => 'Guest',
            'customer_email' => 'guest@example.com',
        ])->assertStatus(401);
        $this->getJson('/api/momo/status/some-ref')->assertStatus(401);

        // Cross-tenant isolation: Owner B (authenticated) cannot read or mutate Owner A's transaction
        $this->actingAs($ownerB, 'sanctum')->getJson("/api/nexumpay/status/{$refA}")->assertStatus(403);
        $this->actingAs($ownerB, 'sanctum')->postJson("/api/nexumpay/fail/{$refA}", ['status' => 'TIMEOUT'])->assertStatus(403);
        $this->actingAs($ownerB, 'sanctum')->postJson("/api/nexumpay/simulate/{$refA}", ['action' => 'SUCCESS'])->assertStatus(403);

        // Server-to-server webhook remains reachable without user Sanctum token
        app('auth')->forgetGuards();
        $this->postJson('/api/nexumpay/webhook', [
            'client_ref' => $refA,
            'status'     => 'SUCCESS',
        ])->assertStatus(200);
    }

    public function test_concurrent_payment_hardening_unique_refs_shared_ip_polling_and_api_key_cache_lock(): void
    {
        config([
            'nexumpay.base_url'                    => 'https://nexumpay.test',
            'nexumpay.wallet_address'              => 'WALLET_CONCURRENT',
            'nexumpay.auth_token'                  => 'AUTH_CONCURRENT_TOKEN',
            'nexumpay.simulation_mode'             => false,
            'ratelimit.payments_init_per_minute'   => 10,
            'ratelimit.payments_status_per_minute' => 3,
        ]);

        Http::fake([
            'https://nexumpay.test/platform/api/generate_api_key' => Http::response([
                'status'  => 'OK',
                'details' => ['api_key' => 'CACHED_SHARED_KEY_001'],
            ], 200),
            'https://nexumpay.test/platform/api/request_payment' => Http::response([
                'status'  => 'OK',
                'message' => 'USSD prompt sent',
            ], 200),
            'https://nexumpay.test/platform/api/transaction_status' => Http::response([
                'status'  => 'OK',
                'details' => ['status' => 'PENDING'],
            ], 200),
        ]);

        // 10 distinct users paying and polling from the EXACT same shared office Wi-Fi IP
        $sharedIp = '198.51.100.77';
        $refs = [];

        for ($i = 1; $i <= 10; $i++) {
            [$tenant, $owner] = $this->createTenantAndOwner();
            $token = $owner->createToken("concurrent-user-{$i}")->plainTextToken;

            app('auth')->forgetGuards();
            app()->forgetInstance('current_tenant');
            $initRes = $this->flushHeaders()
                ->withServerVariables(['REMOTE_ADDR' => $sharedIp])
                ->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/nexumpay/initiate', [
                    'phone'          => '07721000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                    'plan_id'        => 'business',
                    'billing_cycle'  => 'monthly',
                    'customer_name'  => $owner->name,
                    'customer_email' => $tenant->email,
                    'business_name'  => $tenant->name,
                ]);

            $this->assertSame(200, $initRes->status(), "User #{$i} initiate failed: " . $initRes->getContent());
            $ref = (string) $initRes->json('client_ref');
            $this->assertMatchesRegularExpression('/^NXP\d{12}[A-F0-9]{8}$/', $ref);
            $refs[] = $ref;

            // Each user polls 3 times on the same shared IP without colliding with the other 9 users
            for ($poll = 1; $poll <= 3; $poll++) {
                $pollRes = $this->flushHeaders()
                    ->withServerVariables(['REMOTE_ADDR' => $sharedIp])
                    ->withHeader('Authorization', 'Bearer ' . $token)
                    ->getJson("/api/nexumpay/status/{$ref}");
                $this->assertSame(200, $pollRes->status(), "User #{$i} poll #{$poll} failed: " . $pollRes->getContent());
                $pollRes->assertJsonPath('status', 'PENDING');
            }
        }

        // All 10 client_ref values are strictly unique
        $this->assertCount(10, array_unique($refs));

        // API key was fetched ONCE and reused across all 10 initiations + 30 polls
        Http::assertSentCount(41); // 1 generate_api_key + 10 request_payment + 30 transaction_status
        $apiKeyCalls = collect(Http::recorded())->filter(
            fn ($pair) => str_contains((string) $pair[0]->url(), '/platform/api/generate_api_key')
        );
        $this->assertCount(1, $apiKeyCalls);
    }
}
