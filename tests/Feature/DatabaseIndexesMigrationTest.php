<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseIndexesMigrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, list<string>>
     */
    private function expectedIndexes(): array
    {
        return [
            'sales' => [
                'idx_sales_tenant_date',
                'idx_sales_tenant_user_date',
                'idx_sales_tenant_payment',
            ],
            'purchases' => [
                'idx_purchases_tenant_date',
                'idx_purchases_tenant_supplier_date',
            ],
            'products' => [
                'idx_products_tenant_barcode',
                'idx_products_tenant_qr_code',
                'idx_products_tenant_sku',
                'idx_products_tenant_stock_reorder',
            ],
            'invoices' => [
                'idx_invoices_tenant_date',
                'idx_invoices_tenant_status',
            ],
            'quotations' => [
                'idx_quotations_tenant_date',
                'idx_quotations_tenant_status_date',
                'idx_quotations_tenant_valid_until',
            ],
            'stock_movements' => [
                'idx_stock_movements_tenant_date',
                'idx_stock_movements_tenant_product_date',
                'idx_stock_movements_tenant_type_date',
            ],
            'sale_items' => [
                'idx_sale_items_tenant_product',
            ],
            'purchase_items' => [
                'idx_purchase_items_tenant_product',
            ],
            'customers' => [
                'idx_customers_tenant_phone',
                'idx_customers_tenant_status',
                'idx_customers_tenant_created',
            ],
            'report_preferences' => [
                'idx_report_prefs_enabled_next_run',
            ],
            'generated_reports' => [
                'idx_gen_reports_tenant_type_gen_at',
            ],
        ];
    }

    private function hasIndex(string $tableName, string $indexName): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$tableName}')");
            foreach ($rows as $row) {
                if (($row->name ?? '') === $indexName) {
                    return true;
                }
            }
            return false;
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            return !empty(DB::select("SHOW INDEX FROM `{$tableName}` WHERE Key_name = ?", [$indexName]));
        }

        return false;
    }

    public function test_all_performance_indexes_exist_after_migration(): void
    {
        foreach ($this->expectedIndexes() as $table => $indexNames) {
            foreach ($indexNames as $indexName) {
                $this->assertTrue(
                    $this->hasIndex($table, $indexName),
                    "Expected index {$indexName} to exist on table {$table}"
                );
            }
        }
    }

    public function test_migration_is_idempotent_and_reversible(): void
    {
        $migration = require database_path('migrations/2026_12_27_000001_add_performance_indexes_to_core_tables.php');

        // Re-running up() when indexes already exist must not throw.
        $migration->up();

        // down() must cleanly remove every index it created.
        $migration->down();
        foreach ($this->expectedIndexes() as $table => $indexNames) {
            foreach ($indexNames as $indexName) {
                $this->assertFalse(
                    $this->hasIndex($table, $indexName),
                    "Expected index {$indexName} to be removed from table {$table} after rollback"
                );
            }
        }

        // Re-applying up() restores all indexes cleanly.
        $migration->up();
        foreach ($this->expectedIndexes() as $table => $indexNames) {
            foreach ($indexNames as $indexName) {
                $this->assertTrue(
                    $this->hasIndex($table, $indexName),
                    "Expected index {$indexName} to be restored on table {$table}"
                );
            }
        }
    }
}
