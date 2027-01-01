<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('feedbacks')) {
            return;
        }

        Schema::create('feedbacks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->string('category', 50)->default('general');
            $table->text('comment');
            $table->timestamps();

            $table->index(['tenant_id', 'created_at'], 'idx_feedbacks_tenant_created');
            $table->index(['tenant_id', 'rating'], 'idx_feedbacks_tenant_rating');
            $table->index(['user_id'], 'idx_feedbacks_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedbacks');
    }
};
