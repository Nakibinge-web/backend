<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenant_subscriptions')) {
            Schema::table('tenant_subscriptions', function (Blueprint $table) {
                $table->unsignedInteger('max_users')->nullable()->change();
                $table->unsignedInteger('max_products')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tenant_subscriptions')) {
            Schema::table('tenant_subscriptions', function (Blueprint $table) {
                $table->unsignedInteger('max_users')->default(5)->nullable(false)->change();
                $table->unsignedInteger('max_products')->default(500)->nullable(false)->change();
            });
        }
    }
};
