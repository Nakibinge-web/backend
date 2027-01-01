<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('feedbacks')) {
            return;
        }

        Schema::table('feedbacks', function (Blueprint $table) {
            if (!Schema::hasColumn('feedbacks', 'review_status')) {
                $table->string('review_status', 30)->default('new')->after('comment');
            }
            if (!Schema::hasColumn('feedbacks', 'developer_notes')) {
                $table->text('developer_notes')->nullable()->after('review_status');
            }
            if (!Schema::hasColumn('feedbacks', 'reviewed_by')) {
                $table->foreignId('reviewed_by')
                    ->nullable()
                    ->after('developer_notes')
                    ->constrained('users')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('feedbacks', 'reviewed_at')) {
                $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            }
        });

        try {
            Schema::table('feedbacks', function (Blueprint $table) {
                $table->index(['review_status', 'created_at'], 'idx_feedbacks_review_status_created');
            });
        } catch (\Throwable $e) {
            // Index already exists
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('feedbacks')) {
            return;
        }

        Schema::table('feedbacks', function (Blueprint $table) {
            try {
                $table->dropIndex('idx_feedbacks_review_status_created');
            } catch (\Throwable $e) {
                // Ignore if index does not exist
            }

            if (Schema::hasColumn('feedbacks', 'reviewed_by')) {
                try {
                    $table->dropForeign(['reviewed_by']);
                } catch (\Throwable $e) {
                    // Ignore for SQLite or missing constraint
                }
                $table->dropColumn('reviewed_by');
            }

            foreach (['reviewed_at', 'developer_notes', 'review_status'] as $column) {
                if (Schema::hasColumn('feedbacks', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
