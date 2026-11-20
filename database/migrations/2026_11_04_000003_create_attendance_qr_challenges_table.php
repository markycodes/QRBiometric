<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_qr_challenges', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->dateTime('expires_at')->index();
            $table->timestamps();
        });

        Schema::create('attendance_qr_scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_qr_challenge_id')
                ->constrained('attendance_qr_challenges')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attendance_session_id')
                ->constrained('attendance_sessions')
                ->cascadeOnDelete();
            $table->string('action', 10);
            $table->dateTime('scanned_at');
            $table->unique(['attendance_qr_challenge_id', 'user_id']);
            $table->index(['user_id', 'scanned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_qr_scans');
        Schema::dropIfExists('attendance_qr_challenges');
    }
};
