<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->time('morning_start_time')->default('08:00:00');
            $table->time('afternoon_start_time')->default('12:00:00');
            $table->time('evening_start_time')->default('17:00:00');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->dropColumn([
                'morning_start_time',
                'afternoon_start_time',
                'evening_start_time',
            ]);
        });
    }
};
