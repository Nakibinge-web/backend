<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PackageEntitlementsTest extends TestCase
{
    use RefreshDatabase;

    private function createRole(string $name, ?int $tenantId = null): Role
    {
        return Role::firstOrCreate(
            ['name' => $name, 'tenant_id' => $tenantId],
            ['description' => ucfirst($name) . ' role', 'is_default' => $tenantId === null]
        );
    }

    private function createTenantWithUser(string $roleName, array $tenantOverrides = []): array
    {
        $tenant = Tenant::create(array_merge([
            'name'                    => 'Pkg Test Biz ' . uniqid(),
            'email'                   => 'pkg_' . uniqid() . '@example.test',
            'phone'                   => '0770000111',
            'subscription_plan'       => 'free',
            'subscription_status'     => 'trial',
            'subscription_expires_at' => now()->addDays(30),
        ], $tenantOverrides));

        $role = $this->createRole($roleName);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name'      => ucfirst($roleName) . ' User',
            'email'     => $roleName . '_' . uniqid() . '@example.test',
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);
        $user->roles()->attach($role->id);

        return [$tenant, $user];
    }

    public function test_new_registration_defaults_to_free_package_for_30_days(): void
    {
        $this->createRole('owner');
        $this->createRole('admin');
        $this->createRole('manager');
        $this->createRole('cashier');

        $res = $this->postJson('/api/register', [
            'business_name'         => 'Kampala Hardware Ltd',
            'name'                  => 'John Mugisha',
            'username'              => 'john_mugisha',
            'email'                 => 'john@kampalahardware.test',
            'password'              => 'Password1!',
            'password_confirmation' => 'Password1!',
        ]);

        $res->assertStatus(201);
        $tenant = Tenant::where('email', 'john@kampalahardware.test')->firstOrFail();

        $this->assertSame('free', $tenant->subscription_plan);
        $this->assertSame('trial', $tenant->subscription_status);
        $this->assertTrue($tenant->enabled_modules['ai']);
        $this->assertTrue($tenant->enabled_modules['quotations']);
        $this->assertGreaterThanOrEqual(29, $tenant->remainingSubscriptionDays());
    }

    public function test_product_quotas_enforce_exact_messages_and_business_max_is_unlimited(): void
    {
        // Free: 500 products max
        [$freeTenant, $freeOwner] = $this->createTenantWithUser('owner', ['subscription_plan' => 'free']);
        for ($i = 0; $i < 500; $i++) {
            Product::create([
                'tenant_id' => $freeTenant->id,
                'name'      => "Free Item {$i}",
                'sku'       => "FR-{$i}",
                'stock'     => 5,
                'price'     => 1000,
            ]);
        }
        $this->assertSame(
            'Free version only accepts 500 products, upgrade to add more products',
            SubscriptionService::productQuotaViolation($freeTenant, 1, $freeOwner)
        );

        // Business: 500 products max
        [$bizTenant, $bizOwner] = $this->createTenantWithUser('owner', [
            'subscription_plan'   => 'business',
            'subscription_status' => 'active',
        ]);
        for ($i = 0; $i < 500; $i++) {
            Product::create([
                'tenant_id' => $bizTenant->id,
                'name'      => "Business Item {$i}",
                'sku'       => "BZ-{$i}",
                'stock'     => 5,
                'price'     => 1000,
            ]);
        }
        $this->assertSame(
            'Business package only accepts 500 products, upgrade to add more products',
            SubscriptionService::productQuotaViolation($bizTenant, 1, $bizOwner)
        );

        // Business Plus: 1000 products max and 20 users max
        [$plusTenant, $plusOwner] = $this->createTenantWithUser('owner', [
            'subscription_plan'   => 'business_plus',
            'subscription_status' => 'active',
        ]);
        $this->assertSame(
            'Business Plus package only accepts 1000 products, upgrade to add more products',
            SubscriptionService::productQuotaViolation($plusTenant, 1001, $plusOwner)
        );
        $this->assertNull(SubscriptionService::userQuotaViolation($plusTenant, 19, $plusOwner));
        $this->assertNotNull(SubscriptionService::userQuotaViolation($plusTenant, 20, $plusOwner));

        // Business Max (formerly Business Plus): unlimited
        [$maxTenant, $maxOwner] = $this->createTenantWithUser('owner', [
            'subscription_plan'   => 'business_max',
            'subscription_status' => 'active',
        ]);
        $this->assertNull(SubscriptionService::productQuotaViolation($maxTenant, 5000, $maxOwner));
        $this->assertNull(SubscriptionService::userQuotaViolation($maxTenant, 50, $maxOwner));
    }

    public function test_business_limits_10_users_and_blocks_excluded_modules(): void
    {
        [$tenant, $owner] = $this->createTenantWithUser('owner', [
            'subscription_plan'   => 'business',
            'subscription_status' => 'active',
        ]);
        $cashierRole = $this->createRole('cashier');

        $token = $owner->createToken('business-owner')->plainTextToken;

        // Business allows 10 total users (1 owner + 9 other users)
        for ($i = 1; $i <= 9; $i++) {
            $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/users', [
                    'name'     => "Staff {$i}",
                    'username' => "business_staff_{$i}_" . uniqid(),
                    'password' => 'Password1!',
                    'role_ids' => [$cashierRole->id],
                ])->assertStatus(201);
        }

        // 11th user rejected with USER_LIMIT_REACHED
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/users', [
                'name'     => 'Staff 10',
                'username' => 'business_staff_10_' . uniqid(),
                'password' => 'Password1!',
                'role_ids' => [$cashierRole->id],
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'USER_LIMIT_REACHED');

        // Business blocks Customers, Suppliers, Invoices, Quotations, AI
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/customers')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/suppliers')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/invoices')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/quotations')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/ai/status')->assertStatus(403);

        // Business allows Purchases & Stock Movements & Products & Categories
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/purchases')->assertStatus(200);
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/stock-movements')->assertStatus(200);
    }

    public function test_developer_role_bypasses_expiry_module_restrictions_and_quotas(): void
    {
        [$tenant, $dev] = $this->createTenantWithUser('developer', [
            'subscription_plan'       => 'business',
            'subscription_status'     => 'expired',
            'subscription_expires_at' => now()->subDays(10),
        ]);

        // Login succeeds despite expired unpaid tenant
        $loginRes = $this->postJson('/api/login', [
            'login'    => $dev->email,
            'password' => 'Password1!',
        ])->assertStatus(200);

        $token = $loginRes->json('token');

        // Excluded modules remain accessible for developer role
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson("/api/customers?tenant_id={$tenant->id}")->assertStatus(200);
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/suppliers')->assertStatus(200);
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson('/api/ai/status')->assertStatus(200);
    }

    public function test_registration_and_user_creation_reject_duplicate_email_or_username_case_insensitively(): void
    {
        $this->createRole('owner');
        $this->createRole('cashier');

        $this->postJson('/api/register', [
            'business_name'         => 'Original Co',
            'name'                  => 'First User',
            'username'              => 'unique_handle_01',
            'email'                 => 'owner.unique@example.test',
            'password'              => 'Password1!',
            'password_confirmation' => 'Password1!',
        ])->assertStatus(201);

        // Duplicate email (uppercase variant) rejected
        $this->postJson('/api/register', [
            'business_name'         => 'Copy Co',
            'name'                  => 'Second User',
            'username'              => 'different_handle_02',
            'email'                 => 'OWNER.UNIQUE@EXAMPLE.TEST',
            'password'              => 'Password1!',
            'password_confirmation' => 'Password1!',
        ])->assertStatus(422);

        // Duplicate username (mixed case variant) rejected
        $this->postJson('/api/register', [
            'business_name'         => 'Copy Co 2',
            'name'                  => 'Third User',
            'username'              => 'Unique_Handle_01',
            'email'                 => 'third.unique@example.test',
            'password'              => 'Password1!',
            'password_confirmation' => 'Password1!',
        ])->assertStatus(422);
    }

    public function test_trial_tier_is_unified_with_30_day_free_tier_and_exposes_remaining_days(): void
    {
        $this->createRole('owner');

        $res = $this->postJson('/api/register', [
            'business_name'         => 'Trial Unified Shop',
            'name'                  => 'Sarah Trial',
            'username'              => 'sarah_trial_free',
            'email'                 => 'sarah.trial@example.test',
            'password'              => 'Password1!',
            'password_confirmation' => 'Password1!',
            'subscription_plan'     => 'trial',
        ])->assertStatus(201);

        $res->assertJsonPath('user.tenant.subscription_plan', 'free');
        $res->assertJsonPath('user.tenant.subscription_status', 'trial');
        $this->assertGreaterThanOrEqual(29, (int) $res->json('user.tenant.remaining_subscription_days'));

        $this->assertSame('Free', SubscriptionService::resolvePlanKey('trial'));
        $this->assertSame('free', SubscriptionService::slugForPlan('trial'));

        // Deleting all users for that tenant and re-registering with the same email succeeds cleanly
        $tenantId = (int) $res->json('user.tenant.id');
        User::withoutGlobalScopes()->where('tenant_id', $tenantId)->delete();

        $reregister = $this->postJson('/api/register', [
            'business_name'         => 'Trial Unified Shop Reborn',
            'name'                  => 'Sarah Reborn',
            'username'              => 'sarah_reborn_01',
            'email'                 => 'sarah.trial@example.test',
            'password'              => 'Password1!',
            'password_confirmation' => 'Password1!',
        ])->assertStatus(201);

        $reregister->assertJsonPath('user.tenant.subscription_plan', 'free');
        $this->assertGreaterThanOrEqual(29, (int) $reregister->json('user.tenant.remaining_subscription_days'));
    }
}
