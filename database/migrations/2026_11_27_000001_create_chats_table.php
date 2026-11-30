<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->onDelete('cascade');
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('role', 20); // 'user' | 'assistant'
            $table->longText('message');
            $table->string('provider', 50)->nullable();
            $table->string('provider_label', 100)->nullable();
            $table->string('model', 100)->nullable();
            $table->boolean('failover_used')->default(false);
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'id'], 'chats_tenant_user_id_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chats');
    }
};
