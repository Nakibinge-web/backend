<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\BusinessContextBuilder;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NPlusOneOptimizationTest extends TestCase
{
    use RefreshDatabase;

    private function createTenantOwner(): array
    {
        $ownerRole = Role::firstOrCreate(
            ['name' => 'owner', 'tenant_id' => null],
            ['description' => 'Owner', 'is_default' => true]
        );

        $tenant = Tenant::create([
            'name' => 'Perf Shop',
            'email' => 'perf-' . uniqid() . '@example.com',
            'subscription_plan' => 'business_max',
            'subscription_status' => 'active',
            'subscription_expires_at' => now()->addDays(30),
            'status' => 'active',
        ]);

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Perf Owner',
            'email' => 'owner-' . uniqid() . '@example.com',
            'password' => bcrypt('Secret123!'),
            'is_active' => true,
        ]);
        $owner->roles()->attach($ownerRole->id);

        return [$tenant, $owner->fresh('roles')];
    }

    public function test_sku_generation_uses_single_query_regardless_of_existing_sku_count(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        Sanctum::actingAs($owner);

        // Seed 25 sequential Apple Watch products (AW-001 .. AW-025)
        $rows = [];
        $now = now();
        for ($i = 1; $i <= 25; $i++) {
            $rows[] = [
                'tenant_id' => $tenant->id,
                'name' => "Apple Watch {$i}",
                'sku' => 'AW-' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'stock' => 10,
                'price' => 500000,
                'reorder_level' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        Product::insert($rows);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->getJson('/api/products/generate-sku?name=Apple+Watch');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertStatus(200)
            ->assertJson([
                'success' => true,
                'sku' => 'AW-026',
            ]);

        $productSelects = array_filter(
            $queries,
            fn (array $q) => stripos($q['query'], 'from "products"') !== false
                || stripos($q['query'], 'from `products`') !== false
        );

        // Previously this fired 26 sequential EXISTS queries; now it must be exactly 1.
        $this->assertCount(1, $productSelects);
    }

    public function test_bulk_product_store_batches_sku_category_and_relation_loading(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        Sanctum::actingAs($owner);

        $productsPayload = [];
        for ($i = 1; $i <= 10; $i++) {
            $productsPayload[] = [
                'name' => "Apple Watch Series {$i}",
                'new_category' => 'Wearables',
                'stock' => 5,
                'cost_price' => 300000,
                'price' => 450000,
            ];
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->postJson('/api/products/bulk', ['products' => $productsPayload]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertStatus(201)->assertJsonPath('success', true);
        $data = $res->json('data');
        $this->assertCount(10, $data);
        $this->assertEquals('AW-001', $data[0]['sku']);
        $this->assertEquals('AW-010', $data[9]['sku']);
        $this->assertEquals('Wearables', $data[0]['category']['name']);
        $this->assertEquals(1, Category::where('tenant_id', $tenant->id)->where('name', 'Wearables')->count());

        $supplierSelects = array_filter(
            $queries,
            fn (array $q) => stripos($q['query'], 'from "suppliers"') !== false
                || stripos($q['query'], 'from `suppliers`') !== false
        );

        // Previously $product->load(['category','supplier']) ran 10 times inside the loop.
        $this->assertLessThanOrEqual(1, count($supplierSelects));
    }

    public function test_sale_store_update_and_destroy_batch_product_lookups_and_inserts(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        Sanctum::actingAs($owner);

        $products = [];
        for ($i = 1; $i <= 6; $i++) {
            $products[] = Product::create([
                'tenant_id' => $tenant->id,
                'name' => "Item {$i}",
                'sku' => "It-00{$i}",
                'stock' => 20,
                'cost_price' => 1000,
                'price' => 2000,
                'reorder_level' => 2,
            ]);
        }

        $items = array_map(fn (Product $p) => [
            'product_id' => $p->id,
            'quantity' => 2,
            'price' => 2000,
        ], $products);

        // 1. Store 6-item sale
        DB::flushQueryLog();
        DB::enableQueryLog();
        $storeRes = $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => $items,
        ]);
        $storeQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $storeRes->assertStatus(201);
        $saleId = $storeRes->json('data.id');

        $saleItemInserts = array_filter(
            $storeQueries,
            fn (array $q) => stripos($q['query'], 'insert into "sale_items"') !== false
                || stripos($q['query'], 'insert into `sale_items`') !== false
        );
        $movementInserts = array_filter(
            $storeQueries,
            fn (array $q) => stripos($q['query'], 'insert into "stock_movements"') !== false
                || stripos($q['query'], 'insert into `stock_movements`') !== false
        );

        $this->assertCount(1, $saleItemInserts);
        $this->assertCount(1, $movementInserts);
        foreach ($products as $p) {
            $this->assertEquals(18, $p->fresh()->stock);
        }

        // 2. Update sale items
        $updatedItems = array_map(fn (Product $p) => [
            'product_id' => $p->id,
            'quantity' => 3,
            'price' => 2500,
        ], $products);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $updateRes = $this->putJson("/api/sales/{$saleId}", ['items' => $updatedItems]);
        $updateQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $updateRes->assertStatus(200);
        foreach ($products as $p) {
            $this->assertEquals(17, $p->fresh()->stock);
        }

        $updateSaleItemInserts = array_filter(
            $updateQueries,
            fn (array $q) => stripos($q['query'], 'insert into "sale_items"') !== false
                || stripos($q['query'], 'insert into `sale_items`') !== false
        );
        $this->assertCount(1, $updateSaleItemInserts);

        // 3. Destroy sale and restore stock
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->deleteJson("/api/sales/{$saleId}")->assertStatus(200);
        $destroyQueries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach ($products as $p) {
            $this->assertEquals(20, $p->fresh()->stock);
        }

        $destroyProductSelects = array_filter(
            $destroyQueries,
            fn (array $q) => stripos($q['query'], 'from "products"') !== false
                || stripos($q['query'], 'from `products`') !== false
        );
        $this->assertCount(1, $destroyProductSelects);
    }

    public function test_purchase_store_update_and_destroy_batch_product_lookups_and_inserts(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        Sanctum::actingAs($owner);

        $supplier = Supplier::create([
            'tenant_id' => $tenant->id,
            'name' => 'Bulk Supplier',
        ]);

        $products = [];
        for ($i = 1; $i <= 5; $i++) {
            $products[] = Product::create([
                'tenant_id' => $tenant->id,
                'name' => "Supply {$i}",
                'sku' => "Su-00{$i}",
                'stock' => 10,
                'cost_price' => 500,
                'price' => 900,
                'reorder_level' => 2,
            ]);
        }

        $items = array_map(fn (Product $p) => [
            'product_id' => $p->id,
            'quantity' => 4,
            'cost_price' => 500,
        ], $products);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $storeRes = $this->postJson('/api/purchases', [
            'supplier_id' => $supplier->id,
            'items' => $items,
        ]);
        $storeQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $storeRes->assertStatus(201);
        $purchaseId = $storeRes->json('data.id');

        $purchaseItemInserts = array_filter(
            $storeQueries,
            fn (array $q) => stripos($q['query'], 'insert into "purchase_items"') !== false
                || stripos($q['query'], 'insert into `purchase_items`') !== false
        );
        $this->assertCount(1, $purchaseItemInserts);
        foreach ($products as $p) {
            $this->assertEquals(14, $p->fresh()->stock);
        }

        // Update purchase items
        $updatedItems = array_map(fn (Product $p) => [
            'product_id' => $p->id,
            'quantity' => 6,
            'cost_price' => 550,
        ], $products);

        $this->putJson("/api/purchases/{$purchaseId}", [
            'supplier_id' => $supplier->id,
            'items' => $updatedItems,
        ])->assertStatus(200);

        foreach ($products as $p) {
            $this->assertEquals(16, $p->fresh()->stock);
        }

        // Destroy purchase
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->deleteJson("/api/purchases/{$purchaseId}")->assertStatus(200);
        $destroyQueries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach ($products as $p) {
            $this->assertEquals(10, $p->fresh()->stock);
        }

        $destroyProductSelects = array_filter(
            $destroyQueries,
            fn (array $q) => stripos($q['query'], 'from "products"') !== false
                || stripos($q['query'], 'from `products`') !== false
        );
        $this->assertCount(1, $destroyProductSelects);
    }

    public function test_developer_subscription_sync_skips_already_synced_tenants_in_one_query(): void
    {
        for ($i = 1; $i <= 8; $i++) {
            Tenant::create([
                'name' => "Shop {$i}",
                'email' => "shop{$i}@example.com",
                'subscription_plan' => 'free',
                'subscription_status' => 'trial',
                'subscription_expires_at' => now()->addDays(20),
                'status' => 'active',
            ]);
        }

        $service = app(SubscriptionService::class);

        // First call backfills missing tenant_subscriptions rows
        $service->syncMissingFromTenants();
        $this->assertEquals(8, \App\Models\TenantSubscription::count());

        // Second call must detect all 8 tenants are already synced in 1 SQL query (0 updates/payment queries)
        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->syncMissingFromTenants();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $tenantQueries = array_filter(
            $queries,
            fn (array $q) => stripos($q['query'], 'from "tenants"') !== false
                || stripos($q['query'], 'from `tenants`') !== false
        );
        $paymentQueries = array_filter(
            $queries,
            fn (array $q) => stripos($q['query'], 'nexumpay_transactions') !== false
                || stripos($q['query'], 'momo_transactions') !== false
        );
        $writeQueries = array_filter(
            $queries,
            fn (array $q) => preg_match('/^\s*(insert|update|delete)\b/i', $q['query']) === 1
        );

        $this->assertCount(1, $tenantQueries);
        $this->assertCount(0, $paymentQueries);
        $this->assertCount(0, $writeQueries);
    }

    public function test_ai_business_context_builder_uses_sql_aggregates_accurately(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();

        $healthy = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Healthy Item',
            'sku' => 'He-001',
            'stock' => 50,
            'price' => 10000,
            'reorder_level' => 5,
        ]);
        $low = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Low Item',
            'sku' => 'Lo-001',
            'stock' => 3,
            'price' => 25000,
            'reorder_level' => 5,
        ]);
        $out = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Out Item',
            'sku' => 'Ou-001',
            'stock' => 0,
            'price' => 15000,
            'reorder_level' => 5,
        ]);

        $todaySale = Sale::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'total_amount' => 75000,
            'payment_method' => 'cash',
            'sale_date' => now(),
        ]);
        SaleItem::create([
            'tenant_id' => $tenant->id,
            'sale_id' => $todaySale->id,
            'product_id' => $low->id,
            'quantity' => 3,
            'price' => 25000,
            'subtotal' => 75000,
        ]);

        $lastMonthSale = Sale::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'total_amount' => 20000,
            'payment_method' => 'cash',
            'sale_date' => now()->subMonth(),
        ]);
        SaleItem::create([
            'tenant_id' => $tenant->id,
            'sale_id' => $lastMonthSale->id,
            'product_id' => $healthy->id,
            'quantity' => 2,
            'price' => 10000,
            'subtotal' => 20000,
        ]);

        Purchase::create([
            'tenant_id' => $tenant->id,
            'supplier_id' => null,
            'total_amount' => 30000,
            'purchase_date' => now()->toDateString(),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $snapshot = app(BusinessContextBuilder::class)->buildForTenant($tenant->id);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertStringContainsString('Today: UGX 75,000 (1 transactions)', $snapshot);
        $this->assertStringContainsString('This month: UGX 75,000 (1 transactions)', $snapshot);
        $this->assertStringContainsString('Last month: UGX 20,000 (1 transactions)', $snapshot);
        $this->assertStringContainsString('All-time total sales: UGX 95,000 (2 transactions)', $snapshot);
        $this->assertStringContainsString('PURCHASES (this month): UGX 30,000 (1 purchase orders)', $snapshot);
        $this->assertStringContainsString('ESTIMATED GROSS PROFIT (this month): UGX 45,000', $snapshot);
        $this->assertStringContainsString('Total products: 3', $snapshot);
        $this->assertStringContainsString('Low Item: 3 left (reorder at 5)', $snapshot);
        $this->assertStringContainsString('Out Item', $snapshot);
        $this->assertStringContainsString('Low Item: UGX 75,000 (3 units)', $snapshot);
        $this->assertStringContainsString('Healthy Item: UGX 20,000 (2 units)', $snapshot);

        // Must execute a bounded constant number of SQL aggregate queries (6 total)
        $this->assertCount(6, $queries);
    }
}
