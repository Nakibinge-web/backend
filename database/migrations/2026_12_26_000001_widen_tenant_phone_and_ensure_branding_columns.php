<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            if (!Schema::hasColumn('tenants', 'receipt_color')) {
                $table->string('receipt_color', 30)->default('rose')->after('address');
            }
            if (!Schema::hasColumn('tenants', 'logo_data')) {
                $table->longText('logo_data')->nullable()->after('logo_path');
            }
            if (!Schema::hasColumn('tenants', 'signature_data')) {
                $table->longText('signature_data')->nullable()->after('signature_path');
            }
        });

        // Widen tenants.phone from VARCHAR(20) to VARCHAR(50) to match validation rules
        // and prevent MySQL strict-mode SQLSTATE[22001] 1406 truncation errors.
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true) && Schema::hasColumn('tenants', 'phone')) {
            DB::statement('ALTER TABLE `tenants` MODIFY `phone` VARCHAR(50) NULL');
        } elseif ($driver === 'pgsql' && Schema::hasColumn('tenants', 'phone')) {
            DB::statement('ALTER TABLE tenants ALTER COLUMN phone TYPE VARCHAR(50)');
        }
    }

    public function down(): void
    {
        // Non-destructive: do not shrink phone column or drop branding columns on rollback
    }
};
