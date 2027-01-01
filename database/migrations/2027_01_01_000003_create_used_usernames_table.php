<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('used_usernames')) {
            Schema::create('used_usernames', function (Blueprint $table) {
                $table->id();
                $table->string('username', 30)->unique();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->timestamps();

                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }

        // Backfill all existing usernames so they are permanently reserved even if later changed or deleted.
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'username')) {
            $now = now();
            $rows = DB::table('users')
                ->whereNotNull('username')
                ->where('username', '!=', '')
                ->select('id', 'username')
                ->get();

            foreach ($rows as $row) {
                $normalized = strtolower(trim((string) $row->username));
                if ($normalized === '' || mb_strlen($normalized) > 30) {
                    continue;
                }

                DB::table('used_usernames')->insertOrIgnore([
                    'username'   => $normalized,
                    'user_id'    => $row->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('used_usernames');
    }
};
