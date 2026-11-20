<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $scheduleTimezone = config('app.work_schedule_timezone');
        $applicationTimezone = config('app.timezone');

        DB::table('attendance_sessions')
            ->whereNull('afternoon_clock_in')
            ->whereNull('afternoon_clock_out')
            ->whereNull('evening_clock_in')
            ->whereNull('evening_clock_out')
            ->orderBy('id')
            ->chunkById(500, function ($entries) use ($applicationTimezone, $scheduleTimezone): void {
                foreach ($entries as $entry) {
                    $legacyClockIn = $entry->morning_clock_in ?? $entry->clock_in;
                    if ($legacyClockIn === null) {
                        continue;
                    }

                    $localClockIn = CarbonImmutable::parse($legacyClockIn, $applicationTimezone)
                        ->setTimezone($scheduleTimezone);
                    if ($localClockIn->hour < 17) {
                        continue;
                    }

                    DB::table('attendance_sessions')
                        ->where('id', $entry->id)
                        ->update([
                            'morning_clock_in' => null,
                            'morning_clock_out' => null,
                            'evening_clock_in' => $legacyClockIn,
                            'evening_clock_out' => $entry->morning_clock_out ?? $entry->clock_out,
                        ]);
                }
            });
    }

    public function down(): void
    {
        DB::table('attendance_sessions')
            ->whereNull('afternoon_clock_in')
            ->whereNull('afternoon_clock_out')
            ->whereNull('morning_clock_in')
            ->whereNull('morning_clock_out')
            ->whereNotNull('evening_clock_in')
            ->orderBy('id')
            ->chunkById(500, function ($entries): void {
                foreach ($entries as $entry) {
                    DB::table('attendance_sessions')
                        ->where('id', $entry->id)
                        ->update([
                            'morning_clock_in' => $entry->clock_in ?? $entry->evening_clock_in,
                            'morning_clock_out' => $entry->clock_out ?? $entry->evening_clock_out,
                            'evening_clock_in' => null,
                            'evening_clock_out' => null,
                        ]);
                }
            });
    }
};
