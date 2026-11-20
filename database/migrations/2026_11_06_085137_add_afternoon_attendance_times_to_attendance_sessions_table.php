<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('attendance_sessions', 'morning_clock_in')) {
                $table->dateTime('morning_clock_in')->nullable()->after('work_date');
            }
            if (! Schema::hasColumn('attendance_sessions', 'morning_clock_out')) {
                $table->dateTime('morning_clock_out')->nullable()->after('morning_clock_in');
            }
            if (! Schema::hasColumn('attendance_sessions', 'afternoon_clock_in')) {
                $table->dateTime('afternoon_clock_in')->nullable()->after('morning_clock_out');
            }
            if (! Schema::hasColumn('attendance_sessions', 'afternoon_clock_out')) {
                $table->dateTime('afternoon_clock_out')->nullable()->after('afternoon_clock_in');
            }
        });

        DB::table('attendance_sessions')
            ->where(function ($query): void {
                $query->whereNull('morning_clock_in')
                    ->orWhereNull('morning_clock_out');
            })
            ->update([
                'morning_clock_in' => DB::raw('COALESCE(morning_clock_in, clock_in)'),
                'morning_clock_out' => DB::raw('COALESCE(morning_clock_out, clock_out)'),
            ]);

        if (! Schema::hasColumn('attendance_qr_scans', 'work_date')) {
            Schema::table('attendance_qr_scans', function (Blueprint $table) {
                $table->date('work_date')->nullable()->after('scanned_at');
            });
        }

        Schema::table('attendance_qr_scans', function (Blueprint $table) {
            $table->string('action', 20)->change();
        });

        DB::table('attendance_qr_scans')
            ->whereNull('work_date')
            ->orderBy('id')
            ->chunkById(500, function ($scans): void {
                $sessionDates = DB::table('attendance_sessions')
                    ->whereIn('id', $scans->pluck('attendance_session_id'))
                    ->pluck('work_date', 'id');

                foreach ($scans as $scan) {
                    if (isset($sessionDates[$scan->attendance_session_id])) {
                        DB::table('attendance_qr_scans')
                            ->where('id', $scan->id)
                            ->update(['work_date' => $sessionDates[$scan->attendance_session_id]]);
                    }
                }
            });

        Schema::table('attendance_qr_scans', function (Blueprint $table) {
            $table->date('work_date')->nullable(false)->change();
        });

        if (! Schema::hasIndex('attendance_qr_scans', 'attendance_qr_scans_daily_action_unique')) {
            Schema::table('attendance_qr_scans', function (Blueprint $table) {
                $table->unique(
                    ['attendance_qr_challenge_id', 'user_id', 'action', 'work_date'],
                    'attendance_qr_scans_daily_action_unique'
                );
            });
        }

        if (Schema::hasIndex('attendance_qr_scans', 'attendance_qr_scans_attendance_qr_challenge_id_user_id_unique')) {
            Schema::table('attendance_qr_scans', function (Blueprint $table) {
                $table->dropUnique('attendance_qr_scans_attendance_qr_challenge_id_user_id_unique');
            });
        }

        if (! Schema::hasIndex('attendance_qr_scans', 'attendance_qr_scans_user_id_work_date_index')) {
            Schema::table('attendance_qr_scans', function (Blueprint $table) {
                $table->index(['user_id', 'work_date']);
            });
        }
    }

    public function down(): void
    {
        $hasRepeatedChallengeScans = DB::table('attendance_qr_scans')
            ->select('attendance_qr_challenge_id', 'user_id')
            ->groupBy('attendance_qr_challenge_id', 'user_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasRepeatedChallengeScans) {
            throw new RuntimeException(
                'Cannot roll back daily attendance scans after a shared QR code has been reused.'
            );
        }

        Schema::table('attendance_qr_scans', function (Blueprint $table) {
            $table->unique(['attendance_qr_challenge_id', 'user_id']);
            $table->dropUnique('attendance_qr_scans_daily_action_unique');
            $table->dropIndex(['user_id', 'work_date']);
            $table->dropColumn('work_date');
            $table->string('action', 10)->change();
        });

        Schema::table('attendance_sessions', function (Blueprint $table) {
            $table->dropColumn([
                'morning_clock_in',
                'morning_clock_out',
                'afternoon_clock_in',
                'afternoon_clock_out',
            ]);
        });
    }
};
