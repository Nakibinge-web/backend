<?php

namespace Tests\Feature;

use App\Jobs\GenerateAutomatedReportJob;
use App\Models\MomoTransaction;
use App\Models\ReportPreference;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ReportDeliveryService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubscriptionExpiryTest extends TestCase
{
    use RefreshDatabase;

    private function createTenantWithOwnerAndStaff(array $tenantOverrides = []): array
    {
        $tenant = Tenant::create(array_merge([
            'name'                    => 'Shop ' . uniqid(),
            'email'                   => 'shop_' . uniqid() . '@example.com',
            'subscription_plan'       => 'business',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(15),
        ], $tenantOverrides));

        $ownerRole = Role::firstOrCreate(
            ['name' => 'owner', 'tenant_id' => null],
            ['description' => 'Owner', 'is_default' => true]
        );

        $staffRole = Role::firstOrCreate(
            ['name' => 'cashier', 'tenant_id' => null],
            ['description' => 'Cashier', 'is_default' => true]
        );

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Tenant Owner',
            'email'     => 'owner_' . uniqid() . '@example.com',
            'username'  => 'owner_' . uniqid(),
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);
        $owner->roles()->attach($ownerRole->id);

        $staff = User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Cashier User',
            'email'      => 'staff_' . uniqid() . '@example.com',
            'username'   => 'staff_' . uniqid(),
            'password'   => Hash::make('Password1!'),
            'is_active'  => true,
            'created_by' => $owner->id,
        ]);
        $staff->roles()->attach($staffRole->id);

        return [$tenant, $owner, $staff];
    }

    public function test_active_subscription_allows_owner_and_staff_login_and_access(): void
    {
        [$tenant, $owner, $staff] = $this->createTenantWithOwnerAndStaff();

        $ownerLogin = $this->postJson('/api/login', [
            'login'    => $owner->email,
            'password' => 'Password1!',
        ]);
        $ownerLogin->assertStatus(200)->assertJsonStructure(['token']);

        $staffLogin = $this->postJson('/api/login', [
            'login'    => $staff->username,
            'password' => 'Password1!',
        ]);
        $staffLogin->assertStatus(200)->assertJsonStructure(['token']);

        $ownerToken = $ownerLogin->json('token');
        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/products')
            ->assertStatus(200);
    }

    public function test_expired_subscription_allows_login_locks_modules_and_keeps_system_settings_active(): void
    {
        [$tenant, $owner, $staff] = $this->createTenantWithOwnerAndStaff([
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->subMinute(),
        ]);

        // Owner can log in while expired so they can subscribe from System Settings
        $ownerRes = $this->postJson('/api/login', [
            'login'    => $owner->email,
            'password' => 'Password1!',
        ]);
        $ownerRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('subscription_expired', true)
            ->assertJsonPath('user.tenant.is_subscription_expired', true)
            ->assertJsonStructure(['token', 'renewal_token']);

        $ownerToken = $ownerRes->json('token');

        // System Settings & profile endpoints remain active
        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.tenant.is_subscription_expired', true);

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/settings/business')
            ->assertStatus(200)
            ->assertJsonPath('data.is_subscription_expired', true);

        // Operational modules remain locked with 403 SUBSCRIPTION_EXPIRED
        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/products')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/categories')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        // Created staff user can also log in, access Settings/me/logout, and is locked out of modules
        app('auth')->forgetGuards();
        app()->forgetInstance('current_tenant');
        $staffRes = $this->postJson('/api/login', [
            'login'    => $staff->username,
            'password' => 'Password1!',
        ]);
        $staffRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('subscription_expired', true)
            ->assertJsonStructure(['token']);

        $staffToken = $staffRes->json('token');
        $this->withHeader('Authorization', 'Bearer ' . $staffToken)
            ->postJson('/api/sales', [])
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');
    }

    public function test_expired_subscription_locks_existing_tokens_except_settings_profile_and_logout(): void
    {
        [$tenant, $owner, $staff] = $this->createTenantWithOwnerAndStaff();

        $ownerToken = $owner->createToken('owner-session')->plainTextToken;
        $staffToken = $staff->createToken('staff-session')->plainTextToken;

        // Works before expiry
        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/products')
            ->assertStatus(200);

        // Subscription period ends (even while status column was 'trial' or 'active')
        $tenant->update([
            'subscription_status'     => 'trial',
            'subscription_expires_at' => now()->subSecond(),
        ]);

        // System Settings and profile sync remain active so user can renew in-app
        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.tenant.is_subscription_expired', true);

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/settings/business')
            ->assertStatus(200)
            ->assertJsonPath('data.is_subscription_expired', true);

        // All other operational module routes are locked
        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/products')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/sales')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        // Created user token is also locked out of operational modules, while logout works
        app('auth')->forgetGuards();
        app()->forgetInstance('current_tenant');
        $this->withHeader('Authorization', 'Bearer ' . $staffToken)
            ->postJson('/api/sales', [])
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->withHeader('Authorization', 'Bearer ' . $staffToken)
            ->postJson('/api/logout')
            ->assertStatus(200);
    }

    public function test_explicit_expired_status_locks_modules_even_without_expiry_timestamp(): void
    {
        [$tenant, $owner, $staff] = $this->createTenantWithOwnerAndStaff([
            'subscription_status'     => 'expired',
            'subscription_expires_at' => null,
        ]);

        $ownerLogin = $this->postJson('/api/login', [
            'login'    => $owner->email,
            'password' => 'Password1!',
        ])->assertStatus(200)
          ->assertJsonPath('subscription_expired', true);

        $this->withHeader('Authorization', 'Bearer ' . $ownerLogin->json('token'))
            ->getJson('/api/products')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        app('auth')->forgetGuards();
        app()->forgetInstance('current_tenant');

        $staffLogin = $this->postJson('/api/login', [
            'login'    => $staff->email,
            'password' => 'Password1!',
        ])->assertStatus(200)
          ->assertJsonPath('subscription_expired', true);

        $this->withHeader('Authorization', 'Bearer ' . $staffLogin->json('token'))
            ->getJson('/api/products')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');
    }

    public function test_expiring_one_tenant_does_not_affect_other_active_tenants(): void
    {
        [$expiredTenant, $expiredOwner] = $this->createTenantWithOwnerAndStaff([
            'subscription_expires_at' => now()->subDay(),
        ]);
        [$activeTenant, $activeOwner, $activeStaff] = $this->createTenantWithOwnerAndStaff([
            'subscription_expires_at' => now()->addDays(10),
        ]);

        $expiredLogin = $this->postJson('/api/login', [
            'login'    => $expiredOwner->email,
            'password' => 'Password1!',
        ])->assertStatus(200)
          ->assertJsonPath('subscription_expired', true);

        $this->getJson('/api/products', [
            'Authorization' => 'Bearer ' . $expiredLogin->json('token'),
        ])->assertStatus(403)
          ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        app('auth')->forgetGuards();
        app()->forgetInstance('current_tenant');

        $activeLogin = $this->postJson('/api/login', [
            'login'    => $activeOwner->email,
            'password' => 'Password1!',
        ])->assertStatus(200)
          ->assertJsonPath('subscription_expired', false)
          ->assertJsonStructure(['token']);

        app('auth')->forgetGuards();
        app()->forgetInstance('current_tenant');

        $this->getJson('/api/products', [
            'Authorization' => 'Bearer ' . $activeLogin->json('token'),
        ])->assertStatus(200);

        app('auth')->forgetGuards();
        app()->forgetInstance('current_tenant');

        $this->postJson('/api/login', [
            'login'    => $activeStaff->email,
            'password' => 'Password1!',
        ])->assertStatus(200)
          ->assertJsonPath('subscription_expired', false)
          ->assertJsonStructure(['token']);
    }

    public function test_resubscribing_via_nexumpay_unlocks_modules_for_paid_plan(): void
    {
        config([
            'nexumpay.wallet_address'  => '',
            'nexumpay.auth_token'      => '',
            'nexumpay.username'        => '',
            'nexumpay.password'        => '',
            'nexumpay.simulation_mode' => true,
        ]);

        [$tenant, $owner, $staff] = $this->createTenantWithOwnerAndStaff([
            'subscription_plan'       => 'free',
            'subscription_expires_at' => now()->subDay(),
        ]);

        $loginRes = $this->postJson('/api/login', [
            'login'    => $owner->email,
            'password' => 'Password1!',
        ])->assertStatus(200)
          ->assertJsonPath('subscription_expired', true);

        $ownerToken = $loginRes->json('token');
        $renewalToken = $loginRes->json('renewal_token');
        $this->assertNotEmpty($renewalToken);

        // Before paying, products & invoices are both locked
        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/products')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        // Owner subscribes to Business plan (formerly Starter) via NexumPay
        $initRes = $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson('/api/nexumpay/initiate', [
                'phone'          => '0772123456',
                'plan_id'        => 'business',
                'billing_cycle'  => 'monthly',
                'customer_name'  => $owner->name,
                'customer_email' => 'different-receipt-email@example.com',
                'business_name'  => $tenant->name,
                'renewal_token'  => $renewalToken,
            ])->assertStatus(200)
              ->assertJsonPath('amount', 30000);

        $ref = $initRes->json('client_ref');

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson("/api/nexumpay/simulate/{$ref}", ['action' => 'SUCCESS'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'SUCCESSFUL')
            ->assertJsonPath('transaction.tenant_subscription.is_subscription_expired', false)
            ->assertJsonPath('transaction.tenant_subscription.enabled_modules.products', true)
            ->assertJsonPath('transaction.tenant_subscription.enabled_modules.invoices', false);

        // Business modules (e.g. products) are now unlocked; Business Plus modules (e.g. invoices) stay restricted by plan
        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/products')
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/invoices')
            ->assertStatus(403)
            ->assertJsonPath('code', 'MODULE_NOT_IN_PLAN');

        // Upgrading to Business Plus unlocks invoices too
        $initBizPlus = $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson('/api/nexumpay/initiate', [
                'phone'          => '0772123456',
                'plan_id'        => 'business_plus',
                'billing_cycle'  => 'monthly',
                'customer_name'  => $owner->name,
                'customer_email' => $owner->email,
                'business_name'  => $tenant->name,
            ])->assertStatus(200)
              ->assertJsonPath('amount', 50000);

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson('/api/nexumpay/simulate/' . $initBizPlus->json('client_ref'), ['action' => 'SUCCESS'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'SUCCESSFUL')
            ->assertJsonPath('transaction.tenant_subscription.enabled_modules.invoices', true);

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/invoices')
            ->assertStatus(200);
    }

    public function test_automated_report_job_skips_expired_tenant(): void
    {
        Mail::fake();
        [$tenant] = $this->createTenantWithOwnerAndStaff([
            'subscription_expires_at' => now()->subHour(),
        ]);

        $preference = ReportPreference::create([
            'tenant_id'       => $tenant->id,
            'report_type'     => 'daily_sales',
            'frequency'       => 'daily',
            'delivery_method' => 'dashboard',
            'is_enabled'      => true,
        ]);

        $job = new GenerateAutomatedReportJob($preference->id);
        $job->handle(new ReportService(), new ReportDeliveryService());

        $this->assertDatabaseCount('generated_reports', 0);
    }

    public function test_subscribing_again_on_same_package_adds_30_days_to_remaining_20_days(): void
    {
        config([
            'nexumpay.wallet_address'  => '',
            'nexumpay.auth_token'      => '',
            'nexumpay.username'        => '',
            'nexumpay.password'        => '',
            'nexumpay.simulation_mode' => true,
        ]);

        $initialExpiry = now()->addDays(20);

        [$tenant, $owner] = $this->createTenantWithOwnerAndStaff([
            'subscription_plan'       => 'business',
            'subscription_status'     => 'active',
            'subscription_expires_at' => $initialExpiry,
        ]);

        $this->assertSame(20, $tenant->remainingSubscriptionDays());

        $ownerToken = $owner->createToken('owner-session')->plainTextToken;

        $initRes = $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson('/api/nexumpay/initiate', [
                'phone'          => '0772123456',
                'plan_id'        => 'business',
                'billing_cycle'  => 'monthly',
                'customer_name'  => $owner->name,
                'customer_email' => $tenant->email,
                'business_name'  => $tenant->name,
            ])->assertStatus(200);

        $ref = $initRes->json('client_ref');

        $simRes = $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson("/api/nexumpay/simulate/{$ref}", ['action' => 'SUCCESS'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'SUCCESSFUL')
            ->assertJsonPath('transaction.tenant_subscription.subscription_plan', 'business')
            ->assertJsonPath('transaction.tenant_subscription.remaining_days', 50);

        $tenant->refresh();
        $this->assertSame(50, $tenant->remainingSubscriptionDays());
        $this->assertSame(
            $initialExpiry->copy()->addDays(30)->toDateTimeString(),
            $tenant->subscription_expires_at->toDateTimeString()
        );

        // Duplicate webhook delivery & subsequent status poll must NOT double-add days
        $this->postJson('/api/nexumpay/webhook', [
            'client_ref' => $ref,
            'status'     => 'SUCCESS',
        ])->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson("/api/nexumpay/status/{$ref}")
            ->assertStatus(200)
            ->assertJsonPath('transaction.tenant_subscription.remaining_days', 50);

        $tenant->refresh();
        $this->assertSame(50, $tenant->remainingSubscriptionDays());
        $this->assertNotNull($simRes->json('transaction.tenant_subscription.subscription_expires_at'));
    }

    public function test_annual_extension_and_plan_change_duration_rules(): void
    {
        config([
            'nexumpay.wallet_address'  => '',
            'nexumpay.auth_token'      => '',
            'nexumpay.username'        => '',
            'nexumpay.password'        => '',
            'nexumpay.simulation_mode' => true,
        ]);

        // Same active package + annual adds 365 days on top of 20 remaining days = 385 days
        $initialExpiry = now()->addDays(20);
        [$bizTenant, $bizOwner] = $this->createTenantWithOwnerAndStaff([
            'subscription_plan'       => 'business',
            'subscription_status'     => 'active',
            'subscription_expires_at' => $initialExpiry,
        ]);

        $bizToken = $bizOwner->createToken('owner-session')->plainTextToken;
        $annualInit = $this->withHeader('Authorization', 'Bearer ' . $bizToken)
            ->postJson('/api/nexumpay/initiate', [
                'phone'          => '0772123456',
                'plan_id'        => 'business',
                'billing_cycle'  => 'annual',
                'customer_name'  => $bizOwner->name,
                'customer_email' => $bizTenant->email,
                'business_name'  => $bizTenant->name,
            ])->assertStatus(200)
              ->assertJsonPath('amount', 300000);

        $this->withHeader('Authorization', 'Bearer ' . $bizToken)
            ->postJson('/api/nexumpay/simulate/' . $annualInit->json('client_ref'), ['action' => 'SUCCESS'])
            ->assertStatus(200)
            ->assertJsonPath('transaction.tenant_subscription.remaining_days', 385);

        // Switching from business (20d left) to business_plus monthly starts fresh 30-day cycle
        [$switchTenant, $switchOwner] = $this->createTenantWithOwnerAndStaff([
            'subscription_plan'       => 'business',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(20),
        ]);

        $switchToken = $switchOwner->createToken('switch-session')->plainTextToken;
        $switchInit = $this->withHeader('Authorization', 'Bearer ' . $switchToken)
            ->postJson('/api/nexumpay/initiate', [
                'phone'          => '0772123456',
                'plan_id'        => 'business_plus',
                'billing_cycle'  => 'monthly',
                'customer_name'  => $switchOwner->name,
                'customer_email' => $switchTenant->email,
                'business_name'  => $switchTenant->name,
            ])->assertStatus(200)
              ->assertJsonPath('amount', 50000);

        $this->withHeader('Authorization', 'Bearer ' . $switchToken)
            ->postJson('/api/nexumpay/simulate/' . $switchInit->json('client_ref'), ['action' => 'SUCCESS'])
            ->assertStatus(200)
            ->assertJsonPath('transaction.tenant_subscription.subscription_plan', 'business_plus')
            ->assertJsonPath('transaction.tenant_subscription.remaining_days', 30);
    }

    public function test_momo_webhook_renewal_extends_same_package_once(): void
    {
        $initialExpiry = now()->addDays(20);
        [$tenant, $owner] = $this->createTenantWithOwnerAndStaff([
            'subscription_plan'       => 'business',
            'subscription_status'     => 'active',
            'subscription_expires_at' => $initialExpiry,
        ]);

        $refId = (string) Str::uuid();
        MomoTransaction::create([
            'reference_id'   => $refId,
            'external_id'    => 'MOMO-' . uniqid(),
            'tenant_id'      => $tenant->id,
            'user_id'        => $owner->id,
            'customer_name'  => $owner->name,
            'customer_email' => $tenant->email,
            'customer_phone' => '256772123456',
            'plan_id'        => 'business',
            'plan_name'      => 'Business Plan',
            'billing_cycle'  => 'monthly',
            'amount'         => 30000,
            'currency'       => 'UGX',
            'status'         => 'PENDING',
        ]);

        $this->postJson('/api/momo/webhook', [
            'referenceId' => $refId,
            'status'      => 'SUCCESSFUL',
        ])->assertStatus(200);

        $tenant->refresh();
        $this->assertSame(50, $tenant->remainingSubscriptionDays());

        // Duplicate webhook call does not stack another 30 days
        $this->postJson('/api/momo/webhook', [
            'referenceId' => $refId,
            'status'      => 'SUCCESSFUL',
        ])->assertStatus(200);

        $tenant->refresh();
        $this->assertSame(50, $tenant->remainingSubscriptionDays());
    }
}
