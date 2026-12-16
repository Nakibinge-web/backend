<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            if (!Schema::hasColumn('tenants', 'logo_data')) {
                $table->longText('logo_data')->nullable()->after('logo_path');
            }
            if (!Schema::hasColumn('tenants', 'signature_data')) {
                $table->longText('signature_data')->nullable()->after('signature_path');
            }
        });

        Schema::table('invoices', function (Blueprint $table) {
            if (!Schema::hasColumn('invoices', 'tin')) {
                $table->string('tin', 100)->nullable()->after('notes');
            }
            if (!Schema::hasColumn('invoices', 'payment_terms')) {
                $table->string('payment_terms', 255)->nullable()->after('tin');
            }
            if (!Schema::hasColumn('invoices', 'bank_name')) {
                $table->string('bank_name', 255)->nullable()->after('payment_terms');
            }
            if (!Schema::hasColumn('invoices', 'account_name')) {
                $table->string('account_name', 255)->nullable()->after('bank_name');
            }
            if (!Schema::hasColumn('invoices', 'account_number')) {
                $table->string('account_number', 255)->nullable()->after('account_name');
            }
            if (!Schema::hasColumn('invoices', 'mobile_money_number')) {
                $table->string('mobile_money_number', 100)->nullable()->after('account_number');
            }
            if (!Schema::hasColumn('invoices', 'mobile_money_name')) {
                $table->string('mobile_money_name', 255)->nullable()->after('mobile_money_number');
            }
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $cols = array_values(array_filter(['logo_data', 'signature_data'], fn ($c) => Schema::hasColumn('tenants', $c)));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('invoices', function (Blueprint $table) {
            $cols = array_values(array_filter([
                'tin',
                'payment_terms',
                'bank_name',
                'account_name',
                'account_number',
                'mobile_money_number',
                'mobile_money_name',
            ], fn ($c) => Schema::hasColumn('invoices', $c)));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
