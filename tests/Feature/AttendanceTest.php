<?php

namespace Tests\Feature;

use App\Models\AttendanceQrChallenge;
use App\Models\AttendanceQrScan;
use App\Models\AttendanceSession;
use App\Models\Course;
use App\Models\MonthlyPayrollItem;
use App\Models\Teacher;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_late_clock_ins_are_marked_and_overtime_after_five_is_calculated(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        Carbon::setTestNow(Carbon::parse('2026-11-04 08:06:00', 'Asia/Manila'));

        $employee = User::create([
            'name' => 'Jordan Lee',
            'email' => 'jordan@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $kioskId = (string) Str::uuid();
        $timeInToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('entry.late', true)
            ->assertJsonPath('entry.overtimeMinutes', 0);

        Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'Asia/Manila'));
        $timeOutToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_out',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('entry.late', true)
            ->assertJsonPath('period', 'morning')
            ->assertJsonPath('entry.overtimeMinutes', 0);

        Carbon::setTestNow(Carbon::parse('2026-11-04 13:00:00', 'Asia/Manila'));
        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon');

        Carbon::setTestNow(Carbon::parse('2026-11-04 17:00:00', 'Asia/Manila'));
        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon')
            ->assertJsonPath('entry.overtimeMinutes', 0)
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.activePeriod', null)
            ->assertJsonPath('entry.complete', true);

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.eveningClockIn', '2026-11-04T17:00:00+08:00')
            ->assertJsonPath('entry.activePeriod', 'evening');
        Carbon::setTestNow(Carbon::parse('2026-11-04 21:00:00', 'Asia/Manila'));
        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.eveningClockOut', '2026-11-04T21:00:00+08:00')
            ->assertJsonPath('entry.overtimeMinutes', 240)
            ->assertJsonPath('entry.complete', true);

        $this->assertDatabaseCount('attendance_sessions', 1);
        $this->assertDatabaseCount('attendance_qr_scans', 6);
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-04',
            'morning_clock_in' => '2026-11-04 00:06:00',
            'morning_clock_out' => '2026-11-04 04:00:00',
            'afternoon_clock_in' => '2026-11-04 05:00:00',
            'afternoon_clock_out' => '2026-11-04 09:00:00',
            'evening_clock_in' => '2026-11-04 09:00:00',
            'evening_clock_out' => '2026-11-04 13:00:00',
        ]);
        $this->assertDatabaseHas('attendance_qr_scans', [
            'user_id' => $employee->id,
            'action' => 'afternoon_out',
            'work_date' => '2026-11-04',
        ]);

    }

    public function test_first_afternoon_attendance_is_recorded_and_paid_as_a_half_day(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-11 12:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'daily_rate' => '1000.00',
            'monthly_salary' => '1000.00',
        ]);
        $kioskId = (string) Str::uuid();
        $timeInToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon')
            ->assertJsonPath('entry.morningClockIn', null)
            ->assertJsonPath('entry.halfDay', true)
            ->assertJsonPath('entry.activePeriod', 'afternoon');

        $this->travelTo(Carbon::parse('2026-11-11 17:00:00', 'Asia/Manila'));
        $timeOutToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_out',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.activePeriod', null)
            ->assertJsonPath('entry.complete', true)
            ->assertJsonPath('entry.workedMinutes', 300);
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-11',
            'morning_clock_in' => null,
            'morning_clock_out' => null,
            'afternoon_clock_in' => '2026-11-11 04:00:00',
            'afternoon_clock_out' => '2026-11-11 09:00:00',
            'evening_clock_in' => null,
            'evening_clock_out' => null,
        ]);

        $this->actingAs($employee)->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('summary.attendanceDays', 0.5)
            ->assertJsonPath('summary.grossPay', '1000.00')
            ->assertJsonPath('summary.netSalary', '1000.00')
            ->assertJsonPath('days.0.attendanceType', 'half-day')
            ->assertJsonPath('days.0.basePay', '500.00');

        $this->actingAs($admin)
            ->getJson('/api/admin/payroll?month=2026-11')
            ->assertOk()
            ->assertJsonPath('summary.attendanceDays', 0.5)
            ->assertJsonPath('summary.grossPay', '1000.00')
            ->assertJsonPath('employees.0.summary.attendanceDays', 0.5);
    }

    public function test_shared_attendance_qr_alternates_student_afternoon_and_evening_scans(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-11 13:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
            'course_id' => Course::create(['name' => 'Information Technology'])->id,
            'teacher_id' => Teacher::create(['name' => 'Alex Reyes'])->id,
        ]);
        $kioskId = (string) Str::uuid();
        $token = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'auto',
            ])
            ->assertOk()
            ->assertJsonPath('action', 'auto')
            ->json('token');

        $this->actingAs($student)
            ->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in')
            ->assertJsonPath('period', 'afternoon')
            ->assertJsonPath('entry.morningClockIn', null)
            ->assertJsonPath('entry.afternoonClockIn', '2026-11-11T13:00:00+08:00');

        $this->travelTo(Carbon::parse('2026-11-11 17:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('action', 'clock_out')
            ->assertJsonPath('period', 'afternoon')
            ->assertJsonPath('entry.afternoonClockOut', '2026-11-11T17:00:00+08:00')
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.eveningClockOut', null);

        $this->travelTo(Carbon::parse('2026-11-11 17:01:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in')
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.afternoonClockOut', '2026-11-11T17:00:00+08:00')
            ->assertJsonPath('entry.eveningClockIn', '2026-11-11T17:01:00+08:00');

        $this->travelTo(Carbon::parse('2026-11-11 22:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('action', 'clock_out')
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.eveningClockOut', '2026-11-11T22:00:00+08:00')
            ->assertJsonPath('entry.complete', true);

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $student->id,
            'work_date' => '2026-11-11',
            'morning_clock_in' => null,
            'morning_clock_out' => null,
            'afternoon_clock_in' => '2026-11-11 05:00:00',
            'afternoon_clock_out' => '2026-11-11 09:00:00',
            'evening_clock_in' => '2026-11-11 09:01:00',
            'evening_clock_out' => '2026-11-11 14:00:00',
        ]);
    }

    public function test_shared_qr_records_evening_out_when_afternoon_session_is_closed_at_six(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-19 13:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $token = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => (string) Str::uuid(),
                'action' => 'auto',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon')
            ->assertJsonPath('entry.afternoonClockIn', '2026-11-19T13:00:00+08:00');

        $this->travelTo(Carbon::parse('2026-11-19 18:00:00', 'Asia/Manila'));
        $this->getJson('/api/attendance?scope=today')
            ->assertOk()
            ->assertJsonPath('scheduleTime', '18:00')
            ->assertJsonPath('activeSession.activePeriod', 'afternoon');

        $this->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('action', 'clock_out')
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.afternoonClockOut', null)
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.eveningClockOut', '2026-11-19T18:00:00+08:00')
            ->assertJsonPath('entry.activePeriod', null)
            ->assertJsonPath('entry.complete', true);

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-19',
            'afternoon_clock_in' => '2026-11-19 05:00:00',
            'afternoon_clock_out' => null,
            'evening_clock_in' => null,
            'evening_clock_out' => '2026-11-19 10:00:00',
        ]);
    }

    public function test_shared_attendance_qr_starts_evening_at_five_when_no_period_is_open(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-11 17:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $token = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => (string) Str::uuid(),
                'action' => 'auto',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in')
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.morningClockIn', null)
            ->assertJsonPath('entry.afternoonClockIn', null)
            ->assertJsonPath('entry.eveningClockIn', '2026-11-11T17:00:00+08:00');

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-11',
            'morning_clock_in' => null,
            'afternoon_clock_in' => null,
            'evening_clock_in' => '2026-11-11 09:00:00',
        ]);
    }

    public function test_shared_qr_respects_selected_time_in_and_time_out_actions(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-19 12:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $token = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => (string) Str::uuid(),
                'action' => 'auto',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->getJson('/api/attendance?scope=today')
            ->assertOk()
            ->assertJsonPath('activeSession', null);

        $this->postJson('/api/attendance/scan-qr', [
            'token' => $token,
            'action' => 'clock_in',
        ])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in')
            ->assertJsonPath('period', 'afternoon');

        $this->getJson('/api/attendance?scope=today')
            ->assertOk()
            ->assertJsonPath('activeSession.activePeriod', 'afternoon');

        $this->postJson('/api/attendance/scan-qr', [
            'token' => $token,
            'action' => 'clock_in',
        ])
            ->assertUnprocessable();

        $this->travelTo(Carbon::parse('2026-11-19 13:15:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', [
            'token' => $token,
            'action' => 'clock_out',
        ])
            ->assertOk()
            ->assertJsonPath('action', 'clock_out')
            ->assertJsonPath('period', 'afternoon')
            ->assertJsonPath('entry.afternoonClockOut', '2026-11-19T13:15:00+08:00');

        $this->getJson('/api/attendance?scope=today')
            ->assertOk()
            ->assertJsonPath('activeSession', null);

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-19',
            'afternoon_clock_in' => '2026-11-19 04:00:00',
            'afternoon_clock_out' => '2026-11-19 05:15:00',
        ]);
        $this->assertDatabaseCount('attendance_qr_scans', 2);
    }

    public function test_selected_time_out_records_out_only_when_a_session_has_no_time_in(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-18 10:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $token = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => (string) Str::uuid(),
                'action' => 'auto',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', [
                'token' => $token,
                'action' => 'clock_out',
            ])
            ->assertOk()
            ->assertJsonPath('action', 'clock_out')
            ->assertJsonPath('period', 'morning')
            ->assertJsonPath('entry.morningClockIn', null)
            ->assertJsonPath('entry.morningClockOut', '2026-11-18T10:00:00+08:00');

        $this->postJson('/api/attendance/scan-qr', [
            'token' => $token,
            'action' => 'clock_out',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.action.0', 'The morning time-out has already been recorded.');
        $this->assertDatabaseCount('attendance_qr_scans', 1);

        $this->travelTo(Carbon::parse('2026-11-19 13:15:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', [
            'token' => $token,
            'action' => 'clock_out',
        ])
            ->assertOk()
            ->assertJsonPath('action', 'clock_out')
            ->assertJsonPath('period', 'afternoon')
            ->assertJsonPath('entry.afternoonClockIn', null)
            ->assertJsonPath('entry.afternoonClockOut', '2026-11-19T13:15:00+08:00');

        $this->travelTo(Carbon::parse('2026-11-20 18:15:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', [
            'token' => $token,
            'action' => 'clock_out',
        ])
            ->assertOk()
            ->assertJsonPath('action', 'clock_out')
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.eveningClockOut', '2026-11-20T18:15:00+08:00');

        $this->assertDatabaseCount('attendance_sessions', 3);
        $this->assertDatabaseCount('attendance_qr_scans', 3);
    }

    public function test_day_shift_clock_out_before_six_is_recorded_as_afternoon_out(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-18 13:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $kioskId = (string) Str::uuid();
        $timeInToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon');

        $this->travelTo(Carbon::parse('2026-11-18 17:59:00', 'Asia/Manila'));
        $timeOutToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_out',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon')
            ->assertJsonPath('entry.afternoonClockOut', '2026-11-18T17:59:00+08:00')
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.activePeriod', null)
            ->assertJsonPath('entry.complete', true);
    }

    public function test_late_shift_afternoon_checkout_requires_a_separate_evening_time_in(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-19 13:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Late Shift Employee',
            'email' => 'late-employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'work_shift' => 'late',
            'daily_rate' => '1000.00',
            'monthly_salary' => '1000.00',
        ]);
        $kioskId = (string) Str::uuid();
        $timeInToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');
        $timeOutToken = $this->postJson('/api/admin/attendance/qr-challenge', [
            'kioskId' => $kioskId,
            'action' => 'clock_out',
        ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon');

        $this->travelTo(Carbon::parse('2026-11-19 17:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon')
            ->assertJsonPath('entry.afternoonClockOut', '2026-11-19T17:00:00+08:00')
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.activePeriod', null)
            ->assertJsonPath('entry.overtimeMinutes', 0);

        $this->travelTo(Carbon::parse('2026-11-19 17:01:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in')
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.eveningClockIn', '2026-11-19T17:01:00+08:00')
            ->assertJsonPath('entry.activePeriod', 'evening')
            ->assertJsonPath('entry.overtimeMinutes', 0);

        $this->travelTo(Carbon::parse('2026-11-19 22:30:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.eveningClockOut', '2026-11-19T22:30:00+08:00')
            ->assertJsonPath('entry.overtimeMinutes', 30)
            ->assertJsonPath('entry.complete', true);

        $this->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('summary.attendanceDays', 1)
            ->assertJsonPath('days.0.attendanceType', 'full-day')
            ->assertJsonPath('days.0.basePay', '1000.00');
    }

    public function test_evening_time_out_after_five_is_recorded_as_evening_without_evening_in(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-19 13:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Late Shift Employee',
            'email' => 'late-employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'work_shift' => 'late',
        ]);
        $kioskId = (string) Str::uuid();
        $timeInToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');
        $timeOutToken = $this->postJson('/api/admin/attendance/qr-challenge', [
            'kioskId' => $kioskId,
            'action' => 'clock_out',
        ])->assertOk()->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon');

        $this->travelTo(Carbon::parse('2026-11-19 18:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.afternoonClockOut', null)
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.eveningClockOut', '2026-11-19T18:00:00+08:00')
            ->assertJsonPath('entry.workedMinutes', 300);

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-19',
            'afternoon_clock_out' => null,
            'evening_clock_in' => null,
            'evening_clock_out' => '2026-11-19 10:00:00',
        ]);
    }

    public function test_evening_clock_in_after_a_morning_only_session_is_recorded_in_evening(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-17 19:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-17',
            'clock_in' => '2026-11-17 00:00:00',
            'clock_out' => '2026-11-17 04:00:00',
            'morning_clock_in' => '2026-11-17 00:00:00',
            'morning_clock_out' => '2026-11-17 04:00:00',
        ]);
        $kioskId = (string) Str::uuid();
        $timeInToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');
        $timeOutToken = $this->postJson('/api/admin/attendance/qr-challenge', [
            'kioskId' => $kioskId,
            'action' => 'clock_out',
        ])->assertOk()->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.morningClockIn', '2026-11-17T08:00:00+08:00')
            ->assertJsonPath('entry.morningClockOut', '2026-11-17T12:00:00+08:00')
            ->assertJsonPath('entry.afternoonClockIn', null)
            ->assertJsonPath('entry.eveningClockIn', '2026-11-17T19:00:00+08:00');

        $this->travelTo(Carbon::parse('2026-11-17 21:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.afternoonClockIn', null)
            ->assertJsonPath('entry.eveningClockOut', '2026-11-17T21:00:00+08:00');
    }

    public function test_legacy_evening_attendance_is_shown_and_closed_as_evening(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-17 17:06:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-17',
            'clock_in' => '2026-11-17 09:06:00',
            'morning_clock_in' => '2026-11-17 09:06:00',
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-16',
            'clock_in' => '2026-11-16 09:05:00',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance?role=employee')
            ->assertOk()
            ->assertJsonPath('entries.0.morningClockIn', null)
            ->assertJsonPath('entries.0.afternoonClockIn', null)
            ->assertJsonPath('entries.0.eveningClockIn', '2026-11-17T17:06:00+08:00')
            ->assertJsonPath('entries.1.morningClockIn', null)
            ->assertJsonPath('entries.1.eveningClockIn', '2026-11-16T17:05:00+08:00');

        $kioskId = (string) Str::uuid();
        $timeOutToken = $this->postJson('/api/admin/attendance/qr-challenge', [
            'kioskId' => $kioskId,
            'action' => 'clock_out',
        ])->assertOk()->json('token');

        $this->travelTo(Carbon::parse('2026-11-17 21:00:00', 'Asia/Manila'));
        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.eveningClockOut', '2026-11-17T21:00:00+08:00');

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-17',
            'morning_clock_in' => null,
            'evening_clock_in' => '2026-11-17 09:06:00',
            'evening_clock_out' => '2026-11-17 13:00:00',
        ]);
    }

    public function test_legacy_evening_attendance_backfill_populates_the_evening_columns(): void
    {
        config([
            'app.timezone' => 'UTC',
            'app.work_schedule_timezone' => 'Asia/Manila',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $legacyEvening = AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-17',
            'clock_in' => '2026-11-17 09:06:00',
            'clock_out' => '2026-11-17 13:00:00',
        ]);
        $morningAttendance = AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-16',
            'clock_in' => '2026-11-16 00:00:00',
            'clock_out' => '2026-11-16 04:00:00',
            'morning_clock_in' => '2026-11-16 00:00:00',
            'morning_clock_out' => '2026-11-16 04:00:00',
        ]);

        $migration = require database_path('migrations/2026_11_17_095050_backfill_legacy_evening_attendance_columns.php');
        $migration->up();

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $legacyEvening->id,
            'morning_clock_in' => null,
            'morning_clock_out' => null,
            'evening_clock_in' => '2026-11-17 09:06:00',
            'evening_clock_out' => '2026-11-17 13:00:00',
        ]);
        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $morningAttendance->id,
            'evening_clock_in' => null,
            'evening_clock_out' => null,
        ]);
    }

    public function test_first_evening_clock_in_leaves_morning_and_afternoon_empty(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-18 19:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $kioskId = (string) Str::uuid();
        $timeInToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');
        $timeOutToken = $this->postJson('/api/admin/attendance/qr-challenge', [
            'kioskId' => $kioskId,
            'action' => 'clock_out',
        ])->assertOk()->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.morningClockIn', null)
            ->assertJsonPath('entry.morningClockOut', null)
            ->assertJsonPath('entry.afternoonClockIn', null)
            ->assertJsonPath('entry.eveningClockIn', '2026-11-18T19:00:00+08:00');

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-18',
            'evening_clock_in' => '2026-11-18 11:00:00',
            'evening_clock_out' => null,
        ]);

        $this->travelTo(Carbon::parse('2026-11-18 21:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.morningClockOut', null)
            ->assertJsonPath('entry.afternoonClockOut', null)
            ->assertJsonPath('entry.eveningClockOut', '2026-11-18T21:00:00+08:00');
    }

    public function test_admin_manual_attendance_counts_seven_hour_afternoon_sessions_as_full_days(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-11 08:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'daily_rate' => '1000.00',
            'monthly_salary' => '1000.00',
        ]);

        $this->actingAs($admin)
            ->postJson('/api/admin/attendance/manual', [
                'employeeId' => $employee->id,
                'date' => '2026-11-09',
                'morningIn' => '08:00',
                'morningOut' => '12:00',
                'afternoonIn' => '11:00',
                'afternoonOut' => '17:00',
                'eveningIn' => '17:00',
                'eveningOut' => '21:00',
            ])
            ->assertCreated()
            ->assertJsonPath('entry.workedMinutes', 780)
            ->assertJsonPath('entry.eveningClockIn', '2026-11-09T17:00:00+08:00')
            ->assertJsonPath('entry.complete', true);
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-09',
            'morning_clock_in' => '2026-11-09 00:00:00',
            'morning_clock_out' => '2026-11-09 04:00:00',
            'afternoon_clock_in' => '2026-11-09 03:00:00',
            'afternoon_clock_out' => '2026-11-09 09:00:00',
            'evening_clock_in' => '2026-11-09 09:00:00',
            'evening_clock_out' => '2026-11-09 13:00:00',
        ]);

        $this->postJson('/api/admin/attendance/manual', [
            'employeeId' => $employee->id,
            'date' => '2026-11-10',
            'afternoonIn' => '13:00',
            'afternoonOut' => '17:00',
            'eveningIn' => '17:00',
            'eveningOut' => '21:00',
        ])
            ->assertCreated()
            ->assertJsonPath('entry.halfDay', false)
            ->assertJsonPath('entry.complete', true)
            ->assertJsonPath('entry.workedMinutes', 480);
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-10',
            'morning_clock_in' => null,
            'afternoon_clock_in' => '2026-11-10 05:00:00',
            'afternoon_clock_out' => '2026-11-10 09:00:00',
            'evening_clock_out' => '2026-11-10 13:00:00',
        ]);

        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('summary.attendanceDays', 2)
            ->assertJsonPath('summary.grossPay', '1000.00')
            ->assertJsonPath('summary.netSalary', '1000.00')
            ->assertJsonPath('days.1.attendanceType', 'full-day')
            ->assertJsonPath('days.1.basePay', '1000.00');

        $this->actingAs($admin)
            ->getJson('/api/admin/payroll?month=2026-11')
            ->assertOk()
            ->assertJsonPath('summary.attendanceDays', 2)
            ->assertJsonPath('summary.grossPay', '1000.00')
            ->assertJsonPath('employees.0.summary.attendanceDays', 2);

        $this->postJson('/api/admin/attendance/manual', [
            'employeeId' => $employee->id,
            'date' => '2026-11-10',
            'afternoonIn' => '13:00',
            'afternoonOut' => '17:00',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');
        $this->assertDatabaseCount('attendance_sessions', 2);
    }

    public function test_admin_can_record_evening_time_out_without_evening_time_in(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-18 20:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $attendanceId = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/manual', [
                'employeeId' => $employee->id,
                'date' => '2026-11-17',
                'eveningOut' => '21:00',
            ])
            ->assertCreated()
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.eveningClockOut', '2026-11-17T21:00:00+08:00')
            ->assertJsonPath('entry.clockIn', null)
            ->json('entry.id');

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $attendanceId,
            'work_date' => '2026-11-17',
            'clock_in' => '2026-11-17 13:00:00',
            'evening_clock_in' => null,
            'evening_clock_out' => '2026-11-17 13:00:00',
        ]);

        $this->putJson('/api/admin/attendance/'.$attendanceId, [
            'employeeId' => $employee->id,
            'date' => '2026-11-17',
            'eveningOut' => '22:00',
        ])->assertOk()
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.eveningClockOut', '2026-11-17T22:00:00+08:00')
            ->assertJsonPath('entry.clockIn', null);

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $attendanceId,
            'clock_in' => '2026-11-17 14:00:00',
            'evening_clock_in' => null,
            'evening_clock_out' => '2026-11-17 14:00:00',
        ]);
    }

    public function test_morning_worked_minutes_start_at_eight_without_time_order_validation(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-18 20:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $attendanceId = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/manual', [
                'employeeId' => $employee->id,
                'date' => '2026-11-17',
                'morningOut' => '11:00',
            ])
            ->assertCreated()
            ->assertJsonPath('entry.morningClockIn', null)
            ->assertJsonPath('entry.morningClockOut', '2026-11-17T11:00:00+08:00')
            ->assertJsonPath('entry.workedMinutes', 180)
            ->json('entry.id');

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $attendanceId,
            'morning_clock_in' => null,
            'morning_clock_out' => '2026-11-17 03:00:00',
        ]);

        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('days.0.workedMinutes', 180);

        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/'.$attendanceId, [
                'employeeId' => $employee->id,
                'date' => '2026-11-17',
                'morningIn' => '10:00',
                'morningOut' => '09:00',
            ])->assertOk()
            ->assertJsonPath('entry.morningClockIn', '2026-11-17T10:00:00+08:00')
            ->assertJsonPath('entry.morningClockOut', '2026-11-17T09:00:00+08:00')
            ->assertJsonPath('entry.workedMinutes', 60);

        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('days.0.workedMinutes', 60);

        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/'.$attendanceId, [
                'employeeId' => $employee->id,
                'date' => '2026-11-17',
                'morningIn' => '06:00',
                'morningOut' => '12:00',
            ])->assertOk()
            ->assertJsonPath('entry.workedMinutes', 240);
    }

    public function test_admin_can_manually_record_todays_attendance_but_not_future_attendance(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-11 08:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $this->actingAs($admin)->postJson('/api/admin/attendance/manual', [
            'employeeId' => $employee->id,
            'date' => '2026-11-11',
            'morningIn' => '08:00',
        ])->assertCreated()
            ->assertJsonPath('entry.date', '2026-11-11')
            ->assertJsonPath('entry.active', true)
            ->assertJsonPath('message', 'Attendance recorded.');
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-11',
            'morning_clock_in' => '2026-11-11 00:00:00',
            'morning_clock_out' => null,
        ]);

        $this->travelTo(Carbon::parse('2026-11-11 12:00:00', 'Asia/Manila'));
        $this->postJson('/api/admin/attendance/manual', [
            'employeeId' => $employee->id,
            'date' => '2026-11-11',
            'morningOut' => '12:00',
        ])->assertOk()
            ->assertJsonPath('entry.active', false)
            ->assertJsonPath('entry.morningClockOut', '2026-11-11T12:00:00+08:00');

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-11',
            'morning_clock_in' => '2026-11-11 00:00:00',
            'morning_clock_out' => '2026-11-11 04:00:00',
        ]);

        $this->postJson('/api/admin/attendance/manual', [
            'employeeId' => $employee->id,
            'date' => '2026-11-12',
            'morningIn' => '08:00',
            'morningOut' => '12:00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['date']);
        $this->assertDatabaseCount('attendance_sessions', 1);
    }

    public function test_admin_manually_records_late_shift_afternoon_checkout_as_evening_in(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-19 08:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Late Shift Employee',
            'email' => 'late-employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'work_shift' => 'late',
            'daily_rate' => '1000.00',
            'monthly_salary' => '1000.00',
        ]);

        $this->actingAs($admin)->postJson('/api/admin/attendance/manual', [
            'employeeId' => $employee->id,
            'date' => '2026-11-18',
            'afternoonIn' => '13:00',
            'afternoonOut' => '17:00',
            'eveningOut' => '22:00',
        ])->assertCreated()
            ->assertJsonPath('entry.afternoonClockOut', '2026-11-18T17:00:00+08:00')
            ->assertJsonPath('entry.eveningClockIn', '2026-11-18T17:00:00+08:00')
            ->assertJsonPath('entry.eveningClockOut', '2026-11-18T22:00:00+08:00')
            ->assertJsonPath('entry.complete', true);

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-18',
            'afternoon_clock_out' => '2026-11-18 09:00:00',
            'evening_clock_in' => '2026-11-18 09:00:00',
            'evening_clock_out' => '2026-11-18 14:00:00',
        ]);
        $this->actingAs($employee)->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('summary.attendanceDays', 1)
            ->assertJsonPath('days.0.attendanceType', 'full-day');
    }

    public function test_admin_can_edit_attendance_and_change_its_date(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-12 10:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $attendance = AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-10',
            'clock_in' => '2026-11-10 00:00:00',
            'clock_out' => '2026-11-10 04:00:00',
            'morning_clock_in' => '2026-11-10 00:00:00',
            'morning_clock_out' => '2026-11-10 04:00:00',
        ]);

        $this->actingAs($admin)->putJson('/api/admin/attendance/'.$attendance->id, [
            'employeeId' => $employee->id,
            'date' => '2026-11-12',
            'morningIn' => '08:15',
            'morningOut' => '12:05',
            'afternoonIn' => '12:00',
            'afternoonOut' => '17:00',
            'eveningIn' => '17:00',
            'eveningOut' => '21:00',
        ])->assertOk()
            ->assertJsonPath('message', 'Attendance updated.')
            ->assertJsonPath('entry.date', '2026-11-12')
            ->assertJsonPath('entry.morningClockIn', '2026-11-12T08:15:00+08:00')
            ->assertJsonPath('entry.afternoonClockIn', '2026-11-12T12:00:00+08:00')
            ->assertJsonPath('entry.eveningClockIn', '2026-11-12T17:00:00+08:00')
            ->assertJsonPath('entry.eveningClockOut', '2026-11-12T21:00:00+08:00');

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $attendance->id,
            'user_id' => $employee->id,
            'work_date' => '2026-11-12',
            'morning_clock_in' => '2026-11-12 00:15:00',
            'morning_clock_out' => '2026-11-12 04:05:00',
            'afternoon_clock_in' => '2026-11-12 04:00:00',
            'afternoon_clock_out' => '2026-11-12 09:00:00',
            'evening_clock_out' => '2026-11-12 13:00:00',
        ]);

        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/'.$attendance->id, [
                'employeeId' => $employee->id,
                'date' => '2026-11-12',
                'morningIn' => '08:20',
            ])
            ->assertOk()
            ->assertJsonPath('entry.morningClockIn', '2026-11-12T08:20:00+08:00')
            ->assertJsonPath('entry.morningClockOut', '2026-11-12T12:05:00+08:00')
            ->assertJsonPath('entry.afternoonClockIn', '2026-11-12T12:00:00+08:00')
            ->assertJsonPath('entry.eveningClockOut', '2026-11-12T21:00:00+08:00');

        $this->putJson('/api/admin/attendance/'.$attendance->id, [
            'employeeId' => $employee->id,
            'date' => '2026-11-12',
            'morningOut' => null,
        ])
            ->assertOk()
            ->assertJsonPath('entry.morningClockOut', null)
            ->assertJsonPath('entry.morningClockIn', '2026-11-12T08:20:00+08:00')
            ->assertJsonPath('entry.afternoonClockIn', '2026-11-12T12:00:00+08:00')
            ->assertJsonPath('entry.eveningClockOut', '2026-11-12T21:00:00+08:00');
    }

    public function test_admin_can_edit_student_attendance_without_changing_its_role(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-12 10:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);
        $attendance = AttendanceSession::create([
            'user_id' => $student->id,
            'work_date' => '2026-11-10',
            'clock_in' => '2026-11-10 00:00:00',
            'clock_out' => '2026-11-10 04:00:00',
            'morning_clock_in' => '2026-11-10 00:00:00',
            'morning_clock_out' => '2026-11-10 04:00:00',
        ]);

        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/'.$attendance->id, [
                'studentId' => $student->id,
                'date' => '2026-11-10',
                'morningIn' => '08:30',
                'morningOut' => '12:00',
            ])
            ->assertOk()
            ->assertJsonPath('entry.userId', $student->id)
            ->assertJsonPath('entry.morningClockIn', '2026-11-10T08:30:00+08:00')
            ->assertJsonPath('entry.morningClockOut', '2026-11-10T12:00:00+08:00');

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $attendance->id,
            'user_id' => $student->id,
            'work_date' => '2026-11-10',
            'morning_clock_in' => '2026-11-10 00:30:00',
            'morning_clock_out' => '2026-11-10 04:00:00',
        ]);
    }

    public function test_admin_cannot_assign_student_attendance_to_an_employee(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $attendance = AttendanceSession::create([
            'user_id' => $student->id,
            'work_date' => '2026-11-10',
            'clock_in' => '2026-11-10 00:00:00',
            'clock_out' => '2026-11-10 04:00:00',
            'morning_clock_in' => '2026-11-10 00:00:00',
            'morning_clock_out' => '2026-11-10 04:00:00',
        ]);

        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/'.$attendance->id, [
                'employeeId' => $employee->id,
                'date' => '2026-11-10',
                'morningIn' => '08:30',
                'morningOut' => '12:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employeeId');

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $attendance->id,
            'user_id' => $student->id,
            'morning_clock_in' => '2026-11-10 00:00:00',
            'morning_clock_out' => '2026-11-10 04:00:00',
        ]);
    }

    public function test_admin_can_clear_one_time_from_a_past_attendance_record(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-12 10:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'work_shift' => 'late',
        ]);
        $attendance = AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-10',
            'clock_in' => '2026-11-10 00:00:00',
            'clock_out' => '2026-11-10 09:00:00',
            'morning_clock_in' => '2026-11-10 00:00:00',
            'morning_clock_out' => '2026-11-10 04:00:00',
            'afternoon_clock_in' => '2026-11-10 05:00:00',
            'afternoon_clock_out' => '2026-11-10 09:00:00',
        ]);

        $this->actingAs($admin)->putJson('/api/admin/attendance/'.$attendance->id, [
            'employeeId' => $employee->id,
            'date' => '2026-11-10',
            'morningIn' => null,
            'morningOut' => '12:00',
            'afternoonIn' => '13:00',
            'afternoonOut' => '17:00',
        ])->assertOk()
            ->assertJsonPath('entry.morningClockIn', null)
            ->assertJsonPath('entry.morningClockOut', '2026-11-10T12:00:00+08:00')
            ->assertJsonPath('entry.afternoonClockIn', '2026-11-10T13:00:00+08:00')
            ->assertJsonPath('entry.afternoonClockOut', '2026-11-10T17:00:00+08:00');

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $attendance->id,
            'morning_clock_in' => null,
            'morning_clock_out' => '2026-11-10 04:00:00',
            'afternoon_clock_in' => '2026-11-10 05:00:00',
            'afternoon_clock_out' => '2026-11-10 09:00:00',
            'evening_clock_in' => '2026-11-10 09:00:00',
        ]);

        $this->actingAs($admin)->putJson('/api/admin/attendance/'.$attendance->id, [
            'employeeId' => $employee->id,
            'date' => '2026-11-10',
            'morningIn' => null,
            'morningOut' => '12:00',
            'afternoonIn' => '13:00',
            'afternoonOut' => '17:00',
            'eveningIn' => null,
            'eveningOut' => null,
        ])->assertOk()
            ->assertJsonPath('entry.eveningClockIn', null);

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $attendance->id,
            'afternoon_clock_out' => '2026-11-10 09:00:00',
            'evening_clock_in' => null,
        ]);
    }

    public function test_evening_session_can_start_after_an_early_afternoon_checkout_without_overtime_for_afternoon_only_employee(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-16 13:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $kioskId = (string) Str::uuid();
        $timeInToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');
        $timeOutToken = $this->postJson('/api/admin/attendance/qr-challenge', [
            'kioskId' => $kioskId,
            'action' => 'clock_out',
        ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon');
        $this->travelTo(Carbon::parse('2026-11-16 16:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('entry.eveningClockIn', null)
            ->assertJsonPath('entry.complete', true);

        $this->travelTo(Carbon::parse('2026-11-16 18:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $timeInToken])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.eveningClockIn', '2026-11-16T18:00:00+08:00')
            ->assertJsonPath('entry.activePeriod', 'evening')
            ->assertJsonPath('entry.overtimeMinutes', 0)
            ->assertJsonPath('entry.complete', false);

        $this->travelTo(Carbon::parse('2026-11-16 20:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $timeOutToken])
            ->assertOk()
            ->assertJsonPath('entry.eveningClockOut', '2026-11-16T20:00:00+08:00')
            ->assertJsonPath('entry.workedMinutes', 420)
            ->assertJsonPath('entry.overtimeMinutes', 0)
            ->assertJsonPath('entry.complete', true)
            ->assertJsonPath('entry.halfDay', false);
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-16',
            'afternoon_clock_out' => '2026-11-16 08:00:00',
            'evening_clock_in' => '2026-11-16 10:00:00',
            'evening_clock_out' => '2026-11-16 12:00:00',
        ]);

        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('summary.attendanceDays', 1)
            ->assertJsonPath('days.0.attendanceType', 'full-day');
    }

    public function test_evening_overtime_starts_at_a_separate_evening_time_in(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-17 08:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $this->actingAs($admin)->postJson('/api/admin/attendance/manual', [
            'employeeId' => $employee->id,
            'date' => '2026-11-16',
            'morningIn' => '08:00',
            'morningOut' => '12:00',
            'afternoonIn' => '13:00',
            'afternoonOut' => '16:00',
            'eveningIn' => '18:00',
            'eveningOut' => '20:00',
        ])->assertCreated()
            ->assertJsonPath('entry.workedMinutes', 720)
            ->assertJsonPath('entry.overtimeMinutes', 120)
            ->assertJsonPath('entry.complete', true);
    }

    public function test_only_admins_can_edit_attendance_and_duplicate_days_are_rejected(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-12 10:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $attendance = AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-10',
            'clock_in' => '2026-11-10 00:00:00',
            'clock_out' => '2026-11-10 04:00:00',
            'morning_clock_in' => '2026-11-10 00:00:00',
            'morning_clock_out' => '2026-11-10 04:00:00',
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-11',
            'clock_in' => '2026-11-11 00:00:00',
            'clock_out' => '2026-11-11 04:00:00',
            'morning_clock_in' => '2026-11-11 00:00:00',
            'morning_clock_out' => '2026-11-11 04:00:00',
        ]);
        $payload = [
            'employeeId' => $employee->id,
            'date' => '2026-11-11',
            'morningIn' => '08:15',
            'morningOut' => '12:05',
            'afternoonIn' => null,
            'afternoonOut' => null,
        ];

        $this->actingAs($employee)
            ->putJson('/api/admin/attendance/'.$attendance->id, $payload)
            ->assertForbidden();

        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/'.$attendance->id, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date']);

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $attendance->id,
            'work_date' => '2026-11-10',
            'morning_clock_in' => '2026-11-10 00:00:00',
        ]);
    }

    public function test_manual_attendance_rejects_non_admin_and_incomplete_past_entries_but_accepts_early_morning_out(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-11 08:00:00', 'Asia/Manila'));
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $payload = [
            'employeeId' => $employee->id,
            'date' => '2026-11-10',
            'morningIn' => '08:00',
            'morningOut' => '12:00',
        ];

        $this->actingAs($employee)
            ->postJson('/api/admin/attendance/manual', $payload)
            ->assertForbidden();

        $this->actingAs($admin)
            ->postJson('/api/admin/attendance/manual', [
                ...$payload,
                'date' => '2026-11-12',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');

        $this->postJson('/api/admin/attendance/manual', [
            ...$payload,
            'morningOut' => null,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('morningOut');

        $this->postJson('/api/admin/attendance/manual', [
            ...$payload,
            'morningOut' => '07:59',
        ])
            ->assertCreated()
            ->assertJsonPath('entry.workedMinutes', 0)
            ->assertJsonPath('entry.morningClockOut', '2026-11-10T07:59:00+08:00');

        $this->assertDatabaseCount('attendance_sessions', 1);
    }

    public function test_completed_attendance_reports_total_hours_without_overtime(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $employee = User::create([
            'name' => 'Jordan Lee',
            'email' => 'jordan@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-04',
            'clock_in' => '2026-11-04 00:00:00',
            'clock_out' => '2026-11-04 09:00:00',
            'morning_clock_in' => '2026-11-04 00:00:00',
            'morning_clock_out' => '2026-11-04 04:00:00',
            'afternoon_clock_in' => '2026-11-04 05:00:00',
            'afternoon_clock_out' => '2026-11-04 09:00:00',
            'evening_clock_out' => '2026-11-04 09:00:00',
        ]);

        $this->actingAs($employee)
            ->getJson('/api/attendance?scope=history')
            ->assertOk()
            ->assertJsonPath('entries.0.workedMinutes', 540)
            ->assertJsonPath('entries.0.overtimeMinutes', 0)
            ->assertJsonPath('entries.0.complete', true);
    }

    public function test_attendance_and_payroll_count_from_eight_am_to_the_final_out(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-10 12:00:00', 'Asia/Manila'));
        $employee = User::create([
            'name' => 'Jordan Lee',
            'email' => 'jordan@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'daily_rate' => 700,
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-04',
            'clock_in' => '2026-11-03 23:30:00',
            'clock_out' => '2026-11-04 09:30:00',
            'morning_clock_in' => '2026-11-03 23:30:00',
            'morning_clock_out' => '2026-11-04 04:30:00',
            'afternoon_clock_in' => '2026-11-04 04:30:00',
            'afternoon_clock_out' => '2026-11-04 09:30:00',
            'evening_clock_out' => '2026-11-04 09:30:00',
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-05',
            'clock_in' => '2026-11-05 00:30:00',
            'clock_out' => '2026-11-05 09:00:00',
            'morning_clock_in' => '2026-11-05 00:30:00',
            'morning_clock_out' => '2026-11-05 04:00:00',
            'afternoon_clock_in' => '2026-11-05 05:00:00',
            'afternoon_clock_out' => '2026-11-05 09:00:00',
            'evening_clock_out' => '2026-11-05 09:00:00',
        ]);

        $this->actingAs($employee)
            ->getJson('/api/attendance?scope=history')
            ->assertOk()
            ->assertJsonPath('entries.1.workedMinutes', 570)
            ->assertJsonPath('entries.1.overtimeMinutes', 30)
            ->assertJsonPath('entries.0.workedMinutes', 540);

        $this->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('days.0.workedMinutes', 570)
            ->assertJsonPath('days.1.workedMinutes', 540)
            ->assertJsonMissingPath('days.1.shortMinutes')
            ->assertJsonMissingPath('summary.shortHours');
    }

    public function test_recorded_period_outs_count_toward_hours_without_matching_in_times(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-18 08:00:00', 'Asia/Manila'));
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-17',
            'clock_in' => '2026-11-17 10:58:00',
            'clock_out' => '2026-11-17 11:31:00',
            'morning_clock_in' => '2026-11-17 10:58:00',
            'morning_clock_out' => '2026-11-17 04:07:00',
            'afternoon_clock_in' => '2026-11-17 04:07:00',
            'evening_clock_out' => '2026-11-17 11:31:00',
        ]);

        $this->actingAs($employee)
            ->getJson('/api/attendance?scope=history')
            ->assertOk()
            ->assertJsonPath('entries.0.morningClockIn', '2026-11-17T18:58:00+08:00')
            ->assertJsonPath('entries.0.afternoonClockOut', null)
            ->assertJsonPath('entries.0.eveningClockIn', null)
            ->assertJsonPath('entries.0.eveningClockOut', '2026-11-17T19:31:00+08:00')
            ->assertJsonPath('entries.0.workedMinutes', 691)
            ->assertJsonPath('entries.0.overtimeMinutes', 151);

        $this->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('days.0.workedMinutes', 691);
    }

    public function test_admin_can_save_late_times_for_both_attendance_sessions(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance/settings')
            ->assertOk()
            ->assertJsonPath('settings.morningLateTime', '08:06')
            ->assertJsonPath('settings.afternoonLateTime', '13:06');

        $this->actingAs($employee)
            ->putJson('/api/admin/attendance/settings', [
                'morningLateTime' => '08:30',
                'afternoonLateTime' => '13:30',
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/settings', [
                'morningLateTime' => '25:30',
                'afternoonLateTime' => '13:30',
            ])
            ->assertUnprocessable();
        $this->assertDatabaseHas('attendance_settings', [
            'id' => 1,
            'morning_late_time' => '08:06:00',
            'afternoon_late_time' => '13:06:00',
        ]);

        $this->putJson('/api/admin/attendance/settings', [
            'morningLateTime' => '08:30',
            'afternoonLateTime' => '13:30',
        ])
            ->assertOk()
            ->assertJsonPath('settings.morningLateTime', '08:30')
            ->assertJsonPath('settings.afternoonLateTime', '13:30');
        $this->assertDatabaseHas('attendance_settings', [
            'id' => 1,
            'morning_late_time' => '08:30:00',
            'afternoon_late_time' => '13:30:00',
        ]);
    }

    public function test_admin_can_configure_attendance_period_start_times_in_order(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance/settings')
            ->assertOk()
            ->assertJsonPath('settings.morningStartTime', '08:00')
            ->assertJsonPath('settings.afternoonStartTime', '12:00')
            ->assertJsonPath('settings.eveningStartTime', '17:00');

        $this->putJson('/api/admin/attendance/settings', [
            'morningStartTime' => '09:00',
            'afternoonStartTime' => '13:00',
            'eveningStartTime' => '18:30',
            'morningLateTime' => '09:06',
            'afternoonLateTime' => '13:06',
        ])
            ->assertOk()
            ->assertJsonPath('settings.morningStartTime', '09:00')
            ->assertJsonPath('settings.afternoonStartTime', '13:00')
            ->assertJsonPath('settings.eveningStartTime', '18:30');

        $this->assertDatabaseHas('attendance_settings', [
            'id' => 1,
            'morning_start_time' => '09:00:00',
            'afternoon_start_time' => '13:00:00',
            'evening_start_time' => '18:30:00',
        ]);

        $this->putJson('/api/admin/attendance/settings', [
            'morningStartTime' => '13:00',
            'afternoonStartTime' => '12:00',
            'eveningStartTime' => '18:30',
            'morningLateTime' => '09:06',
            'afternoonLateTime' => '13:06',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('afternoonStartTime');

        $this->assertDatabaseHas('attendance_settings', [
            'id' => 1,
            'morning_start_time' => '09:00:00',
            'afternoon_start_time' => '13:00:00',
            'evening_start_time' => '18:30:00',
        ]);
    }

    public function test_shared_qr_uses_configured_period_start_times_and_allows_early_morning_in(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-19 07:30:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $earlyEmployee = User::create([
            'name' => 'Early Employee',
            'email' => 'early@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $afternoonEmployee = User::create([
            'name' => 'Afternoon Employee',
            'email' => 'afternoon@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $eveningEmployee = User::create([
            'name' => 'Evening Employee',
            'email' => 'evening@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $this->actingAs($admin)->putJson('/api/admin/attendance/settings', [
            'morningStartTime' => '09:00',
            'afternoonStartTime' => '13:00',
            'eveningStartTime' => '18:30',
            'morningLateTime' => '09:06',
            'afternoonLateTime' => '13:06',
        ])->assertOk();
        $token = $this->postJson('/api/admin/attendance/qr-challenge', [
            'kioskId' => (string) Str::uuid(),
            'action' => 'auto',
        ])
            ->assertOk()
            ->json('token');

        $this->actingAs($earlyEmployee)
            ->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('period', 'morning')
            ->assertJsonPath('entry.morningClockIn', '2026-11-19T07:30:00+08:00');

        $this->travelTo(Carbon::parse('2026-11-19 12:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('period', 'morning')
            ->assertJsonPath('entry.morningClockOut', '2026-11-19T12:00:00+08:00')
            ->assertJsonPath('entry.workedMinutes', 180);

        $this->travelTo(Carbon::parse('2026-11-19 13:00:00', 'Asia/Manila'));
        $this->actingAs($afternoonEmployee)
            ->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon')
            ->assertJsonPath('entry.afternoonClockIn', '2026-11-19T13:00:00+08:00');

        $this->travelTo(Carbon::parse('2026-11-19 18:30:00', 'Asia/Manila'));
        $this->actingAs($eveningEmployee)
            ->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('period', 'evening')
            ->assertJsonPath('entry.eveningClockIn', '2026-11-19T18:30:00+08:00');

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $earlyEmployee->id,
            'work_date' => '2026-11-19',
            'morning_clock_in' => '2026-11-18 23:30:00',
            'morning_clock_out' => '2026-11-19 04:00:00',
        ]);
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $afternoonEmployee->id,
            'work_date' => '2026-11-19',
            'afternoon_clock_in' => '2026-11-19 05:00:00',
        ]);
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $eveningEmployee->id,
            'work_date' => '2026-11-19',
            'evening_clock_in' => '2026-11-19 10:30:00',
        ]);
    }

    public function test_attendance_uses_the_configured_late_time_for_each_session(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $this->actingAs($admin)->putJson('/api/admin/attendance/settings', [
            'morningLateTime' => '08:15',
            'afternoonLateTime' => '13:15',
        ])->assertOk();
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-06',
            'clock_in' => '2026-11-06 00:14:00',
            'clock_out' => '2026-11-06 09:00:00',
            'morning_clock_in' => '2026-11-06 00:14:00',
            'morning_clock_out' => '2026-11-06 04:00:00',
            'afternoon_clock_in' => '2026-11-06 05:15:00',
            'afternoon_clock_out' => '2026-11-06 09:00:00',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance')
            ->assertOk()
            ->assertJsonPath('entries.0.morningLate', false)
            ->assertJsonPath('entries.0.afternoonLate', true)
            ->assertJsonPath('entries.0.late', false);
    }

    public function test_admin_can_save_pay_rates_and_reject_negative_values(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);

        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/settings', [
                'morningLateTime' => '08:06',
                'afternoonLateTime' => '13:06',
                'dailyRate' => '1000.00',
                'deductionPerMinute' => '2.00',
            ])
            ->assertOk()
            ->assertJsonPath('settings.dailyRate', '1000.00')
            ->assertJsonPath('settings.deductionPerMinute', '2.00')
            ->assertJsonMissingPath('settings.deductionPerHour');
        $this->assertDatabaseHas('attendance_settings', [
            'id' => 1,
            'daily_rate' => '1000.00',
            'deduction_per_minute' => '2.00',
        ]);

        $this->putJson('/api/admin/attendance/settings', [
            'morningLateTime' => '08:06',
            'afternoonLateTime' => '13:06',
            'dailyRate' => '-1.00',
            'deductionPerMinute' => '2.00',
        ])->assertUnprocessable();
        $this->assertDatabaseHas('attendance_settings', [
            'id' => 1,
            'daily_rate' => '1000.00',
        ]);
    }

    public function test_employee_payslip_uses_fixed_monthly_salary_and_subtracts_lateness(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'daily_rate' => '700.00',
            'monthly_salary' => '1400.00',
        ]);
        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/settings', [
                'morningLateTime' => '08:00',
                'afternoonLateTime' => '13:00',
                'dailyRate' => '1000.00',
                'deductionPerMinute' => '2.00',
            ])
            ->assertOk();
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-06',
            'clock_in' => '2026-11-06 00:00:00',
            'clock_out' => '2026-11-06 09:00:00',
            'morning_clock_in' => '2026-11-06 00:00:00',
            'morning_clock_out' => '2026-11-06 04:00:00',
            'afternoon_clock_in' => '2026-11-06 05:00:00',
            'afternoon_clock_out' => '2026-11-06 09:00:00',
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-07',
            'clock_in' => '2026-11-07 00:15:00',
            'clock_out' => '2026-11-07 09:00:00',
            'morning_clock_in' => '2026-11-07 00:15:00',
            'morning_clock_out' => '2026-11-07 04:00:00',
            'afternoon_clock_in' => '2026-11-07 05:00:00',
            'afternoon_clock_out' => '2026-11-07 09:00:00',
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-10-31',
            'clock_in' => '2026-10-31 00:00:00',
            'clock_out' => '2026-10-31 09:00:00',
            'morning_clock_in' => '2026-10-31 00:00:00',
            'morning_clock_out' => '2026-10-31 04:00:00',
            'afternoon_clock_in' => '2026-10-31 05:00:00',
            'afternoon_clock_out' => '2026-10-31 09:00:00',
        ]);

        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('month', '2026-11')
            ->assertJsonPath('summary.attendanceDays', 2)
            ->assertJsonPath('summary.dailyRate', '700.00')
            ->assertJsonPath('summary.monthlySalary', '1400.00')
            ->assertJsonPath('summary.grossEarnings', '1400.00')
            ->assertJsonPath('summary.grossPay', '1370.00')
            ->assertJsonPath('summary.lateMinutes', 15)
            ->assertJsonPath('summary.latenessDeduction', '30.00')
            ->assertJsonPath('summary.totalDeductions', '0.00')
            ->assertJsonPath('summary.totalAllDeductions', '30.00')
            ->assertJsonPath('summary.netSalary', '1370.00')
            ->assertJsonPath('days.1.latenessDeduction', '30.00')
            ->assertJsonPath('days.1.totalDeductions', '30.00')
            ->assertJsonPath('days.1.netPay', '670.00')
            ->assertJsonMissingPath('summary.shortHoursDeduction')
            ->assertJsonMissingPath('days.1.shortHoursDeduction');

        $this->getJson('/api/attendance/salary?month=2026-13')->assertUnprocessable();
        $this->actingAs($admin)->getJson('/api/attendance/salary?month=2026-11')->assertForbidden();

        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
            'course_id' => Course::create(['name' => 'Computer Science'])->id,
        ]);
        $this->actingAs($student)->getJson('/api/attendance/salary?month=2026-11')->assertForbidden();
    }

    public function test_employee_13th_month_estimate_uses_earned_basic_pay_for_the_current_year(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-10 12:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'day_off_weekday' => 7,
            'daily_rate' => '300.00',
            'monthly_salary' => '1200.00',
        ]);
        $employee->forceFill([
            'created_at' => Carbon::parse('2026-11-01 00:00:00', 'Asia/Manila'),
        ])->save();
        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/settings', [
                'morningLateTime' => '08:00',
                'afternoonLateTime' => '13:00',
                'dailyRate' => '300.00',
                'deductionPerMinute' => '2.00',
            ])
            ->assertOk();

        foreach (['2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06', '2026-11-07', '2026-11-09'] as $date) {
            $clockIn = $date === '2026-11-06' ? "{$date} 00:10:00" : "{$date} 00:00:00";
            AttendanceSession::create([
                'user_id' => $employee->id,
                'work_date' => $date,
                'clock_in' => $clockIn,
                'clock_out' => "{$date} 09:00:00",
                'morning_clock_in' => $clockIn,
                'morning_clock_out' => "{$date} 04:00:00",
                'afternoon_clock_in' => "{$date} 05:00:00",
                'afternoon_clock_out' => "{$date} 09:00:00",
            ]);
        }
        MonthlyPayrollItem::create([
            'user_id' => $employee->id,
            'month' => '2026-11',
            'overtime_hours' => '2.00',
            'overtime_pay' => '500.00',
            'holiday_pay' => '100.00',
            'night_differential_pay' => '50.00',
            'sss' => '100.00',
            'philhealth' => '50.00',
            'hdmf' => '20.00',
            'loan' => '30.00',
            'withholding_tax' => '25.00',
            'other_deduction' => '10.00',
        ]);

        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('thirteenthMonth.year', 2026)
            ->assertJsonPath('thirteenthMonth.monthsIncluded', 1)
            ->assertJsonPath('thirteenthMonth.basicPayBasis', '1200.00')
            ->assertJsonPath('thirteenthMonth.estimatedAmount', '100.00');
    }

    public function test_employee_13th_month_estimate_counts_months_from_the_start_month(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-10 12:00:00', 'Asia/Manila'));
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'daily_rate' => '300.00',
            'monthly_salary' => '1200.00',
        ]);
        $employee->forceFill([
            'created_at' => Carbon::parse('2026-06-15 00:00:00', 'Asia/Manila'),
        ])->save();
        foreach (['2026-06-15', '2026-08-15', '2026-11-03'] as $date) {
            AttendanceSession::create([
                'user_id' => $employee->id,
                'work_date' => $date,
                'clock_in' => "{$date} 08:00:00",
                'clock_out' => "{$date} 17:00:00",
            ]);
        }

        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('thirteenthMonth.year', 2026)
            ->assertJsonPath('thirteenthMonth.monthsIncluded', 6)
            ->assertJsonPath('thirteenthMonth.basicPayBasis', '7200.00')
            ->assertJsonPath('thirteenthMonth.estimatedAmount', '600.00');
    }

    public function test_admin_can_view_monthly_payroll_for_all_employees(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $firstEmployee = User::create([
            'name' => 'Alpha Employee',
            'email' => 'alpha@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'day_off_weekday' => 7,
            'daily_rate' => '500.00',
            'monthly_salary' => '3500.00',
            'profile_photo_path' => 'profile-photos/alpha.png',
        ]);
        $secondEmployee = User::create([
            'name' => 'Bravo Employee',
            'email' => 'bravo@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'day_off_weekday' => 6,
            'daily_rate' => '750.00',
            'monthly_salary' => '6000.00',
        ]);
        foreach ([
            [$firstEmployee, '2026-11-03'],
            [$secondEmployee, '2026-11-04'],
        ] as [$employee, $date]) {
            $employee->forceFill([
                'created_at' => Carbon::parse('2026-11-01 00:00:00', 'Asia/Manila'),
            ])->save();
            AttendanceSession::create([
                'user_id' => $employee->id,
                'work_date' => $date,
                'clock_in' => "{$date} 08:00:00",
                'clock_out' => "{$date} 17:00:00",
                'morning_clock_in' => "{$date} 08:00:00",
                'morning_clock_out' => "{$date} 12:00:00",
                'afternoon_clock_in' => "{$date} 13:00:00",
                'afternoon_clock_out' => "{$date} 17:00:00",
            ]);
        }

        $this->actingAs($admin)
            ->getJson('/api/admin/payroll?month=2026-11')
            ->assertOk()
            ->assertJsonPath('month', '2026-11')
            ->assertJsonPath('periodStart', '2026-11-01')
            ->assertJsonPath('periodEnd', '2026-11-30')
            ->assertJsonPath('summary.employeeCount', 2)
            ->assertJsonPath('summary.attendanceDays', 2)
            ->assertJsonPath('summary.absentDays', 10)
            ->assertJsonPath('summary.grossPay', '3250.00')
            ->assertJsonPath('summary.thirteenthMonthYear', 2026)
            ->assertJsonPath('summary.thirteenthMonthTotal', '791.67')
            ->assertJsonPath('summary.totalDeductions', '6250.00')
            ->assertJsonPath('summary.netPayroll', '3250.00')
            ->assertJsonPath('employees.0.name', 'Alpha Employee')
            ->assertJsonPath('employees.0.thirteenthMonth.year', 2026)
            ->assertJsonPath('employees.0.thirteenthMonth.basicPayBasis', '3500.00')
            ->assertJsonPath('employees.0.thirteenthMonth.estimatedAmount', '291.67')
            ->assertJsonPath('employees.0.profilePhotoUrl', route('profile-photos.show', 'alpha.png'))
            ->assertJsonPath('employees.0.summary.dailyRate', '500.00')
            ->assertJsonPath('employees.0.summary.monthlySalary', '3500.00')
            ->assertJsonPath('employees.0.summary.grossEarnings', '3500.00')
            ->assertJsonPath('employees.0.summary.grossPay', '1000.00')
            ->assertJsonPath('employees.0.summary.absentDeduction', '2500.00')
            ->assertJsonPath('employees.0.summary.absentDays', 5)
            ->assertJsonPath('employees.1.name', 'Bravo Employee')
            ->assertJsonPath('employees.1.thirteenthMonth.basicPayBasis', '6000.00')
            ->assertJsonPath('employees.1.thirteenthMonth.estimatedAmount', '500.00')
            ->assertJsonPath('employees.1.profilePhotoUrl', null)
            ->assertJsonPath('employees.1.summary.dailyRate', '750.00')
            ->assertJsonPath('employees.1.summary.monthlySalary', '6000.00')
            ->assertJsonPath('employees.1.summary.grossEarnings', '6000.00')
            ->assertJsonPath('employees.1.summary.grossPay', '2250.00')
            ->assertJsonPath('employees.1.summary.absentDeduction', '3750.00')
            ->assertJsonPath('employees.1.summary.absentDays', 5);

        $this->getJson('/api/admin/payroll?month=2026-13')->assertUnprocessable();

        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);
        $this->actingAs($student)->getJson('/api/admin/payroll?month=2026-11')->assertForbidden();
    }

    public function test_monthly_payroll_items_are_saved_and_used_in_admin_and_employee_payslips(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-10 12:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Jordan Lee',
            'email' => 'jordan@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'position' => 'Office Assistant',
            'daily_rate' => '1000.00',
            'monthly_salary' => '1000.00',
        ]);
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-02',
            'clock_in' => '2026-11-02 00:00:00',
            'clock_out' => '2026-11-02 09:00:00',
            'morning_clock_in' => '2026-11-02 00:00:00',
            'morning_clock_out' => '2026-11-02 04:00:00',
            'afternoon_clock_in' => '2026-11-02 05:00:00',
            'afternoon_clock_out' => '2026-11-02 09:00:00',
        ]);
        $payrollDetails = [
            'month' => '2026-11',
            'overtimeHours' => '2.50',
            'overtimePay' => '500.00',
            'holidayPay' => '100.00',
            'nightDifferentialPay' => '50.00',
            'sss' => '100.00',
            'philhealth' => '50.00',
            'hdmf' => '20.00',
            'loan' => '30.00',
            'withholdingTax' => '25.00',
            'otherDeduction' => '10.00',
        ];

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$employee->id}/payroll-items", $payrollDetails)
            ->assertOk()
            ->assertJsonPath('payrollItem.month', '2026-11');

        $this->assertDatabaseHas('monthly_payroll_items', [
            'user_id' => $employee->id,
            'month' => '2026-11',
            'overtime_hours' => '2.50',
            'sss' => '100.00',
        ]);
        $this->getJson('/api/admin/payroll?month=2026-11')
            ->assertOk()
            ->assertJsonPath('employees.0.position', 'Office Assistant')
            ->assertJsonPath('employees.0.summary.basicPay', '1000.00')
            ->assertJsonPath('employees.0.summary.overtimeHours', '2.50')
            ->assertJsonPath('employees.0.summary.regularHolidayPay', '1000.00')
            ->assertJsonPath('employees.0.summary.grossEarnings', '2650.00')
            ->assertJsonPath('employees.0.summary.totalDeductions', '235.00')
            ->assertJsonPath('employees.0.summary.netSalary', '2415.00')
            ->assertJsonPath('summary.totalDeductions', '235.00')
            ->assertJsonPath('summary.netPayroll', '2415.00');
        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('employeeName', 'Jordan Lee')
            ->assertJsonPath('position', 'Office Assistant')
            ->assertJsonPath('summary.regularHolidayPay', '1000.00')
            ->assertJsonPath('summary.netSalary', '2415.00');

        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);
        $this->actingAs($student)
            ->putJson("/api/admin/employees/{$employee->id}/payroll-items", $payrollDetails)
            ->assertForbidden();

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$employee->id}/payroll-items", [
                ...$payrollDetails,
                'sss' => '-1.00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sss']);
        $this->assertDatabaseHas('monthly_payroll_items', [
            'user_id' => $employee->id,
            'month' => '2026-11',
            'sss' => '100.00',
        ]);
    }

    public function test_employee_salary_counts_absences_from_the_second_through_yesterday(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-12 12:00:00', 'Asia/Manila'));
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'day_off_weekday' => 7,
            'daily_rate' => '100.00',
            'monthly_salary' => '6000.00',
        ]);
        $employee->forceFill([
            'created_at' => Carbon::parse('2026-10-01 00:00:00', 'Asia/Manila'),
        ])->save();
        $this->assertSame('2026-10-01', Carbon::parse($employee->created_at)->setTimezone('Asia/Manila')->toDateString());
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $this->actingAs($admin)->putJson('/api/admin/attendance/settings', [
            'morningLateTime' => '08:06',
            'afternoonLateTime' => '13:06',
            'dailyRate' => '1000.00',
            'deductionPerMinute' => '0.00',
        ])->assertOk();
        foreach (['2026-10-02', '2026-10-03', '2026-11-03'] as $date) {
            AttendanceSession::create([
                'user_id' => $employee->id,
                'work_date' => $date,
                'clock_in' => $date.' 00:00:00',
                'clock_out' => $date.' 09:00:00',
            ]);
        }

        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-10')
            ->assertOk()
            ->assertJsonPath('summary.attendanceDays', 2)
            ->assertJsonPath('summary.monthlySalary', '6000.00')
            ->assertJsonPath('summary.grossEarnings', '6000.00')
            ->assertJsonPath('summary.periodStart', '2026-10-01')
            ->assertJsonPath('summary.periodEnd', '2026-10-31')
            ->assertJsonPath('summary.absentDeduction', '2400.00')
            ->assertJsonPath('summary.grossPay', '3600.00')
            ->assertJsonPath('summary.netSalary', '3600.00')
            ->assertJsonPath('summary.dayOffWeekday', 7)
            ->assertJsonPath('summary.absentDays', 24)
            ->assertJsonPath('summary.absentDates.0', '2026-10-05')
            ->assertJsonPath('summary.absentDates.23', '2026-10-31');

        $this->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('summary.periodStart', '2026-11-01')
            ->assertJsonPath('summary.periodEnd', '2026-11-30')
            ->assertJsonPath('summary.attendanceDays', 1)
            ->assertJsonPath('summary.absentDeduction', '700.00')
            ->assertJsonPath('summary.absentDays', 7)
            ->assertJsonPath('summary.absentDates', [
                '2026-11-04',
                '2026-11-05',
                '2026-11-06',
                '2026-11-07',
                '2026-11-09',
                '2026-11-10',
                '2026-11-11',
            ]);
    }

    public function test_regular_holiday_absences_keep_basic_salary_and_worked_holidays_add_basic_pay(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $absentEmployee = User::create([
            'name' => 'Absent Employee',
            'email' => 'absent@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'day_off_weekday' => 7,
            'daily_rate' => '1000.00',
            'monthly_salary' => '30000.00',
        ]);
        $workedEmployee = User::create([
            'name' => 'Worked Employee',
            'email' => 'worked@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'day_off_weekday' => 1,
            'daily_rate' => '1000.00',
            'monthly_salary' => '30000.00',
        ]);
        foreach ([$absentEmployee, $workedEmployee] as $employee) {
            $employee->forceFill([
                'created_at' => Carbon::parse('2026-11-30 00:00:00', 'Asia/Manila'),
            ])->save();
        }
        $this->actingAs($admin)
            ->putJson('/api/admin/attendance/settings', [
                'morningLateTime' => '08:06',
                'afternoonLateTime' => '13:06',
                'dailyRate' => '1000.00',
                'deductionPerMinute' => '0.00',
            ])
            ->assertOk();
        AttendanceSession::create([
            'user_id' => $workedEmployee->id,
            'work_date' => '2026-11-30',
            'clock_in' => '2026-11-30 00:00:00',
            'clock_out' => '2026-11-30 09:00:00',
            'morning_clock_in' => '2026-11-30 00:00:00',
            'morning_clock_out' => '2026-11-30 04:00:00',
            'afternoon_clock_in' => '2026-11-30 05:00:00',
            'afternoon_clock_out' => '2026-11-30 09:00:00',
        ]);

        $this->getJson('/api/admin/payroll?month=2026-11')
            ->assertOk()
            ->assertJsonPath('employees.0.summary.absentDays', 0)
            ->assertJsonPath('employees.0.summary.absentDeduction', '0.00')
            ->assertJsonPath('employees.0.summary.grossPay', '30000.00')
            ->assertJsonPath('employees.1.days.0.holidayName', 'Bonifacio Day')
            ->assertJsonPath('employees.1.days.0.basePay', '1000.00')
            ->assertJsonPath('employees.1.days.0.regularHolidayPay', '1000.00')
            ->assertJsonPath('employees.1.days.0.netPay', '2000.00')
            ->assertJsonPath('employees.1.summary.regularHolidayPay', '1000.00')
            ->assertJsonPath('employees.1.summary.grossEarnings', '31000.00')
            ->assertJsonPath('employees.1.summary.grossPay', '31000.00')
            ->assertJsonPath('summary.regularHolidayPay', '1000.00')
            ->assertJsonPath('summary.grossPay', '61000.00');

        $this->actingAs($workedEmployee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('summary.regularHolidayPay', '1000.00')
            ->assertJsonPath('days.0.regularHolidayPay', '1000.00')
            ->assertJsonPath('thirteenthMonth.monthsIncluded', 2)
            ->assertJsonPath('thirteenthMonth.basicPayBasis', '60000.00')
            ->assertJsonPath('thirteenthMonth.estimatedAmount', '5000.00');
    }

    public function test_november_2_regular_holiday_attendance_adds_the_holiday_premium(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-03 12:00:00', 'Asia/Manila'));
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'daily_rate' => '1000.00',
            'monthly_salary' => '30000.00',
        ]);
        $employee->forceFill([
            'created_at' => Carbon::parse('2026-10-01 00:00:00', 'Asia/Manila'),
        ])->save();
        AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-02',
            'clock_in' => '2026-11-02 00:00:00',
            'clock_out' => '2026-11-02 09:00:00',
        ]);

        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('summary.regularHolidayPay', '1000.00')
            ->assertJsonPath('days.0.holidayName', "All Souls' Day")
            ->assertJsonPath('days.0.regularHolidayPay', '1000.00')
            ->assertJsonPath('thirteenthMonth.monthsIncluded', 2)
            ->assertJsonPath('thirteenthMonth.basicPayBasis', '60000.00')
            ->assertJsonPath('thirteenthMonth.estimatedAmount', '5000.00');
    }

    public function test_seven_hours_or_more_of_attendance_gets_full_daily_pay(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-07 12:00:00', 'Asia/Manila'));
        $employee = User::create([
            'name' => 'Late Shift Employee',
            'email' => 'late-shift@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'work_shift' => 'late',
            'daily_rate' => '1000.00',
            'monthly_salary' => '30000.00',
        ]);
        $employee->forceFill([
            'created_at' => Carbon::parse('2026-11-01 00:00:00', 'Asia/Manila'),
        ])->save();
        foreach ([
            ['2026-11-05', '07:00:00'],
            ['2026-11-06', '06:59:00'],
        ] as [$date, $clockOut]) {
            AttendanceSession::create([
                'user_id' => $employee->id,
                'work_date' => $date,
                'clock_in' => "{$date} 00:00:00",
                'clock_out' => "{$date} {$clockOut}",
            ]);
        }

        $this->actingAs($employee)
            ->getJson('/api/attendance/salary?month=2026-11')
            ->assertOk()
            ->assertJsonPath('days.0.workedMinutes', 420)
            ->assertJsonPath('days.0.attendanceType', 'full-day')
            ->assertJsonPath('days.0.basePay', '1000.00')
            ->assertJsonPath('days.1.workedMinutes', 419)
            ->assertJsonPath('days.1.attendanceType', 'half-day')
            ->assertJsonPath('days.1.basePay', '500.00');
    }

    public function test_each_day_counts_once_toward_student_and_admin_attendance_totals(): void
    {
        $teacher = Teacher::create(['name' => 'Alex Reyes']);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
            'course_id' => Course::create(['name' => 'Information Technology'])->id,
            'teacher_id' => $teacher->id,
        ]);

        foreach (['2026-11-05', '2026-11-06'] as $date) {
            AttendanceSession::create([
                'user_id' => $student->id,
                'work_date' => $date,
                'clock_in' => "{$date} 08:00:00",
                'morning_clock_in' => "{$date} 08:00:00",
                'morning_clock_out' => "{$date} 12:00:00",
                'afternoon_clock_in' => "{$date} 13:00:00",
                'afternoon_clock_out' => "{$date} 17:00:00",
            ]);
        }

        $this->actingAs($student)
            ->getJson('/api/attendance?scope=history&from=2026-11-06&to=2026-11-06')
            ->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonPath('totalAttendanceDays', 2);

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance?from=2026-11-06&to=2026-11-06')
            ->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonPath('totalAttendanceDays', 1)
            ->assertJsonMissingPath('entries.0.totalAttendanceDays');

        $this->getJson('/api/admin/attendance')
            ->assertOk()
            ->assertJsonCount(2, 'entries')
            ->assertJsonPath('totalAttendanceDays', 2);
    }

    public function test_admin_can_view_student_and_employee_attendance_separately(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-07 08:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee One',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $student = User::create([
            'name' => 'Student One',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);

        foreach ([
            [$employee, '2026-11-07'],
            [$student, '2026-11-07'],
        ] as [$user, $date]) {
            AttendanceSession::create([
                'user_id' => $user->id,
                'work_date' => $date,
                'clock_in' => "{$date} 00:00:00",
                'morning_clock_in' => "{$date} 00:00:00",
            ]);
        }

        $this->actingAs($admin)
            ->getJson('/api/admin/overview')
            ->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonPath('entries.0.name', 'Employee One');

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance?role=employee')
            ->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonPath('entries.0.name', 'Employee One')
            ->assertJsonPath('entries.0.late', false);

        $this->getJson('/api/admin/attendance?role=student')
            ->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonPath('entries.0.name', 'Student One')
            ->assertJsonMissingPath('entries.0.late')
            ->assertJsonMissingPath('entries.0.morningLate')
            ->assertJsonMissingPath('entries.0.afternoonLate');

        $this->getJson('/api/admin/attendance?role=admin')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');
    }

    public function test_admin_attendance_is_paginated_twenty_records_per_page(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee One',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $otherEmployee = User::create([
            'name' => 'Other Employee',
            'email' => 'other@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        foreach (range(1, 21) as $day) {
            $date = sprintf('2026-11-%02d', $day);
            AttendanceSession::create([
                'user_id' => $employee->id,
                'work_date' => $date,
                'clock_in' => "{$date} 00:00:00",
                'morning_clock_in' => "{$date} 00:00:00",
            ]);
        }

        AttendanceSession::create([
            'user_id' => $otherEmployee->id,
            'work_date' => '2026-11-22',
            'clock_in' => '2026-11-22 00:00:00',
            'morning_clock_in' => '2026-11-22 00:00:00',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance?role=employee&page=1')
            ->assertOk()
            ->assertJsonCount(20, 'entries')
            ->assertJsonPath('totalAttendanceDays', 22)
            ->assertJsonPath('pagination.currentPage', 1)
            ->assertJsonPath('pagination.lastPage', 2)
            ->assertJsonPath('pagination.perPage', 20)
            ->assertJsonPath('pagination.total', 22);

        $this->getJson('/api/admin/attendance?role=employee&page=2')
            ->assertOk()
            ->assertJsonCount(2, 'entries')
            ->assertJsonPath('pagination.currentPage', 2);

        $this->getJson('/api/admin/attendance?role=employee&search=Other')
            ->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonPath('entries.0.name', 'Other Employee')
            ->assertJsonPath('pagination.total', 1);

        $this->getJson('/api/admin/attendance?role=employee&perPage=5')
            ->assertOk()
            ->assertJsonCount(5, 'entries')
            ->assertJsonPath('pagination.perPage', 5)
            ->assertJsonPath('pagination.lastPage', 5);

        $this->getJson('/api/admin/attendance?page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('page');

        $this->getJson('/api/admin/attendance?perPage=501')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('perPage');
    }

    public function test_student_can_register_and_scan_time_in_and_time_out_codes(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-18 09:00:00', 'Asia/Manila'));
        $this->postJson('/api/auth/register', [
            'name' => 'Jordan Lee',
            'email' => 'jordan@example.test',
            'password' => 'secure-password-123',
            'role' => 'admin',
        ])->assertCreated()
            ->assertJsonPath('user.role', 'student')
            ->assertCookie(Auth::guard()->getRecallerName());
        $this->assertDatabaseHas('users', [
            'email' => 'jordan@example.test',
        ]);
        $this->assertNotNull(User::query()->where('email', 'jordan@example.test')->value('remember_token'));

        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'jordan@example.test');

        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $course = Course::create(['name' => 'Bachelor of Information Technology']);
        $teacher = Teacher::create(['name' => 'Alex Reyes']);
        $employee = User::query()->where('email', 'jordan@example.test')->firstOrFail();
        $employee->update(['course_id' => $course->id, 'teacher_id' => $teacher->id]);
        Storage::fake('public');
        Storage::disk('public')->put('profile-photos/jordan.png', 'test-image');
        $employee->update(['profile_photo_path' => 'profile-photos/jordan.png']);
        $kioskId = (string) Str::uuid();
        $firstChallenge = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee);
        $this->postJson('/api/attendance/scan-qr', ['token' => $firstChallenge])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in')
            ->assertJsonPath('entry.profilePhotoUrl', route('profile-photos.show', 'jordan.png'))
            ->assertJsonPath('entry.morningClockIn', '2026-11-18T09:00:00+08:00')
            ->assertJsonMissingPath('entry.late')
            ->assertJsonMissingPath('entry.morningLate')
            ->assertJsonMissingPath('entry.afternoonLate');
        $this->postJson('/api/attendance/scan-qr', ['token' => $firstChallenge])
            ->assertUnprocessable();

        $secondChallenge = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_out',
            ])
            ->assertOk()
            ->json('token');
        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $secondChallenge])
            ->assertOk()
            ->assertJsonPath('action', 'clock_out');

        $this->getJson('/api/attendance?scope=today')
            ->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonPath('entries.0.email', 'jordan@example.test')
            ->assertJsonPath('entries.0.profilePhotoUrl', route('profile-photos.show', 'jordan.png'))
            ->assertJsonMissingPath('entries.0.late');
    }

    public function test_only_admins_can_access_team_attendance(): void
    {
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);

        $this->actingAs($employee)->getJson('/api/admin/overview')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/admin/overview')
            ->assertOk()
            ->assertJsonPath('employeeCount', 1);
    }

    public function test_attendance_can_be_filtered_by_inclusive_date_range(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $otherEmployee = User::create([
            'name' => 'Other Employee',
            'email' => 'other@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        foreach ([
            [$employee, '2026-11-01'],
            [$employee, '2026-11-02'],
            [$employee, '2026-11-03'],
            [$otherEmployee, '2026-11-02'],
        ] as [$user, $date]) {
            AttendanceSession::create([
                'user_id' => $user->id,
                'work_date' => $date,
                'clock_in' => "{$date} 08:00:00",
            ]);
        }

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance?from=2026-11-02&to=2026-11-02')
            ->assertOk()
            ->assertJsonCount(2, 'entries')
            ->assertJsonPath('entries.0.date', '2026-11-02')
            ->assertJsonPath('entries.1.date', '2026-11-02');

        $this->actingAs($employee)
            ->getJson('/api/attendance?scope=history&from=2026-11-02&to=2026-11-03')
            ->assertOk()
            ->assertJsonCount(2, 'entries')
            ->assertJsonPath('entries.0.date', '2026-11-03')
            ->assertJsonPath('entries.1.date', '2026-11-02');

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance?from=2026-11-03&to=2026-11-02')
            ->assertUnprocessable();
    }

    public function test_student_registration_cannot_assign_employee_or_admin_role_and_rejects_duplicate_email(): void
    {
        User::create([
            'name' => 'Existing',
            'email' => 'existing@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);

        $this->postJson('/api/auth/register', [
            'name' => 'New Account',
            'email' => 'existing@example.test',
            'password' => 'secure-password-123',
            'role' => 'admin',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_registration_rate_limit_does_not_block_different_emails_on_shared_ip(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->postJson('/api/auth/register', [
                'name' => '',
                'email' => $attempt % 2 === 0 ? 'first@example.test' : 'FIRST@example.test',
                'password' => 'short',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/auth/register', [
            'name' => 'First Account',
            'email' => 'first@example.test',
            'password' => 'secure-password-123',
        ])->assertTooManyRequests();

        $this->postJson('/api/auth/register', [
            'name' => 'Second Account',
            'email' => 'second@example.test',
            'password' => 'secure-password-123',
        ])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'second@example.test']);
    }

    public function test_only_admins_can_create_employee_accounts(): void
    {
        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $payload = [
            'name' => 'Morgan Employee',
            'email' => 'morgan@example.test',
            'position' => 'Office Assistant',
            'password' => 'initial-password',
            'dayOffWeekday' => 7,
            'dailyRate' => '1250.00',
            'monthlySalary' => '25000.00',
        ];

        $this->actingAs($student)->postJson('/api/admin/employees', $payload)->assertForbidden();

        $this->actingAs($admin)->postJson('/api/admin/employees', $payload)
            ->assertCreated()
            ->assertJsonPath('employee.role', 'employee')
            ->assertJsonPath('employee.email', 'morgan@example.test')
            ->assertJsonPath('employee.position', 'Office Assistant')
            ->assertJsonPath('employee.dayOffWeekday', 7)
            ->assertJsonPath('employee.dailyRate', '1250.00')
            ->assertJsonPath('employee.monthlySalary', '25000.00');
        $this->assertDatabaseHas('users', [
            'email' => 'morgan@example.test',
            'role' => 'employee',
            'position' => 'Office Assistant',
            'day_off_weekday' => 7,
            'daily_rate' => '1250.00',
            'monthly_salary' => '25000.00',
        ]);
    }

    public function test_admin_can_update_an_employee_daily_rate(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
            'daily_rate' => '800.00',
        ]);
        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$employee->id}/payroll", ['dailyRate' => '1350.50'])
            ->assertOk()
            ->assertJsonPath('employee.dailyRate', '1350.50');
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'daily_rate' => '1350.50']);

        $this->putJson("/api/admin/employees/{$employee->id}/payroll", ['position' => 'Office Assistant'])
            ->assertOk()
            ->assertJsonPath('employee.position', 'Office Assistant');
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'position' => 'Office Assistant']);

        $this->putJson("/api/admin/employees/{$employee->id}/payroll", ['dailyRate' => '-1.00'])
            ->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'daily_rate' => '1350.50']);

        $this->putJson("/api/admin/employees/{$employee->id}/payroll", ['monthlySalary' => '25000.00'])
            ->assertOk()
            ->assertJsonPath('employee.monthlySalary', '25000.00');
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'monthly_salary' => '25000.00']);

        $this->putJson("/api/admin/employees/{$employee->id}/payroll", ['monthlySalary' => '-1.00'])
            ->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'monthly_salary' => '25000.00']);

        $this->actingAs($student)
            ->putJson("/api/admin/employees/{$employee->id}/payroll", ['dailyRate' => '900.00'])
            ->assertForbidden();
    }

    public function test_admin_can_update_an_employee_weekly_day_off(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$employee->id}/schedule", ['dayOffWeekday' => 5])
            ->assertOk()
            ->assertJsonPath('employee.dayOffWeekday', 5);
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'day_off_weekday' => 5]);

        $this->putJson("/api/admin/employees/{$employee->id}/schedule", ['dayOffWeekday' => 8])
            ->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'day_off_weekday' => 5]);

        $this->actingAs($employee)
            ->putJson("/api/admin/employees/{$employee->id}/schedule", ['dayOffWeekday' => 3])
            ->assertForbidden();
    }

    public function test_student_must_choose_an_admin_created_course_before_attendance(): void
    {
        $student = User::create([
            'name' => 'Jordan Lee',
            'email' => 'jordan@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);

        $this->actingAs($student)->getJson('/api/attendance?scope=today')->assertUnprocessable();
        $this->getJson('/api/courses')->assertOk()->assertJsonCount(0, 'courses');

        $this->actingAs($admin)->postJson('/api/admin/courses', [
            'name' => 'Bachelor of Information Technology',
        ])->assertCreated();
        $course = Course::query()->firstOrFail();
        $this->postJson('/api/admin/teachers', ['name' => 'Alex Reyes'])->assertCreated();
        $teacher = Teacher::query()->firstOrFail();
        Storage::fake('public');

        $profileResponse = $this->actingAs($student)->post('/api/profile', [
            'courseId' => (string) $course->id,
            'teacherId' => (string) $teacher->id,
            'photo' => UploadedFile::fake()->createWithContent(
                'profile.png',
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=')
            ),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('user.courseId', $course->id)
            ->assertJsonPath('user.courseName', 'Bachelor of Information Technology')
            ->assertJsonPath('user.teacherId', $teacher->id)
            ->assertJsonPath('user.teacherName', 'Alex Reyes');

        $student->refresh();
        Storage::disk('public')->assertExists($student->profile_photo_path);
        $photoUrl = $profileResponse->json('user.profilePhotoUrl');
        $this->get(parse_url($photoUrl, PHP_URL_PATH))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        $this->get('/profile-photos/not-an-image.txt')->assertNotFound();
        $this->getJson('/api/attendance?scope=today')->assertOk();
    }

    public function test_student_must_select_a_teacher_before_attendance(): void
    {
        $course = Course::create(['name' => 'Computer Science']);
        $student = User::create([
            'name' => 'Jordan Lee',
            'email' => 'jordan@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
            'course_id' => $course->id,
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);

        $this->actingAs($student)->getJson('/api/attendance?scope=today')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['profile']);
        $this->getJson('/api/teachers')->assertOk()->assertJsonCount(0, 'teachers');
        $this->postJson('/api/profile', ['courseId' => $course->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['teacherId']);
        $this->postJson('/api/profile', [
            'courseId' => $course->id,
            'teacherId' => 99999,
        ])->assertUnprocessable()->assertJsonValidationErrors(['teacherId']);

        $teacher = $this->actingAs($admin)->postJson('/api/admin/teachers', [
            'name' => 'Alex Reyes',
        ])->assertCreated()->json('teacher');

        $this->actingAs($student)->postJson('/api/profile', [
            'courseId' => $course->id,
            'teacherId' => $teacher['id'],
        ])->assertOk()
            ->assertJsonPath('user.teacherName', 'Alex Reyes');
        $this->assertDatabaseHas('users', [
            'id' => $student->id,
            'teacher_id' => $teacher['id'],
        ]);
        $this->getJson('/api/attendance?scope=today')->assertOk();
    }

    public function test_admin_can_filter_students_by_teacher_and_non_admin_cannot_manage_teachers(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $firstTeacher = $this->actingAs($admin)->postJson('/api/admin/teachers', [
            'name' => 'Alex Reyes',
        ])->assertCreated()->json('teacher');
        $secondTeacher = $this->postJson('/api/admin/teachers', [
            'name' => 'Jamie Cruz',
        ])->assertCreated()->json('teacher');
        $course = Course::create(['name' => 'Computer Science']);
        $firstStudent = User::create([
            'name' => 'Jordan Lee',
            'email' => 'jordan@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
            'course_id' => $course->id,
            'teacher_id' => $firstTeacher['id'],
        ]);
        User::create([
            'name' => 'Taylor Park',
            'email' => 'taylor@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
            'course_id' => $course->id,
            'teacher_id' => $secondTeacher['id'],
        ]);

        $this->getJson('/api/admin/students')
            ->assertOk()
            ->assertJsonCount(2, 'students')
            ->assertJsonPath('students.0.teacherName', 'Alex Reyes');
        $this->getJson('/api/admin/students?teacherId='.$firstTeacher['id'])
            ->assertOk()
            ->assertJsonCount(1, 'students')
            ->assertJsonPath('students.0.id', $firstStudent->id)
            ->assertJsonPath('students.0.teacherName', 'Alex Reyes');
        $this->getJson('/api/admin/students?teacherId=99999')->assertUnprocessable();

        $this->deleteJson('/api/admin/teachers/'.$firstTeacher['id'])
            ->assertOk();
        $this->assertDatabaseHas('users', ['id' => $firstStudent->id, 'teacher_id' => null]);

        $this->actingAs($employee)->postJson('/api/admin/teachers', ['name' => 'Morgan Lee'])
            ->assertForbidden();
        $this->getJson('/api/admin/students')->assertForbidden();
    }

    public function test_employee_can_set_a_position_and_change_password_from_profile(): void
    {
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('old-password'),
            'role' => 'employee',
        ]);

        $this->actingAs($employee)->getJson('/api/attendance?scope=today')->assertOk();
        $this->postJson('/api/profile', [
            'position' => 'Office Assistant',
            'workShift' => 'late',
        ])
            ->assertOk()
            ->assertJsonPath('user.position', 'Office Assistant')
            ->assertJsonPath('user.workShift', 'late');
        $this->putJson('/api/profile/password', [
            'currentPassword' => 'wrong-password',
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertUnprocessable();
        $this->putJson('/api/profile/password', [
            'currentPassword' => 'old-password',
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertOk();
        $this->postJson('/api/auth/login', [
            'email' => $employee->email,
            'password' => 'new-secure-password',
        ])->assertOk();
    }

    public function test_employee_profile_shows_the_company_start_date(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $employee->forceFill([
            'created_at' => Carbon::parse('2026-03-15 00:00:00', 'Asia/Manila'),
        ])->save();

        $this->actingAs($employee)
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('user.employmentStartDate', '2026-03-15');
    }

    public function test_only_admins_can_manage_courses_and_duplicate_names_are_rejected(): void
    {
        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);

        $this->actingAs($student)->postJson('/api/admin/courses', ['name' => 'Computer Science'])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/admin/courses', ['name' => 'Computer Science'])->assertCreated();
        $this->postJson('/api/admin/courses', ['name' => 'Computer Science'])->assertUnprocessable();
        $this->deleteJson('/api/admin/courses/'.Course::query()->value('id'))->assertOk();
        $this->getJson('/api/courses')->assertOk()->assertJsonCount(0, 'courses');
    }

    public function test_user_can_request_a_password_reset_and_reset_with_the_email_token(): void
    {
        Notification::fake();
        $user = User::create([
            'name' => 'Jordan Lee',
            'email' => 'jordan@example.test',
            'password' => Hash::make('old-password'),
            'role' => 'student',
        ]);

        $this->postJson('/api/auth/password/email', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', 'If an account exists for that email, a password reset link has been sent.');
        Notification::assertSentTo($user, ResetPassword::class);
        $notification = Notification::sent($user, ResetPassword::class)->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('reset_token='.$notification->token, $notification->toMail($user)->actionUrl);
        $this->assertStringContainsString('email=jordan%40example.test', $notification->toMail($user)->actionUrl);

        $this->postJson('/api/auth/password/reset', [
            'email' => $user->email,
            'token' => $notification->token,
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertOk();

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'old-password',
        ])->assertUnauthorized();
        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'new-secure-password',
        ])->assertOk();
    }

    public function test_password_reset_request_does_not_disclose_unknown_emails(): void
    {
        $message = 'If an account exists for that email, a password reset link has been sent.';

        $this->postJson('/api/auth/password/email', ['email' => 'unknown@example.test'])
            ->assertOk()
            ->assertJsonPath('message', $message);
    }

    public function test_password_reset_request_reports_the_per_account_cooldown(): void
    {
        Notification::fake();
        $user = User::create([
            'name' => 'Jordan Lee',
            'email' => 'jordan@example.test',
            'password' => Hash::make('old-password'),
            'role' => 'student',
        ]);

        $this->postJson('/api/auth/password/email', ['email' => $user->email])->assertOk();
        $this->postJson('/api/auth/password/email', ['email' => $user->email])
            ->assertTooManyRequests()
            ->assertJsonPath('message', 'A reset link was requested recently. Please wait one minute before requesting another.');
    }

    public function test_user_can_sign_in_and_sign_out(): void
    {
        $user = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'employee@example.test',
            'password' => 'secure-password',
        ])->assertOk()
            ->assertJsonPath('user.role', 'employee')
            ->assertJsonStructure(['csrfToken'])
            ->assertCookie(Auth::guard()->getRecallerName());
        $this->assertNotNull($user->fresh()->remember_token);

        $this->postJson('/api/auth/logout')->assertOk();
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_employee_scans_time_in_and_time_out_codes_once_per_code(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-11 08:00:00', 'Asia/Manila'));
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);

        $this->actingAs($employee)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => (string) Str::uuid(),
                'action' => 'clock_in',
            ])
            ->assertForbidden();

        $kioskId = (string) Str::uuid();
        $firstChallenge = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in')
            ->assertJsonStructure(['token'])
            ->json('token');

        $this->assertDatabaseHas('attendance_qr_challenges', [
            'token_hash' => hash('sha256', $firstChallenge),
            'expires_at' => null,
            'action' => 'clock_in',
        ]);

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $firstChallenge])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in')
            ->assertJsonPath('period', 'morning');
        $this->postJson('/api/attendance/scan-qr', ['token' => $firstChallenge])
            ->assertUnprocessable();

        $secondChallenge = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_out',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $secondChallenge])
            ->assertOk()
            ->assertJsonPath('action', 'clock_out')
            ->assertJsonPath('period', 'morning');

        $this->postJson('/api/attendance/scan-qr', ['token' => $secondChallenge])
            ->assertUnprocessable();

        $this->travelTo(Carbon::parse('2026-11-11 13:00:00', 'Asia/Manila'));
        $this->postJson('/api/attendance/scan-qr', ['token' => $firstChallenge])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon');
        $this->postJson('/api/attendance/scan-qr', ['token' => $secondChallenge])
            ->assertOk()
            ->assertJsonPath('period', 'afternoon');

        $this->assertDatabaseCount('attendance_sessions', 1);
        $this->assertDatabaseCount('attendance_qr_scans', 4);
        $this->assertDatabaseHas('attendance_qr_scans', [
            'user_id' => $employee->id,
            'action' => 'morning_in',
        ]);
        $this->assertDatabaseHas('attendance_qr_scans', [
            'user_id' => $employee->id,
            'action' => 'morning_out',
        ]);
        $this->assertDatabaseHas('attendance_qr_scans', [
            'user_id' => $employee->id,
            'action' => 'afternoon_in',
        ]);
        $this->assertDatabaseHas('attendance_qr_scans', [
            'user_id' => $employee->id,
            'action' => 'afternoon_out',
        ]);

        $this->actingAs($admin)
            ->postJson('/api/admin/attendance/close-kiosk', ['kioskId' => $kioskId])
            ->assertOk();
        $otherEmployee = User::create([
            'name' => 'Other Employee',
            'email' => 'other-employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $this->actingAs($otherEmployee)
            ->postJson('/api/attendance/scan-qr', ['token' => $firstChallenge])
            ->assertUnprocessable();
        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $secondChallenge])
            ->assertUnprocessable();
    }

    public function test_expired_or_invalid_workplace_qr_codes_are_rejected(): void
    {
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $token = Str::random(64);
        AttendanceQrChallenge::create([
            'kiosk_id' => (string) Str::uuid(),
            'created_by_user_id' => $employee->id,
            'token_hash' => hash('sha256', $token),
            'action' => 'clock_in',
            'expires_at' => now()->subSecond(),
        ]);

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertUnprocessable();

        $this->postJson('/api/attendance/scan-qr', ['token' => 'invalid'])
            ->assertUnprocessable();

        $this->assertDatabaseCount('attendance_sessions', 0);
    }

    public function test_one_shared_workplace_code_can_be_used_once_by_each_employee(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $firstEmployee = User::create([
            'name' => 'First Employee',
            'email' => 'first@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $secondEmployee = User::create([
            'name' => 'Second Employee',
            'email' => 'second@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $kioskId = (string) Str::uuid();

        $token = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($firstEmployee)
            ->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in');

        $this->actingAs($secondEmployee)
            ->postJson('/api/attendance/scan-qr', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in');

        $this->assertDatabaseCount('attendance_sessions', 2);
        $this->assertDatabaseCount('attendance_qr_scans', 2);
    }

    public function test_time_out_qr_records_the_current_period_when_time_in_is_missing(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);

        $cases = [
            [
                'period' => 'morning',
                'localTime' => '09:00:00',
                'utcTime' => '01:00:00',
                'existingEntry' => [],
            ],
            [
                'period' => 'afternoon',
                'localTime' => '13:00:00',
                'utcTime' => '05:00:00',
                'existingEntry' => [
                    'clock_in' => '2026-11-18 00:00:00',
                    'clock_out' => '2026-11-18 04:00:00',
                    'morning_clock_in' => '2026-11-18 00:00:00',
                    'morning_clock_out' => '2026-11-18 04:00:00',
                ],
            ],
            [
                'period' => 'evening',
                'localTime' => '20:00:00',
                'utcTime' => '12:00:00',
                'existingEntry' => [
                    'clock_in' => '2026-11-18 05:00:00',
                    'clock_out' => '2026-11-18 09:00:00',
                    'afternoon_clock_in' => '2026-11-18 05:00:00',
                    'afternoon_clock_out' => '2026-11-18 09:00:00',
                ],
            ],
        ];

        foreach ($cases as $case) {
            $this->travelTo(Carbon::parse("2026-11-18 {$case['localTime']}", 'Asia/Manila'));
            $employee = User::create([
                'name' => ucfirst($case['period']).' Employee',
                'email' => "{$case['period']}@example.test",
                'password' => Hash::make('secure-password'),
                'role' => 'employee',
            ]);

            if ($case['existingEntry']) {
                AttendanceSession::create([
                    'user_id' => $employee->id,
                    'work_date' => '2026-11-18',
                    ...$case['existingEntry'],
                ]);
            }

            $token = $this->actingAs($admin)
                ->postJson('/api/admin/attendance/qr-challenge', [
                    'kioskId' => (string) Str::uuid(),
                    'action' => 'clock_out',
                ])
                ->assertOk()
                ->json('token');

            $response = $this->actingAs($employee)
                ->postJson('/api/attendance/scan-qr', ['token' => $token])
                ->assertOk()
                ->assertJsonPath('period', $case['period'])
                ->assertJsonPath("entry.{$case['period']}ClockIn", null)
                ->assertJsonPath(
                    "entry.{$case['period']}ClockOut",
                    "2026-11-18T{$case['localTime']}+08:00",
                );

            if ($case['period'] === 'morning') {
                $response->assertJsonPath('entry.clockIn', null);
            }

            $this->assertDatabaseHas('attendance_sessions', [
                'user_id' => $employee->id,
                'work_date' => '2026-11-18',
                "{$case['period']}_clock_in" => null,
                "{$case['period']}_clock_out" => "2026-11-18 {$case['utcTime']}",
            ]);
        }

        $this->assertDatabaseCount('attendance_sessions', 3);
        $this->assertDatabaseCount('attendance_qr_scans', 3);
    }

    public function test_time_out_qr_does_not_replace_an_existing_period_time_out(): void
    {
        config(['app.work_schedule_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-11-18 09:00:00', 'Asia/Manila'));
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $firstToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => (string) Str::uuid(),
                'action' => 'clock_out',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $firstToken])
            ->assertOk()
            ->assertJsonPath('entry.morningClockOut', '2026-11-18T09:00:00+08:00');

        $this->travelTo(Carbon::parse('2026-11-18 09:15:00', 'Asia/Manila'));
        $replacementToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => (string) Str::uuid(),
                'action' => 'clock_out',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $replacementToken])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token')
            ->assertJsonPath('errors.token.0', 'The morning time-out has already been recorded.');

        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $employee->id,
            'work_date' => '2026-11-18',
            'morning_clock_out' => '2026-11-18 01:00:00',
        ]);
        $this->assertDatabaseCount('attendance_qr_scans', 1);
    }

    public function test_generating_a_replacement_code_revokes_the_previous_code_for_that_action(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $kioskId = (string) Str::uuid();

        $oldToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');

        $newToken = $this->actingAs($admin)
            ->postJson('/api/admin/attendance/qr-challenge', [
                'kioskId' => $kioskId,
                'action' => 'clock_in',
            ])
            ->assertOk()
            ->json('token');

        $this->actingAs($employee)
            ->postJson('/api/attendance/scan-qr', ['token' => $oldToken])
            ->assertUnprocessable();

        $this->postJson('/api/attendance/scan-qr', ['token' => $newToken])
            ->assertOk()
            ->assertJsonPath('action', 'clock_in');
    }

    public function test_admin_can_poll_student_and_employee_scans_from_their_current_kiosk_only(): void
    {
        $admin = User::create([
            'name' => 'Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $otherAdmin = User::create([
            'name' => 'Other Administrator',
            'email' => 'other-admin@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'admin',
        ]);
        $student = User::create([
            'name' => 'Student One',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
            'profile_photo_path' => 'profile-photos/student.png',
        ]);
        $employee = User::create([
            'name' => 'Employee One',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);
        $otherStudent = User::create([
            'name' => 'Other Student',
            'email' => 'other-student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);
        $kioskId = (string) Str::uuid();
        $challenge = AttendanceQrChallenge::create([
            'kiosk_id' => $kioskId,
            'created_by_user_id' => $admin->id,
            'token_hash' => hash('sha256', Str::random(64)),
            'action' => 'clock_in',
            'expires_at' => null,
        ]);
        $otherChallenge = AttendanceQrChallenge::create([
            'kiosk_id' => (string) Str::uuid(),
            'created_by_user_id' => $otherAdmin->id,
            'token_hash' => hash('sha256', Str::random(64)),
            'action' => 'clock_in',
            'expires_at' => null,
        ]);
        $employeeSession = AttendanceSession::create([
            'user_id' => $employee->id,
            'work_date' => '2026-11-18',
            'clock_in' => '2026-11-18 00:01:00',
        ]);
        $studentSession = AttendanceSession::create([
            'user_id' => $student->id,
            'work_date' => '2026-11-18',
            'clock_in' => '2026-11-18 00:02:00',
        ]);
        $otherStudentSession = AttendanceSession::create([
            'user_id' => $otherStudent->id,
            'work_date' => '2026-11-18',
            'clock_in' => '2026-11-18 00:03:00',
        ]);
        $studentScan = AttendanceQrScan::create([
            'attendance_qr_challenge_id' => $challenge->id,
            'user_id' => $student->id,
            'attendance_session_id' => $studentSession->id,
            'action' => 'morning_in',
            'scanned_at' => '2026-11-18 00:01:00',
            'work_date' => '2026-11-18',
        ]);
        $employeeScan = AttendanceQrScan::create([
            'attendance_qr_challenge_id' => $challenge->id,
            'user_id' => $employee->id,
            'attendance_session_id' => $employeeSession->id,
            'action' => 'morning_in',
            'scanned_at' => '2026-11-18 00:02:00',
            'work_date' => '2026-11-18',
        ]);
        AttendanceQrScan::create([
            'attendance_qr_challenge_id' => $otherChallenge->id,
            'user_id' => $otherStudent->id,
            'attendance_session_id' => $otherStudentSession->id,
            'action' => 'morning_in',
            'scanned_at' => '2026-11-18 00:03:00',
            'work_date' => '2026-11-18',
        ]);

        $this->actingAs($admin)
            ->getJson("/api/admin/attendance/kiosk-scans?kioskId={$kioskId}&after=0")
            ->assertOk()
            ->assertJsonCount(2, 'scans')
            ->assertJsonPath('scans.0.id', $studentScan->id)
            ->assertJsonPath('scans.0.name', 'Student One')
            ->assertJsonPath('scans.0.role', 'student')
            ->assertJsonPath('scans.0.profilePhotoUrl', route('profile-photos.show', ['filename' => 'student.png']))
            ->assertJsonPath('scans.0.action', 'morning_in')
            ->assertJsonPath('scans.1.id', $employeeScan->id)
            ->assertJsonPath('scans.1.name', 'Employee One')
            ->assertJsonPath('scans.1.role', 'employee')
            ->assertJsonPath('nextCursor', $employeeScan->id);
    }

    public function test_unauthenticated_user_cannot_poll_kiosk_scans(): void
    {
        $this->getJson('/api/admin/attendance/kiosk-scans?kioskId='.Str::uuid())
            ->assertUnauthorized();
    }

    public function test_employee_cannot_poll_kiosk_scans(): void
    {
        $employee = User::create([
            'name' => 'Employee',
            'email' => 'employee@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'employee',
        ]);

        $this->actingAs($employee)
            ->getJson('/api/admin/attendance/kiosk-scans?kioskId='.Str::uuid())
            ->assertForbidden();
    }

    public function test_student_cannot_poll_kiosk_scans(): void
    {
        $student = User::create([
            'name' => 'Student',
            'email' => 'student@example.test',
            'password' => Hash::make('secure-password'),
            'role' => 'student',
        ]);

        $this->actingAs($student)
            ->getJson('/api/admin/attendance/kiosk-scans?kioskId='.Str::uuid())
            ->assertForbidden();
    }
}
