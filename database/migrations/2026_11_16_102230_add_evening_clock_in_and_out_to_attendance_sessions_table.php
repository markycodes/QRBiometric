<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_sessions', function (Blueprint $table) {
            $table->dateTime('evening_clock_in')->nullable()->after('afternoon_clock_out');
            $table->dateTime('evening_clock_out')->nullable()->after('evening_clock_in');
        });

    }

    public function down(): void
    {
        Schema::table('attendance_sessions', function (Blueprint $table) {
            $table->dropColumn(['evening_clock_in', 'evening_clock_out']);
        });
    }
};
