<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Standard composite B-tree indexes to add across multi-tenant operational tables.
     *
     * @var array<string, array<string, list<string>>>
     */
    private array $indexes = [
        'sales' => [
            'idx_sales_tenant_date' => ['tenant_id', 'sale_date'],
            'idx_sales_tenant_user_date' => ['tenant_id', 'user_id', 'sale_date'],
            'idx_sales_tenant_payment' => ['tenant_id', 'payment_method'],
        ],
        'purchases' => [
            'idx_purchases_tenant_date' => ['tenant_id', 'purchase_date'],
            'idx_purchases_tenant_supplier_date' => ['tenant_id', 'supplier_id', 'purchase_date'],
        ],
        'products' => [
            'idx_products_tenant_barcode' => ['tenant_id', 'barcode'],
            'idx_products_tenant_sku' => ['tenant_id', 'sku'],
            'idx_products_tenant_stock_reorder' => ['tenant_id', 'stock', 'reorder_level'],
        ],
        'invoices' => [
            'idx_invoices_tenant_date' => ['tenant_id', 'invoice_date'],
            'idx_invoices_tenant_status' => ['tenant_id', 'payment_status'],
        ],
        'quotations' => [
            'idx_quotations_tenant_date' => ['tenant_id', 'quotation_date'],
            'idx_quotations_tenant_status_date' => ['tenant_id', 'status', 'quotation_date'],
            'idx_quotations_tenant_valid_until' => ['tenant_id', 'valid_until'],
        ],
        'stock_movements' => [
            'idx_stock_movements_tenant_date' => ['tenant_id', 'date'],
            'idx_stock_movements_tenant_product_date' => ['tenant_id', 'product_id', 'date'],
            'idx_stock_movements_tenant_type_date' => ['tenant_id', 'type', 'date'],
        ],
        'sale_items' => [
            'idx_sale_items_tenant_product' => ['tenant_id', 'product_id'],
        ],
        'purchase_items' => [
            'idx_purchase_items_tenant_product' => ['tenant_id', 'product_id'],
        ],
        'customers' => [
            'idx_customers_tenant_phone' => ['tenant_id', 'phone'],
            'idx_customers_tenant_status' => ['tenant_id', 'status'],
            'idx_customers_tenant_created' => ['tenant_id', 'created_at'],
        ],
        'report_preferences' => [
            'idx_report_prefs_enabled_next_run' => ['is_enabled', 'next_run_at'],
        ],
        'generated_reports' => [
            'idx_gen_reports_tenant_type_gen_at' => ['tenant_id', 'report_type', 'generated_at'],
        ],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $tableName => $tableIndexes) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            foreach ($tableIndexes as $indexName => $columns) {
                if (!Schema::hasColumns($tableName, $columns) || $this->indexExists($tableName, $indexName)) {
                    continue;
                }

                Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName) {
                    $table->index($columns, $indexName);
                });
            }
        }

        // products.qr_code is VARCHAR(500); use a 191-char prefix on MySQL/MariaDB
        // to stay compact and compatible across all InnoDB key-length settings.
        $this->addProductsQrCodeIndex();
    }

    public function down(): void
    {
        $this->dropIndexIfExists('products', 'idx_products_tenant_qr_code');

        foreach ($this->indexes as $tableName => $tableIndexes) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            foreach (array_keys($tableIndexes) as $indexName) {
                $this->dropIndexIfExists($tableName, $indexName);
            }
        }
    }

    private function addProductsQrCodeIndex(): void
    {
        $tableName = 'products';
        $indexName = 'idx_products_tenant_qr_code';

        if (
            !Schema::hasTable($tableName)
            || !Schema::hasColumns($tableName, ['tenant_id', 'qr_code'])
            || $this->indexExists($tableName, $indexName)
        ) {
            return;
        }

        $driver = DB::getDriverName();
        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE `products` ADD INDEX `{$indexName}` (`tenant_id`, `qr_code`(191))");
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($indexName) {
            $table->index(['tenant_id', 'qr_code'], $indexName);
        });
    }

    private function dropIndexIfExists(string $tableName, string $indexName): void
    {
        if (!Schema::hasTable($tableName) || !$this->indexExists($tableName, $indexName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($indexName) {
            $table->dropIndex($indexName);
        });
    }

    private function indexExists(string $tableName, string $indexName): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $rows = DB::select("SHOW INDEX FROM `{$tableName}` WHERE Key_name = ?", [$indexName]);
            return !empty($rows);
        }

        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$tableName}')");
            foreach ($rows as $row) {
                if (($row->name ?? '') === $indexName) {
                    return true;
                }
            }
            return false;
        }

        if ($driver === 'pgsql') {
            $rows = DB::select(
                'SELECT indexname FROM pg_indexes WHERE tablename = ? AND indexname = ?',
                [$tableName, $indexName]
            );
            return !empty($rows);
        }

        return false;
    }
};
