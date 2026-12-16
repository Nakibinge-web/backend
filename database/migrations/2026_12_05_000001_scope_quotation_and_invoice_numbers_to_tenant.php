<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->scopeUniqueToTenant('quotations', 'quotation_number', 'quotations_quotation_number_unique', 'quotations_tenant_quotation_number_unique');
        $this->scopeUniqueToTenant('invoices', 'invoice_number', 'invoices_invoice_number_unique', 'invoices_tenant_invoice_number_unique');
    }

    public function down(): void
    {
        $this->restoreGlobalUnique('quotations', 'quotation_number', 'quotations_quotation_number_unique', 'quotations_tenant_quotation_number_unique');
        $this->restoreGlobalUnique('invoices', 'invoice_number', 'invoices_invoice_number_unique', 'invoices_tenant_invoice_number_unique');
    }

    private function scopeUniqueToTenant(string $tableName, string $column, string $oldIndex, string $newIndex): void
    {
        if (!Schema::hasTable($tableName)) {
            return;
        }

        // Drop old global unique index if present
        if ($this->indexExists($tableName, $oldIndex)) {
            try {
                Schema::table($tableName, function (Blueprint $table) use ($oldIndex) {
                    $table->dropUnique($oldIndex);
                });
            } catch (\Throwable $e) {
                try {
                    Schema::table($tableName, function (Blueprint $table) use ($column) {
                        $table->dropUnique([$column]);
                    });
                } catch (\Throwable $inner) {
                    // Ignore if already dropped
                }
            }
        }

        // Add tenant-scoped composite unique index if not already present
        if (!$this->indexExists($tableName, $newIndex)) {
            try {
                Schema::table($tableName, function (Blueprint $table) use ($column, $newIndex) {
                    $table->unique(['tenant_id', $column], $newIndex);
                });
            } catch (\Throwable $e) {
                // Ignore if already exists
            }
        }
    }

    private function restoreGlobalUnique(string $tableName, string $column, string $oldIndex, string $newIndex): void
    {
        if (!Schema::hasTable($tableName)) {
            return;
        }

        if ($this->indexExists($tableName, $newIndex)) {
            try {
                Schema::table($tableName, function (Blueprint $table) use ($newIndex) {
                    $table->dropUnique($newIndex);
                });
            } catch (\Throwable $e) {
                // Ignore if already dropped
            }
        }

        if (!$this->indexExists($tableName, $oldIndex)) {
            try {
                Schema::table($tableName, function (Blueprint $table) use ($column, $oldIndex) {
                    $table->unique($column, $oldIndex);
                });
            } catch (\Throwable $e) {
                // Ignore if duplicates prevent restoring global unique
            }
        }
    }

    private function indexExists(string $tableName, string $indexName): bool
    {
        try {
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
        } catch (\Throwable $e) {
            return true;
        }

        return false;
    }
};
