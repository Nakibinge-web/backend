<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            // Check if a unique index on `email` already exists before adding
            $hasUniqueEmail = false;
            try {
                $indexes = DB::select("SHOW INDEXES FROM users WHERE Column_name = 'email' AND Non_unique = 0");
                $hasUniqueEmail = !empty($indexes);
            } catch (\Throwable $e) {
                // Non-MySQL driver (e.g. SQLite in unit tests): add index cleanly below
            }

            if (!$hasUniqueEmail) {
                try {
                    Schema::table('users', function (Blueprint $table) {
                        $table->unique('email');
                    });
                } catch (\Throwable $e) {
                    // Ignore if unique constraint already exists
                }
            }
        }

        // Synchronize Starter & Business quotas on existing tenant_subscriptions rows
        if (Schema::hasTable('tenant_subscriptions')) {
            DB::table('tenant_subscriptions')
                ->whereRaw('LOWER(plan_name) = ?', ['starter'])
                ->update([
                    'max_users'    => 10,
                    'max_products' => 200,
                ]);

            DB::table('tenant_subscriptions')
                ->whereRaw('LOWER(plan_name) = ?', ['business'])
                ->update([
                    'max_products' => 1000,
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users')) {
            try {
                Schema::table('users', function (Blueprint $table) {
                    $table->dropUnique(['email']);
                });
            } catch (\Throwable $e) {
                // Ignore if index does not exist
            }
        }
    }
};
