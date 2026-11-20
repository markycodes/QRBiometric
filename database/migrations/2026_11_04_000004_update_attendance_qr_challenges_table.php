<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('attendance_qr_challenges', 'kiosk_id')) {
            Schema::table('attendance_qr_challenges', function (Blueprint $table) {
                $table->uuid('kiosk_id')->nullable()->after('id');
            });
        }

        if (! Schema::hasColumn('attendance_qr_challenges', 'created_by_user_id')) {
            Schema::table('attendance_qr_challenges', function (Blueprint $table) {
                $table->unsignedBigInteger('created_by_user_id')->nullable()->after('kiosk_id');
            });
        }

        if (! Schema::hasColumn('attendance_qr_challenges', 'action')) {
            Schema::table('attendance_qr_challenges', function (Blueprint $table) {
                $table->string('action', 10)->nullable()->after('token_hash');
            });
        }

        if (! Schema::hasColumn('attendance_qr_challenges', 'revoked_at')) {
            Schema::table('attendance_qr_challenges', function (Blueprint $table) {
                $table->dateTime('revoked_at')->nullable()->after('expires_at');
            });
        }

        Schema::table('attendance_qr_challenges', function (Blueprint $table) {
            $table->uuid('kiosk_id')->nullable()->change();
            $table->unsignedBigInteger('created_by_user_id')->nullable()->change();
            $table->string('action', 10)->nullable()->change();
            $table->dateTime('expires_at')->nullable()->change();
        });

        DB::table('attendance_qr_challenges')->update([
            'kiosk_id' => null,
            'created_by_user_id' => null,
            'action' => 'clock_in',
            'revoked_at' => now(),
        ]);

        Schema::table('attendance_qr_challenges', function (Blueprint $table) {
            $table->foreign('created_by_user_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
            $table->index(['kiosk_id', 'action', 'revoked_at'], 'qr_challenges_kiosk_action_revoked');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_qr_challenges', function (Blueprint $table) {
            $table->dropIndex('qr_challenges_kiosk_action_revoked');
            $table->dropForeign(['created_by_user_id']);
            $table->dropColumn('created_by_user_id');
            $table->dropColumn(['kiosk_id', 'action', 'revoked_at']);
            $table->dateTime('expires_at')->nullable(false)->change();
        });
    }
};
