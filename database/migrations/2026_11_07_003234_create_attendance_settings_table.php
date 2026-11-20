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
        Schema::create('attendance_settings', function (Blueprint $table) {
            $table->id();
            $table->time('morning_late_time')->default('08:06:00');
            $table->time('afternoon_late_time')->default('13:06:00');
            $table->timestamps();
        });

        DB::table('attendance_settings')->insert([
            'id' => 1,
            'morning_late_time' => '08:06:00',
            'afternoon_late_time' => '13:06:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_settings');
    }
};
