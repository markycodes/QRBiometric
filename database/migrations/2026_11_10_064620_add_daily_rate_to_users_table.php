<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('daily_rate', 10, 2)->default(0)->after('day_off_weekday');
        });

        $defaultDailyRate = DB::table('attendance_settings')->where('id', 1)->value('daily_rate') ?? 0;

        DB::table('users')
            ->where('role', 'employee')
            ->update(['daily_rate' => $defaultDailyRate]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('daily_rate');
        });
    }
};
