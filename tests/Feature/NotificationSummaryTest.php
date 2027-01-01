<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationSummaryTest extends TestCase
{
    use RefreshDatabase;

    private function createOwner(): array
    {
        $tenant = Tenant::create([
            'name'                    => 'LowData Biz ' . uniqid(),
            'email'                   => 'ld_' . uniqid() . '@example.test',
            'phone'                   => '0770000111',
            'subscription_plan'       => 'business',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(30),
        ]);

        $role = Role::firstOrCreate(
            ['name' => 'owner', 'tenant_id' => null],
            ['description' => 'Owner role', 'is_default' => true]
        );

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Owner User',
            'email'     => 'owner_' . uniqid() . '@example.test',
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);
        $user->roles()->attach($role->id);

        return [$tenant, $user];
    }

    public function test_notifications_summary_returns_compact_tenant_scoped_payload(): void
    {
        [$tenantA, $ownerA] = $this->createOwner();
        [$tenantB, $ownerB] = $this->createOwner();

        // Tenant A: 6 low-stock items + 2 healthy items
        for ($i = 0; $i < 6; $i++) {
            Product::create([
                'tenant_id'     => $tenantA->id,
                'name'          => "Low Item {$i}",
                'sku'           => "LA-{$i}",
                'stock'         => $i, // 0, 1, 2, 3, 4, 5
                'reorder_level' => 10,
                'price'         => 5000,
                'description'   => str_repeat('Long unused description ', 30),
            ]);
        }
        Product::create([
            'tenant_id'     => $tenantA->id,
            'name'          => 'Healthy Item',
            'sku'           => 'HA-1',
            'stock'         => 50,
            'reorder_level' => 10,
            'price'         => 5000,
        ]);

        // Tenant B: low-stock item that must NOT leak to Tenant A
        Product::create([
            'tenant_id'     => $tenantB->id,
            'name'          => 'Secret Tenant B Product',
            'sku'           => 'TB-1',
            'stock'         => 0,
            'reorder_level' => 10,
            'price'         => 5000,
        ]);

        $customer = Customer::create([
            'tenant_id' => $tenantA->id,
            'name'      => 'Jane Customer',
            'phone'     => '0772000111',
        ]);
        $supplier = Supplier::create([
            'tenant_id' => $tenantA->id,
            'name'      => 'Acme Supplier',
            'contact'   => '0772000222',
        ]);

        for ($i = 1; $i <= 4; $i++) {
            Sale::create([
                'tenant_id'      => $tenantA->id,
                'user_id'        => $ownerA->id,
                'customer_id'    => $customer->id,
                'sale_date'      => now()->subMinutes(10 - $i),
                'total_amount'   => $i * 10000,
                'payment_method' => 'cash',
            ]);
            Purchase::create([
                'tenant_id'     => $tenantA->id,
                'supplier_id'   => $supplier->id,
                'purchase_date' => now()->toDateString(),
                'total_amount'  => $i * 20000,
            ]);
        }

        Sanctum::actingAs($ownerA);

        $res = $this->getJson('/api/notifications/summary');
        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.low_stock_count', 6)
            ->assertJsonCount(5, 'data.low_stock')
            ->assertJsonCount(3, 'data.recent_sales')
            ->assertJsonCount(3, 'data.recent_purchases')
            ->assertJsonPath('data.low_stock.0.name', 'Low Item 0')
            ->assertJsonPath('data.low_stock.0.stock', 0)
            ->assertJsonPath('data.recent_sales.0.customer.name', 'Jane Customer')
            ->assertJsonPath('data.recent_purchases.0.supplier.name', 'Acme Supplier');

        // Confirm heavy fields (like description) and other tenant records are NOT sent
        $rawBody = $res->getContent();
        $this->assertStringNotContainsString('Long unused description', $rawBody);
        $this->assertStringNotContainsString('Secret Tenant B Product', $rawBody);
    }
}
