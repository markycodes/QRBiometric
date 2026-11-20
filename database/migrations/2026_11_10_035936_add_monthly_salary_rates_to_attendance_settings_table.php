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
        Schema::table('attendance_settings', function (Blueprint $table)         {
            Schema::table('attendance_settings', function (Blueprint $table) {
                $table->decimal('daily_rate', 10, 2)->default(0)->after('afternoon_late_time');
                $table->decimal('deduction_per_minute', 10, 2)->default(0)->after('daily_rate');
                $table->decimal('deduction_per_hour', 10, 2)->default(0)->after('deduction_per_minute');
            });
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table)         {
            Schema::table('attendance_settings', function (Blueprint $table) {
                $table->dropColumn(['daily_rate', 'deduction_per_minute', 'deduction_per_hour']);
            });
        });
    }
};
