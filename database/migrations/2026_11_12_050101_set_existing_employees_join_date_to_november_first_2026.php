<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('users')
            ->where('role', 'employee')
            ->update(['created_at' => '2026-11-01 12:00:00']);
    }

    /**
     * The previous creation timestamps are not stored, so this data update cannot be reversed safely.
     */
    public function down(): void
    {
    }
};
