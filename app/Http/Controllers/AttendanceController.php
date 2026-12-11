<?php

namespace App\Http\Controllers;

use App\Models\AttendanceQrChallenge;
use App\Models\AttendanceQrScan;
use App\Models\AttendanceSession;
use App\Models\AttendanceSetting;
use App\Models\Course;
use App\Models\MonthlyPayrollItem;
use App\Models\Teacher;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AttendanceController extends Controller
{
    private const FULL_DAY_ATTENDANCE_MINUTES = 420;

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:254', Rule::unique('users', 'email')],
            'password' => [
                'required',
                'string',
                'min:8',
                'max:72',
                fn (string $attribute, mixed $value, \Closure $fail) => strlen($value) > 72
                    ? $fail('The password may not exceed 72 UTF-8 bytes.')
                    : null,
            ],
        ]);

        $user = User::create([
            'name' => trim($validated['name']),
            'email' => mb_strtolower(trim($validated['email'])),
            'password' => Hash::make($validated['password']),
            'role' => 'student',
        ]);

        Auth::login($user, true);
        $request->session()->regenerate();
        $request->session()->regenerateToken();

        return response()->json([
            'user' => $this->userData($user),
            'csrfToken' => csrf_token(),
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => [
                'required',
                'string',
                'max:72',
                fn (string $attribute, mixed $value, \Closure $fail) => strlen($value) > 72
                    ? $fail('The password may not exceed 72 UTF-8 bytes.')
                    : null,
            ],
        ]);

        if (! Auth::attempt([
            'email' => mb_strtolower(trim($validated['email'])),
            'password' => $validated['password'],
        ], true)) {
            return response()->json(['error' => 'Email or password is incorrect.'], 401);
        }

        $request->session()->regenerate();
        $request->session()->regenerateToken();

        return response()->json([
            'user' => $this->userData($request->user()),
            'csrfToken' => csrf_token(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->userData($request->user())]);
    }

    public function profile(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->userData($request->user())]);
    }

    public function profilePhoto(string $filename): BinaryFileResponse
    {
        abort_unless(
            preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\.(?:jpg|jpeg|png|webp)\z/i', $filename) === 1,
            404
        );

        $path = "profile-photos/{$filename}";
        abort_unless(Storage::disk('public')->exists($path), 404);

        return response()->file(Storage::disk('public')->path($path), [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['student', 'employee'], true), 403);

        $rules = [
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ];
        if ($user->role === 'student') {
            $rules['courseId'] = ['required', 'integer', Rule::exists('courses', 'id')];
            $rules['teacherId'] = ['required', 'integer', Rule::exists('teachers', 'id')];
        } else {
            $rules['position'] = ['required', 'string', 'min:2', 'max:120'];
            $rules['workShift'] = ['required', Rule::in(['day', 'late'])];
        }

        $validated = $request->validate($rules);
        if ($user->role === 'student') {
            $user->course_id = $validated['courseId'];
            $user->teacher_id = $validated['teacherId'];
        } else {
            $user->position = trim($validated['position']);
            $user->work_shift = $validated['workShift'];
        }

        if ($request->hasFile('photo')) {
            $newPhotoPath = $request->file('photo')->store('profile-photos', 'public');
            if ($newPhotoPath === false) {
                throw new RuntimeException('The profile photo could not be stored.');
            }
            if ($user->profile_photo_path) {
                Storage::disk('public')->delete($user->profile_photo_path);
            }
            $user->profile_photo_path = $newPhotoPath;
        }

        $user->save();

        return response()->json(['user' => $this->userData($user->fresh())]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'currentPassword' => ['required', 'string', 'max:72'],
            'password' => [
                'required',
                'string',
                'confirmed',
                'min:8',
                'max:72',
                fn (string $attribute, mixed $value, \Closure $fail) => strlen($value) > 72
                    ? $fail('The password may not exceed 72 UTF-8 bytes.')
                    : null,
            ],
        ]);
        $user = $request->user();
        if (! Hash::check($validated['currentPassword'], $user->password)) {
            throw ValidationException::withMessages([
                'currentPassword' => 'The current password is incorrect.',
            ]);
        }

        $user->update(['password' => $validated['password']]);

        return response()->json(['message' => 'Password updated successfully.']);
    }

    public function courses(): JsonResponse
    {
        return response()->json([
            'courses' => Course::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function teachers(): JsonResponse
    {
        return response()->json([
            'teachers' => Teacher::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function students(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'teacherId' => ['nullable', 'integer', Rule::exists('teachers', 'id')],
        ]);

        $students = User::query()
            ->with(['course:id,name', 'teacher:id,name'])
            ->where('role', 'student')
            ->when(
                $validated['teacherId'] ?? null,
                fn ($query, $teacherId) => $query->where('teacher_id', $teacherId)
            )
            ->orderBy('name')
            ->get()
            ->map(fn (User $student): array => [
                'id' => $student->id,
                'name' => $student->name,
                'email' => $student->email,
                'createdAt' => $student->created_at?->toIso8601String(),
                'courseName' => $student->course?->name,
                'teacherName' => $student->teacher?->name,
            ]);

        return response()->json(['students' => $students]);
    }

    public function createTeacher(Request $request): JsonResponse
    {
        $request->merge(['name' => trim((string) $request->input('name', ''))]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120', Rule::unique('teachers', 'name')],
        ]);
        $teacher = Teacher::create(['name' => $validated['name']]);

        return response()->json(['teacher' => $teacher], 201);
    }

    public function deleteTeacher(Teacher $teacher): JsonResponse
    {
        $teacher->delete();

        return response()->json(['message' => 'Teacher removed.']);
    }

    public function createCourse(Request $request): JsonResponse
    {
        $request->merge(['name' => trim((string) $request->input('name', ''))]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120', Rule::unique('courses', 'name')],
        ]);
        $course = Course::create(['name' => trim($validated['name'])]);

        return response()->json(['course' => $course], 201);
    }

    public function deleteCourse(Course $course): JsonResponse
    {
        $course->delete();

        return response()->json(['message' => 'Course removed.']);
    }

    public function attendanceSettings(): JsonResponse
    {
        return response()->json([
            'settings' => $this->attendanceSettingsData(AttendanceSetting::query()->findOrFail(1)),
        ]);
    }

    public function updateAttendanceSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'morningStartTime' => ['sometimes', 'required', 'date_format:H:i'],
            'afternoonStartTime' => ['sometimes', 'required', 'date_format:H:i'],
            'eveningStartTime' => ['sometimes', 'required', 'date_format:H:i'],
            'morningLateTime' => ['required', 'date_format:H:i'],
            'afternoonLateTime' => ['required', 'date_format:H:i'],
            'dailyRate' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'deductionPerMinute' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
        ]);
        $settings = AttendanceSetting::query()->findOrFail(1);
        $periodStartTimes = [
            'morningStartTime' => $validated['morningStartTime'] ?? substr($settings->morning_start_time, 0, 5),
            'afternoonStartTime' => $validated['afternoonStartTime'] ?? substr($settings->afternoon_start_time, 0, 5),
            'eveningStartTime' => $validated['eveningStartTime'] ?? substr($settings->evening_start_time, 0, 5),
        ];

        if ($periodStartTimes['morningStartTime'] >= $periodStartTimes['afternoonStartTime']) {
            throw ValidationException::withMessages([
                'afternoonStartTime' => 'Session start times must be in morning, afternoon, and evening order.',
            ]);
        }
        if ($periodStartTimes['afternoonStartTime'] >= $periodStartTimes['eveningStartTime']) {
            throw ValidationException::withMessages([
                'eveningStartTime' => 'Session start times must be in morning, afternoon, and evening order.',
            ]);
        }
        if ($validated['morningLateTime'] < $periodStartTimes['morningStartTime']) {
            throw ValidationException::withMessages([
                'morningLateTime' => 'Morning late time cannot be earlier than morning start time.',
            ]);
        }
        if ($validated['afternoonLateTime'] < $periodStartTimes['afternoonStartTime']) {
            throw ValidationException::withMessages([
                'afternoonLateTime' => 'Afternoon late time cannot be earlier than afternoon start time.',
            ]);
        }

        $updates = [
            'morning_late_time' => $validated['morningLateTime'].':00',
            'afternoon_late_time' => $validated['afternoonLateTime'].':00',
        ];
        foreach ([
            'morningStartTime' => 'morning_start_time',
            'afternoonStartTime' => 'afternoon_start_time',
            'eveningStartTime' => 'evening_start_time',
        ] as $input => $column) {
            if (array_key_exists($input, $validated)) {
                $updates[$column] = $validated[$input].':00';
            }
        }
        foreach ([
            'dailyRate' => 'daily_rate',
            'deductionPerMinute' => 'deduction_per_minute',
        ] as $input => $column) {
            if (array_key_exists($input, $validated)) {
                $updates[$column] = $validated[$input];
            }
        }
        $settings->update($updates);

        return response()->json([
            'settings' => $this->attendanceSettingsData($settings->refresh()),
            'message' => 'Attendance and payroll settings saved.',
        ]);
    }

    public function myMonthlySalary(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'employee', 403);

        $validated = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $settings = AttendanceSetting::query()->findOrFail(1);
        $payrollItem = MonthlyPayrollItem::query()
            ->where('user_id', $request->user()->id)
            ->where('month', $validated['month'])
            ->first();

        $salary = $this->monthlySalaryData(
            $request->user(),
            $validated['month'],
            $settings,
            payrollItem: $payrollItem
        );
        $salary['thirteenthMonth'] = $this->thirteenthMonthData($request->user());

        return response()->json($salary);
    }

    public function adminPayroll(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $scheduleTimezone = config('app.work_schedule_timezone');
        $month = CarbonImmutable::parse($validated['month'].'-01', $scheduleTimezone)->startOfMonth();
        $periodStart = $month;
        $periodEnd = $month->endOfMonth();
        $employees = User::query()->where('role', 'employee')->orderBy('name')->get();
        $today = CarbonImmutable::now($scheduleTimezone)->startOfDay();
        $attendanceByEmployee = AttendanceSession::query()
            ->whereIn('user_id', $employees->modelKeys())
            ->whereBetween('work_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->orderBy('work_date')
            ->get()
            ->groupBy('user_id');
        $payrollItemsByEmployee = MonthlyPayrollItem::query()
            ->whereIn('user_id', $employees->modelKeys())
            ->where('month', $validated['month'])
            ->get()
            ->keyBy('user_id');
        $settings = AttendanceSetting::query()->findOrFail(1);
        $payrollEmployees = [];
        $totals = [
            'attendanceDays' => 0.0,
            'absentDays' => 0,
            'employeesMissingDayOff' => 0,
            'lateMinutes' => 0,
            'grossPayCents' => 0,
            'regularHolidayPayCents' => 0,
            'thirteenthMonthCents' => 0,
            'deductionsCents' => 0,
            'netSalaryCents' => 0,
        ];

        foreach ($employees as $employee) {
            $thirteenthMonth = $this->thirteenthMonthData($employee);
            $salary = $this->monthlySalaryData(
                $employee,
                $validated['month'],
                $settings,
                $attendanceByEmployee->get($employee->id, new EloquentCollection),
                $payrollItemsByEmployee->get($employee->id)
            );
            $summary = $salary['summary'];
            $totals['attendanceDays'] += $summary['attendanceDays'];
            $totals['absentDays'] += $summary['absentDays'] ?? 0;
            $totals['employeesMissingDayOff'] += $summary['absentDays'] === null ? 1 : 0;
            $totals['lateMinutes'] += $summary['lateMinutes'];
            $totals['grossPayCents'] += (int) round((float) $summary['grossPay'] * 100);
            $totals['regularHolidayPayCents'] += (int) round((float) $summary['regularHolidayPay'] * 100);
            $totals['thirteenthMonthCents'] += (int) round((float) $thirteenthMonth['estimatedAmount'] * 100);
            $totals['deductionsCents'] += (int) round((float) $summary['totalAllDeductions'] * 100);
            $totals['netSalaryCents'] += (int) round((float) $summary['netSalary'] * 100);
            $payrollEmployees[] = [
                'id' => $employee->id,
                'name' => $employee->name,
                'email' => $employee->email,
                'position' => $employee->position,
                'profilePhotoUrl' => $this->profilePhotoUrl($employee->profile_photo_path),
                'thirteenthMonth' => $thirteenthMonth,
                'dailyRate' => $summary['dailyRate'],
                'summary' => $summary,
                'days' => $salary['days'],
            ];
        }

        return response()->json([
            'month' => $month->format('Y-m'),
            'periodStart' => $periodStart->toDateString(),
            'periodEnd' => $periodEnd->toDateString(),
            'summary' => [
                'employeeCount' => $employees->count(),
                'attendanceDays' => $totals['attendanceDays'],
                'absentDays' => $totals['absentDays'],
                'employeesMissingDayOff' => $totals['employeesMissingDayOff'],
                'lateMinutes' => $totals['lateMinutes'],
                'grossPay' => $this->money($totals['grossPayCents']),
                'regularHolidayPay' => $this->money($totals['regularHolidayPayCents']),
                'thirteenthMonthYear' => $today->year,
                'thirteenthMonthTotal' => $this->money($totals['thirteenthMonthCents']),
                'totalDeductions' => $this->money($totals['deductionsCents']),
                'netPayroll' => $this->money($totals['netSalaryCents']),
            ],
            'employees' => $payrollEmployees,
        ]);
    }

    /**
     * @return array{
     *     month: string,
     *     periodStart: string,
     *     periodEnd: string,
     *     summary: array{
     *         attendanceDays: float,
     *         periodStart: string,
     *         periodEnd: string,
     *         dailyRate: string,
     *         monthlySalary: string,
     *         basicPay: string,
     *         overtimeHours: string,
     *         overtimePay: string,
     *         holidayPay: string,
     *         regularHolidayPay: string,
     *         nightDifferentialPay: string,
     *         grossEarnings: string,
     *         absentDeduction: string,
     *         grossPay: string,
     *         lateMinutes: int,
     *         latenessDeduction: string,
     *         sss: string,
     *         philhealth: string,
     *         hdmf: string,
     *         loan: string,
     *         withholdingTax: string,
     *         otherDeduction: string,
     *         totalDeductions: string,
     *         totalAllDeductions: string,
     *         netSalary: string,
     *         absentDays: int|null,
     *         absentDates: list<string>,
     *         dayOffWeekday: int|null
     *     },
     *     employeeName: string,
     *     position: ?string,
     *     days: list<array{
     *         date: string,
     *         attendanceType: 'full-day'|'half-day',
     *         holidayName: string|null,
     *         workedMinutes: int,
     *         lateMinutes: int,
     *         basePay: string,
     *         regularHolidayPay: string,
     *         latenessDeduction: string,
     *         totalDeductions: string,
     *         netPay: string
     *     }>
     * }
     */
    private function monthlySalaryData(
        User $employee,
        string $monthValue,
        AttendanceSetting $settings,
        ?EloquentCollection $attendanceDays = null,
        ?MonthlyPayrollItem $payrollItem = null
    ): array {
        $scheduleTimezone = config('app.work_schedule_timezone');
        $month = CarbonImmutable::parse($monthValue.'-01', $scheduleTimezone)->startOfMonth();
        $periodStart = $month;
        $periodEnd = $month->endOfMonth();
        $dayOffWeekday = $employee->day_off_weekday;
        $attendanceDays ??= AttendanceSession::query()
            ->where('user_id', $employee->id)
            ->whereBetween('work_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->orderBy('work_date')
            ->get();
        $dailyRateCents = (int) round((float) $employee->daily_rate * 100);
        $lateMinuteRateCents = (int) round((float) $settings->deduction_per_minute * 100);
        $today = CarbonImmutable::now($scheduleTimezone)->startOfDay();
        $todayDate = $today->toDateString();
        $employmentStart = $this->employmentStartDate($employee) ?? $month;
        $absenceStart = $month->day(2)->greaterThan($employmentStart)
            ? $month->day(2)
            : $employmentStart;
        $absenceEnd = $periodEnd->min($today->subDay());
        $attendanceDates = $attendanceDays->mapWithKeys(
            fn (AttendanceSession $attendanceDay): array => [$attendanceDay->work_date->toDateString() => true]
        );
        $absentDates = [];
        if ($dayOffWeekday !== null) {
            for ($date = $absenceStart; $date->lessThanOrEqualTo($absenceEnd); $date = $date->addDay()) {
                if (
                    $date->dayOfWeekIso !== $dayOffWeekday
                    && ! $attendanceDates->has($date->toDateString())
                    && $this->regularHolidayName($date) === null
                ) {
                    $absentDates[] = $date->toDateString();
                }
            }
        }
        $monthlyLateMinutes = 0;
        $attendanceDayUnits = 0.0;
        $totalLatenessDeductionCents = 0;
        $totalRegularHolidayPayCents = 0;
        $days = [];

        foreach ($attendanceDays as $attendanceDay) {
            $workDate = CarbonImmutable::parse($attendanceDay->work_date->toDateString(), $scheduleTimezone);
            $afternoonClockIn = $attendanceDay->afternoon_clock_in
                ? CarbonImmutable::instance($attendanceDay->afternoon_clock_in)->setTimezone($scheduleTimezone)
                : null;
            $eveningClockIn = $attendanceDay->evening_clock_in
                ? CarbonImmutable::instance($attendanceDay->evening_clock_in)->setTimezone($scheduleTimezone)
                : null;
            $hasExplicitPeriodClockOut = $attendanceDay->morning_clock_out
                || $attendanceDay->afternoon_clock_out
                || $attendanceDay->evening_clock_out;
            $morningClockIn = $attendanceDay->morning_clock_in
                ? CarbonImmutable::instance($attendanceDay->morning_clock_in)->setTimezone($scheduleTimezone)
                : ($afternoonClockIn || $eveningClockIn || $hasExplicitPeriodClockOut
                    ? null
                    : CarbonImmutable::instance($attendanceDay->clock_in)->setTimezone($scheduleTimezone));
            $morningClockOut = $attendanceDay->morning_clock_out
                ?? ($afternoonClockIn
                    || $attendanceDay->afternoon_clock_out
                    || $eveningClockIn
                    || $attendanceDay->evening_clock_out
                    ? null
                    : $attendanceDay->clock_out);
            $morningClockOut = $morningClockOut
                ? CarbonImmutable::instance($morningClockOut)->setTimezone($scheduleTimezone)
                : null;
            $afternoonClockOut = $attendanceDay->afternoon_clock_out
                ? CarbonImmutable::instance($attendanceDay->afternoon_clock_out)->setTimezone($scheduleTimezone)
                : null;
            $eveningClockOut = $attendanceDay->evening_clock_out
                ? CarbonImmutable::instance($attendanceDay->evening_clock_out)->setTimezone($scheduleTimezone)
                : null;
            $morningLateCutoffParts = array_map('intval', explode(':', $settings->morning_late_time));
            $afternoonLateCutoffParts = array_map('intval', explode(':', $settings->afternoon_late_time));
            $morningLateCutoff = $workDate
                ->setTime($morningLateCutoffParts[0], $morningLateCutoffParts[1]);
            $afternoonLateCutoff = $workDate
                ->setTime($afternoonLateCutoffParts[0], $afternoonLateCutoffParts[1]);
            $morningLateMinutes = $morningClockIn && $morningClockIn->greaterThan($morningLateCutoff)
                ? intdiv($morningClockIn->getTimestamp() - $morningLateCutoff->getTimestamp(), 60)
                : 0;
            $afternoonLateMinutes = $afternoonClockIn && $afternoonClockIn->greaterThan($afternoonLateCutoff)
                ? intdiv($afternoonClockIn->getTimestamp() - $afternoonLateCutoff->getTimestamp(), 60)
                : 0;
            $finalClockOut = $eveningClockOut ?? $afternoonClockOut ?? $morningClockOut;
            $workStart = $this->attendanceWorkStart(
                $settings,
                $workDate,
                $morningClockIn,
                $morningClockOut,
                $afternoonClockIn,
                $afternoonClockOut,
                $eveningClockIn,
                $eveningClockOut,
            );
            $workedMinutes = $this->elapsedMinutes($workStart, $finalClockOut);
            $isLateShift = $employee->work_shift === 'late';
            $hasAfternoonOrEveningAttendanceWithoutMorningIn = $morningClockIn === null
                && ($afternoonClockIn !== null || $eveningClockIn !== null);
            $attendanceType = $workedMinutes >= self::FULL_DAY_ATTENDANCE_MINUTES
                ? 'full-day'
                : ($hasAfternoonOrEveningAttendanceWithoutMorningIn
                    ? 'half-day'
                    : ($isLateShift
                        ? ($afternoonClockIn !== null && $eveningClockOut !== null ? 'full-day' : 'half-day')
                        : 'full-day'));
            $attendanceDayUnits += $attendanceType === 'half-day' ? 0.5 : 1;
            $lateMinutes = $morningLateMinutes + $afternoonLateMinutes;
            $latenessDeductionCents = $lateMinutes * $lateMinuteRateCents;
            $basePayCents = $attendanceType === 'half-day'
                ? (int) round($dailyRateCents / 2)
                : $dailyRateCents;
            $regularHolidayName = $this->regularHolidayName($workDate);
            $regularHolidayPayCents = $regularHolidayName === null ? 0 : $basePayCents;
            $dayPayCents = $basePayCents + $regularHolidayPayCents;
            $monthlyLateMinutes += $lateMinutes;
            $totalLatenessDeductionCents += $latenessDeductionCents;
            $totalRegularHolidayPayCents += $regularHolidayPayCents;
            $days[] = [
                'date' => $attendanceDay->work_date->toDateString(),
                'attendanceType' => $attendanceType,
                'holidayName' => $regularHolidayName,
                'workedMinutes' => $workedMinutes,
                'lateMinutes' => $lateMinutes,
                'basePay' => $this->money($basePayCents),
                'regularHolidayPay' => $this->money($regularHolidayPayCents),
                'latenessDeduction' => $this->money($latenessDeductionCents),
                'totalDeductions' => $this->money($latenessDeductionCents),
                'netPay' => $this->money(max(0, $dayPayCents - $latenessDeductionCents)),
            ];
        }

        $payrollItem ??= new MonthlyPayrollItem;
        $basePayCents = (int) round((float) $employee->monthly_salary * 100);
        $overtimePayCents = (int) round((float) ($payrollItem->overtime_pay ?? 0) * 100);
        $holidayPayCents = (int) round((float) ($payrollItem->holiday_pay ?? 0) * 100);
        $nightDifferentialPayCents = (int) round((float) ($payrollItem->night_differential_pay ?? 0) * 100);
        $grossEarningsCents = $basePayCents
            + $totalRegularHolidayPayCents
            + $overtimePayCents
            + $holidayPayCents
            + $nightDifferentialPayCents;
        $absentDeductionCents = $dayOffWeekday === null ? 0 : count($absentDates) * $dailyRateCents;
        $adjustedGrossPayCents = max(
            0,
            $grossEarningsCents - $absentDeductionCents - $totalLatenessDeductionCents
        );
        $payrollDeductionFields = [
            'sss' => 'sss',
            'philhealth' => 'philhealth',
            'hdmf' => 'hdmf',
            'loan' => 'loan',
            'withholdingTax' => 'withholding_tax',
            'otherDeduction' => 'other_deduction',
        ];
        $payrollDeductionsCents = 0;
        $payrollDeductions = [];
        foreach ($payrollDeductionFields as $key => $field) {
            $amountCents = (int) round((float) ($payrollItem->{$field} ?? 0) * 100);
            $payrollDeductionsCents += $amountCents;
            $payrollDeductions[$key] = $this->money($amountCents);
        }

        return [
            'month' => $month->format('Y-m'),
            'employeeName' => $employee->name,
            'position' => $employee->position,
            'summary' => [
                'attendanceDays' => $attendanceDayUnits,
                'periodStart' => $periodStart->toDateString(),
                'periodEnd' => $periodEnd->toDateString(),
                'dailyRate' => $this->money($dailyRateCents),
                'monthlySalary' => $this->money($basePayCents),
                'basicPay' => $this->money($basePayCents),
                'overtimeHours' => number_format((float) ($payrollItem->overtime_hours ?? 0), 2, '.', ''),
                'overtimePay' => $this->money($overtimePayCents),
                'holidayPay' => $this->money($holidayPayCents),
                'regularHolidayPay' => $this->money($totalRegularHolidayPayCents),
                'nightDifferentialPay' => $this->money($nightDifferentialPayCents),
                'grossEarnings' => $this->money($grossEarningsCents),
                'absentDeduction' => $this->money($absentDeductionCents),
                'lateMinutes' => $monthlyLateMinutes,
                'latenessDeduction' => $this->money($totalLatenessDeductionCents),
                'grossPay' => $this->money($adjustedGrossPayCents),
                ...$payrollDeductions,
                'totalDeductions' => $this->money($payrollDeductionsCents),
                'totalAllDeductions' => $this->money(
                    $payrollDeductionsCents + $absentDeductionCents + $totalLatenessDeductionCents
                ),
                'netSalary' => $this->money(max(0, $adjustedGrossPayCents - $payrollDeductionsCents)),
                'absentDays' => $dayOffWeekday === null ? null : count($absentDates),
                'absentDates' => $absentDates,
                'dayOffWeekday' => $dayOffWeekday,
            ],
            'days' => $days,
        ];
    }

    /**
     * @return array{
     *     year: int,
     *     monthsIncluded: int,
     *     basicPayBasis: string,
     *     estimatedAmount: string
     * }
     */
    private function thirteenthMonthData(User $employee): array
    {
        $scheduleTimezone = config('app.work_schedule_timezone');
        $today = CarbonImmutable::now($scheduleTimezone)->startOfDay();
        $currentMonth = $today->startOfMonth();
        $yearStart = $currentMonth->startOfYear();
        $employmentStart = $this->employmentStartDate($employee);

        if ($employmentStart === null || $employmentStart->greaterThan($today)) {
            return [
                'year' => $today->year,
                'monthsIncluded' => 0,
                'basicPayBasis' => $this->money(0),
                'estimatedAmount' => $this->money(0),
            ];
        }

        $eligibilityStart = $employmentStart->greaterThan($yearStart)
            ? $employmentStart
            : $yearStart;
        $firstMonth = $eligibilityStart->startOfMonth();
        $monthsIncluded = (int) $currentMonth->format('n') - (int) $firstMonth->format('n') + 1;
        $monthlySalaryCents = (int) round((float) $employee->monthly_salary * 100);
        $basicPayBasisCents = $monthlySalaryCents * $monthsIncluded;

        return [
            'year' => $today->year,
            'monthsIncluded' => $monthsIncluded,
            'basicPayBasis' => $this->money($basicPayBasisCents),
            'estimatedAmount' => $this->money((int) round($basicPayBasisCents / 12)),
        ];
    }

    private function regularHolidayName(CarbonImmutable $date): ?string
    {
        return config('regular_holidays.'.$date->toDateString());
    }

    private function employmentStartDate(User $employee): ?CarbonImmutable
    {
        return $employee->created_at
            ? CarbonImmutable::instance($employee->created_at)
                ->setTimezone(config('app.work_schedule_timezone'))
                ->startOfDay()
            : null;
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function elapsedMinutes(CarbonImmutable $start, ?CarbonImmutable $end): int
    {
        if (! $end || ! $end->greaterThan($start)) {
            return 0;
        }

        return intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
    }

    private function attendanceWorkStart(
        AttendanceSetting $settings,
        CarbonImmutable $workDate,
        ?CarbonImmutable $morningClockIn,
        ?CarbonImmutable $morningClockOut,
        ?CarbonImmutable $afternoonClockIn,
        ?CarbonImmutable $afternoonClockOut,
        ?CarbonImmutable $eveningClockIn,
        ?CarbonImmutable $eveningClockOut,
    ): CarbonImmutable {
        $morningStart = array_map('intval', explode(':', $settings->morning_start_time));
        $afternoonStart = array_map('intval', explode(':', $settings->afternoon_start_time));
        $eveningStart = array_map('intval', explode(':', $settings->evening_start_time));

        if ($morningClockIn || $morningClockOut) {
            return $workDate->setTime($morningStart[0], $morningStart[1]);
        }

        if ($afternoonClockIn) {
            return $afternoonClockIn;
        }

        if ($afternoonClockOut) {
            return $workDate->setTime($afternoonStart[0], $afternoonStart[1]);
        }

        if ($eveningClockIn) {
            return $eveningClockIn;
        }

        if ($eveningClockOut) {
            return $workDate->setTime($eveningStart[0], $eveningStart[1]);
        }

        return $workDate->setTime($morningStart[0], $morningStart[1]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['csrfToken' => csrf_token()]);
    }

    public function sendPasswordResetLink(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
        ]);

        $status = Password::sendResetLink(['email' => mb_strtolower(trim($validated['email']))]);

        if ($status === Password::RESET_THROTTLED) {
            return response()->json([
                'message' => 'A reset link was requested recently. Please wait one minute before requesting another.',
            ], 429);
        }

        return response()->json([
            'message' => 'If an account exists for that email, a password reset link has been sent.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => [
                'required',
                'string',
                'confirmed',
                'min:8',
                'max:72',
                fn (string $attribute, mixed $value, \Closure $fail) => strlen($value) > 72
                    ? $fail('The password may not exceed 72 UTF-8 bytes.')
                    : null,
            ],
        ]);

        $status = Password::reset(
            [
                'email' => mb_strtolower(trim($validated['email'])),
                'token' => $validated['token'],
                'password' => $validated['password'],
                'password_confirmation' => $request->input('password_confirmation'),
            ],
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'message' => __($status),
            ], 422);
        }

        return response()->json(['message' => __($status)]);
    }

    public function myAttendance(Request $request): JsonResponse
    {
        $this->ensureProfileComplete($request->user());
        $attendanceSettings = AttendanceSetting::query()->findOrFail(1);
        $scheduleTimezone = config('app.work_schedule_timezone');
        $workDate = CarbonImmutable::now($scheduleTimezone)->toDateString();
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $query = AttendanceSession::query()
            ->where('user_id', $request->user()->id)
            ->with('user:id,name,email,profile_photo_path,role,work_shift')
            ->orderByDesc('clock_in');
        $activeSession = AttendanceSession::query()
            ->where('user_id', $request->user()->id)
            ->whereDate('work_date', $workDate)
            ->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->whereNotNull('morning_clock_in')
                        ->whereNull('morning_clock_out');
                })->orWhere(function ($query): void {
                    $query->whereNotNull('afternoon_clock_in')
                        ->whereNull('afternoon_clock_out')
                        ->whereNull('evening_clock_out');
                })->orWhere(function ($query): void {
                    $query->whereNotNull('evening_clock_in')
                        ->whereNull('evening_clock_out');
                });
            })
            ->with('user:id,name,email,profile_photo_path,role,work_shift')
            ->orderByDesc('clock_in')
            ->first();

        if ($request->query('scope') !== 'history') {
            $query->whereDate('work_date', $workDate);
        }

        if (isset($validated['from'])) {
            $query->whereDate('work_date', '>=', $validated['from']);
        }

        if (isset($validated['to'])) {
            $query->whereDate('work_date', '<=', $validated['to']);
        }

        return response()->json([
            'entries' => $query->get()->map(fn (AttendanceSession $entry) => $this->entryData($entry, $attendanceSettings)),
            'activeSession' => $activeSession ? $this->entryData($activeSession, $attendanceSettings) : null,
            'scheduleTime' => CarbonImmutable::now($scheduleTimezone)->format('H:i'),
            'totalAttendanceDays' => AttendanceSession::query()
                ->where('user_id', $request->user()->id)
                ->count(),
        ]);
    }

    public function createQrChallenge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kioskId' => ['required', 'uuid'],
            'action' => ['required', 'string', Rule::in(['clock_in', 'clock_out', 'auto'])],
        ]);

        $token = Str::random(64);
        $challenge = DB::transaction(function () use ($request, $validated, $token): AttendanceQrChallenge {
            $activeChallenges = AttendanceQrChallenge::query()
                ->where('created_by_user_id', $request->user()->id)
                ->where('kiosk_id', $validated['kioskId'])
                ->whereNull('revoked_at');
            if ($validated['action'] !== 'auto') {
                $activeChallenges->where('action', $validated['action']);
            }
            $activeChallenges->update(['revoked_at' => now()]);

            return AttendanceQrChallenge::create([
                'kiosk_id' => $validated['kioskId'],
                'created_by_user_id' => $request->user()->id,
                'token_hash' => hash('sha256', $token),
                'action' => $validated['action'],
                'expires_at' => null,
            ]);
        });

        return response()->json([
            'token' => $token,
            'action' => $challenge->action,
        ]);
    }

    public function closeKiosk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kioskId' => ['required', 'uuid'],
        ]);

        AttendanceQrChallenge::query()
            ->where('created_by_user_id', $request->user()->id)
            ->where('kiosk_id', $validated['kioskId'])
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        return response()->json(['message' => 'Kiosk closed. Its QR codes can no longer be used.']);
    }

    public function recentKioskAttendanceScans(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kioskId' => ['required', 'uuid'],
            'after' => ['nullable', 'integer', 'min:0'],
        ]);
        $after = (int) ($validated['after'] ?? 0);
        $scans = AttendanceQrScan::query()
            ->where('id', '>', $after)
            ->whereHas('challenge', fn ($query) => $query
                ->where('kiosk_id', $validated['kioskId'])
                ->where('created_by_user_id', $request->user()->id))
            ->with('user:id,name,profile_photo_path,role')
            ->orderBy('id')
            ->limit(50)
            ->get();

        return response()->json([
            'scans' => $scans
                ->filter(fn (AttendanceQrScan $scan) => in_array($scan->user?->role, ['employee', 'student'], true))
                ->map(fn (AttendanceQrScan $scan) => [
                    'id' => $scan->id,
                    'name' => $scan->user->name,
                    'role' => $scan->user->role,
                    'profilePhotoUrl' => $this->profilePhotoUrl($scan->user->profile_photo_path),
                    'action' => $scan->action,
                    'scannedAt' => $scan->scanned_at
                        ->setTimezone(config('app.work_schedule_timezone'))
                        ->toIso8601String(),
                ])
                ->values(),
            'nextCursor' => $scans->last()?->id ?? $after,
        ]);
    }

    public function scanAttendanceQr(Request $request): JsonResponse
    {
        $this->ensureProfileComplete($request->user());
        $validated = $request->validate([
            'token' => ['required', 'string', 'size:64', 'regex:/^[A-Za-z0-9]+$/'],
            'action' => ['sometimes', 'string', Rule::in(['clock_in', 'clock_out'])],
        ]);
        $attendanceSettings = AttendanceSetting::query()->findOrFail(1);
        $afternoonStartTime = substr($attendanceSettings->afternoon_start_time, 0, 5);
        $eveningStartTime = substr($attendanceSettings->evening_start_time, 0, 5);

        $result = DB::transaction(function () use (
            $request,
            $validated,
            $afternoonStartTime,
            $eveningStartTime,
        ): array {
            $challenge = AttendanceQrChallenge::query()
                ->where('token_hash', hash('sha256', $validated['token']))
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->first();

            if (! $challenge || ($challenge->expires_at && $challenge->expires_at->isPast())) {
                throw ValidationException::withMessages([
                    'token' => 'This workplace QR code is no longer active. Ask the administrator to generate a new code.',
                ]);
            }

            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $scannedAt = now();
            $workDate = CarbonImmutable::now(config('app.work_schedule_timezone'))->toDateString();
            $entry = AttendanceSession::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $workDate)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($entry && $this->isLegacyEveningAttendance($entry)) {
                $entry->update([
                    'morning_clock_in' => null,
                    'morning_clock_out' => null,
                    'evening_clock_in' => $entry->morning_clock_in ?? $entry->clock_in,
                    'evening_clock_out' => $entry->morning_clock_out ?? $entry->clock_out,
                ]);
            }

            $scanAction = $challenge->action === 'auto'
                ? ($validated['action'] ?? 'auto')
                : $challenge->action;
            $activePeriod = null;

            foreach (['evening', 'afternoon', 'morning'] as $periodCandidate) {
                if (
                    $entry?->{$periodCandidate.'_clock_in'}
                    && ! $entry?->{$periodCandidate.'_clock_out'}
                    && ! ($periodCandidate === 'afternoon' && $entry?->evening_clock_out)
                ) {
                    $activePeriod = $periodCandidate;
                    break;
                }
            }

            if ($scanAction === 'auto') {
                $localScanTime = CarbonImmutable::instance($scannedAt)
                    ->setTimezone(config('app.work_schedule_timezone'))
                    ->format('H:i');

                if ($activePeriod !== null) {
                    $period = $activePeriod;
                    if ($activePeriod === 'afternoon' && $localScanTime >= '18:00') {
                        $period = 'evening';
                        $auditAction = 'evening_out';
                        $attendanceAttributes = [
                            'evening_clock_out' => $scannedAt,
                            'clock_out' => $scannedAt,
                        ];
                    } else {
                        $auditAction = $period.'_out';
                        $attendanceAttributes = [
                            $period.'_clock_out' => $scannedAt,
                            'clock_out' => $scannedAt,
                        ];
                    }
                    $entry->update($attendanceAttributes);
                    $action = 'clock_out';
                } else {
                    $period = $localScanTime >= $eveningStartTime
                        ? 'evening'
                        : ($localScanTime >= $afternoonStartTime ? 'afternoon' : 'morning');
                    $clockInField = $period.'_clock_in';
                    $clockOutField = $period.'_clock_out';
                    if ($entry && ($entry->{$clockInField} || $entry->{$clockOutField})) {
                        throw ValidationException::withMessages([
                            'token' => "The {$period} session is already complete for today.",
                        ]);
                    }

                    $auditAction = $period.'_in';
                    $attendanceAttributes = [
                        $clockInField => $scannedAt,
                        'clock_out' => null,
                    ];
                    if ($entry) {
                        $entry->update($attendanceAttributes);
                    } else {
                        $entry = AttendanceSession::create([
                            'user_id' => $user->id,
                            'work_date' => $workDate,
                            'clock_in' => $scannedAt,
                        ] + $attendanceAttributes);
                    }
                    $action = 'clock_in';
                }
            } elseif ($challenge->action === 'auto' && $scanAction === 'clock_out') {
                $localScanTime = CarbonImmutable::instance($scannedAt)
                    ->setTimezone(config('app.work_schedule_timezone'))
                    ->format('H:i');

                if ($activePeriod === null) {
                    $period = $localScanTime >= $eveningStartTime
                        ? 'evening'
                        : ($localScanTime >= $afternoonStartTime ? 'afternoon' : 'morning');
                    $clockOutField = $period.'_clock_out';
                    if ($entry && $entry->{$clockOutField}) {
                        throw ValidationException::withMessages([
                            'action' => "The {$period} time-out has already been recorded.",
                        ]);
                    }
                    $auditAction = $period.'_out';
                    $attendanceAttributes = [
                        $clockOutField => $scannedAt,
                        'clock_out' => $scannedAt,
                    ];
                    if ($entry) {
                        $entry->update($attendanceAttributes);
                    } else {
                        $entry = AttendanceSession::create([
                            'user_id' => $user->id,
                            'work_date' => $workDate,
                            'clock_in' => $scannedAt,
                        ] + $attendanceAttributes);
                    }
                } else {
                    $period = $activePeriod;
                    if ($activePeriod === 'afternoon' && $localScanTime >= '18:00') {
                        $period = 'evening';
                    }
                    $auditAction = $period.'_out';
                    $attendanceAttributes = [
                        $period.'_clock_out' => $scannedAt,
                        'clock_out' => $scannedAt,
                    ];
                    $entry->update($attendanceAttributes);
                }

                $action = 'clock_out';
            } elseif ($challenge->action === 'clock_out') {
                $localScanTime = CarbonImmutable::instance($scannedAt)
                    ->setTimezone(config('app.work_schedule_timezone'))
                    ->format('H:i');

                if ($activePeriod === 'afternoon' && $localScanTime >= '18:00') {
                    $period = 'evening';
                    $auditAction = 'evening_out';
                    $attendanceAttributes = [
                        'evening_clock_out' => $scannedAt,
                        'clock_out' => $scannedAt,
                    ];

                    if ($entry) {
                        $entry->update($attendanceAttributes);
                    } else {
                        $entry = AttendanceSession::create([
                            'user_id' => $user->id,
                            'work_date' => $workDate,
                            'clock_in' => $scannedAt,
                        ] + $attendanceAttributes);
                    }
                } elseif ($activePeriod !== null) {
                    $period = $activePeriod;
                    $auditAction = $period.'_out';
                    $attendanceAttributes = [
                        $period.'_clock_out' => $scannedAt,
                        'clock_out' => $scannedAt,
                    ];
                    $entry->update($attendanceAttributes);
                } else {
                    $period = $localScanTime < $afternoonStartTime
                        ? 'morning'
                        : ($localScanTime < $eveningStartTime ? 'afternoon' : 'evening');
                    $clockOutField = $period.'_clock_out';

                    if ($entry && $entry->{$clockOutField}) {
                        throw ValidationException::withMessages([
                            'token' => "The {$period} time-out has already been recorded.",
                        ]);
                    }

                    $auditAction = $period.'_out';
                    $attendanceAttributes = [
                        $clockOutField => $scannedAt,
                        'clock_out' => $scannedAt,
                    ];

                    if ($entry) {
                        $entry->update($attendanceAttributes);
                    } else {
                        $entry = AttendanceSession::create([
                            'user_id' => $user->id,
                            'work_date' => $workDate,
                            'clock_in' => $scannedAt,
                        ] + $attendanceAttributes);
                    }
                }

                $action = 'clock_out';
            } else {
                $localScanTime = CarbonImmutable::instance($scannedAt)
                    ->setTimezone(config('app.work_schedule_timezone'))
                    ->format('H:i');
                $isEvening = $localScanTime >= $eveningStartTime;
                $isAfternoon = $localScanTime >= $afternoonStartTime && ! $isEvening;

                if (! $entry) {
                    $period = $isEvening ? 'evening' : ($isAfternoon ? 'afternoon' : 'morning');
                    $auditAction = $period.'_in';
                    $entry = AttendanceSession::create([
                        'user_id' => $user->id,
                        'work_date' => $workDate,
                        'clock_in' => $scannedAt,
                    ] + ($isEvening
                        ? ['evening_clock_in' => $scannedAt]
                        : ($isAfternoon
                            ? ['afternoon_clock_in' => $scannedAt]
                            : ['morning_clock_in' => $scannedAt])));
                } elseif (
                    $entry->morning_clock_out
                    && ! $entry->afternoon_clock_in
                    && $isAfternoon
                ) {
                    $period = 'afternoon';
                    $auditAction = 'afternoon_in';
                    $entry->update([
                        'afternoon_clock_in' => $scannedAt,
                        'clock_out' => null,
                    ]);
                } elseif ($entry->morning_clock_in && ! $entry->morning_clock_out) {
                    throw ValidationException::withMessages([
                        'token' => 'You are already clocked in. Scan the time-out QR code to end this session.',
                    ]);
                } elseif ($entry->afternoon_clock_in && ! $entry->afternoon_clock_out) {
                    if ($entry->evening_clock_out) {
                        throw ValidationException::withMessages([
                            'action' => "Today's attendance sessions are already complete.",
                        ]);
                    }

                    throw ValidationException::withMessages([
                        'token' => 'You are already clocked in. Scan the time-out QR code to end this session.',
                    ]);
                } elseif ($entry->evening_clock_in && ! $entry->evening_clock_out) {
                    throw ValidationException::withMessages([
                        'token' => 'Your evening session has already started. Scan the time-out QR code to end it.',
                    ]);
                } elseif (
                    $isEvening
                    && ! $entry->evening_clock_in
                    && ! $entry->evening_clock_out
                    && ($entry->afternoon_clock_out || $entry->morning_clock_out)
                ) {
                    $period = 'evening';
                    $auditAction = 'evening_in';
                    $entry->update([
                        'evening_clock_in' => $scannedAt,
                        'clock_out' => null,
                    ]);
                } else {
                    throw ValidationException::withMessages([
                        'token' => 'Morning, afternoon, and evening sessions are already complete for today.',
                    ]);
                }

                $action = 'clock_in';
            }

            $scan = new AttendanceQrScan([
                'attendance_qr_challenge_id' => $challenge->id,
                'user_id' => $user->id,
                'attendance_session_id' => $entry->id,
                'action' => $auditAction,
                'scanned_at' => $scannedAt,
            ]);
            $scan->work_date = $workDate;
            $scan->save();

            return ['action' => $action, 'period' => $period, 'entry' => $entry->refresh()];
        });

        $periodName = ucfirst($result['period']);

        return response()->json([
            'action' => $result['action'],
            'period' => $result['period'],
            'message' => "{$periodName} ".($result['action'] === 'clock_in' ? 'time-in recorded.' : 'time-out recorded.'),
            'entry' => $this->entryData(
                $result['entry']->load('user:id,name,email,profile_photo_path,role,work_shift'),
                $attendanceSettings
            ),
        ]);
    }

    public function adminOverview(): JsonResponse
    {
        $attendanceSettings = AttendanceSetting::query()->findOrFail(1);
        $workDate = CarbonImmutable::now(config('app.work_schedule_timezone'))->toDateString();
        $entries = AttendanceSession::query()
            ->with('user:id,name,email,profile_photo_path,role,work_shift')
            ->whereHas('user', fn ($query) => $query->where('role', 'employee'))
            ->whereDate('work_date', $workDate)
            ->orderByDesc('clock_in')
            ->get();

        return response()->json([
            'employeeCount' => User::query()->where('role', 'employee')->count(),
            'entries' => $entries->map(fn (AttendanceSession $entry) => $this->entryData($entry, $attendanceSettings)),
        ]);
    }

    public function employees(): JsonResponse
    {
        return response()->json([
            'employees' => User::query()
                ->where('role', 'employee')
                ->orderBy('name')
                ->get()
                ->map(fn (User $user) => $this->userData($user)),
        ]);
    }

    public function updateEmployeeSchedule(Request $request, User $user): JsonResponse
    {
        abort_unless($user->role === 'employee', 404);

        $validated = $request->validate([
            'dayOffWeekday' => ['required', 'integer', 'between:1,7'],
        ]);
        $user->update(['day_off_weekday' => $validated['dayOffWeekday']]);

        return response()->json([
            'employee' => $this->userData($user->refresh()),
            'message' => 'Employee weekly day off saved.',
        ]);
    }

    public function updateEmployeePayroll(Request $request, User $user): JsonResponse
    {
        abort_unless($user->role === 'employee', 404);
        if ($request->has('position')) {
            $request->merge(['position' => trim((string) $request->input('position'))]);
        }

        $validated = $request->validate([
            'dailyRate' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'monthlySalary' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'position' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
        ]);
        if ($validated === []) {
            throw ValidationException::withMessages([
                'position' => 'Provide an employee position or daily rate to update.',
            ]);
        }
        if (isset($validated['position'])) {
            $validated['position'] = trim($validated['position']);
        }
        $updates = [];
        if (isset($validated['dailyRate'])) {
            $updates['daily_rate'] = $validated['dailyRate'];
        }
        if (isset($validated['monthlySalary'])) {
            $updates['monthly_salary'] = $validated['monthlySalary'];
        }
        if (isset($validated['position'])) {
            $updates['position'] = $validated['position'];
        }
        $user->update($updates);

        return response()->json([
            'employee' => $this->userData($user->refresh()),
            'message' => isset($validated['position'])
                ? 'Employee position saved.'
                : (isset($validated['monthlySalary'])
                    ? 'Employee fixed monthly salary saved.'
                    : 'Employee daily rate saved.'),
        ]);
    }

    public function updateMonthlyPayrollItems(Request $request, User $user): JsonResponse
    {
        abort_unless($user->role === 'employee', 404);

        $validated = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'overtimeHours' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999.99'],
            'overtimePay' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'holidayPay' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'nightDifferentialPay' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'sss' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'philhealth' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'hdmf' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'loan' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'withholdingTax' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'otherDeduction' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
        ]);
        $payrollItem = MonthlyPayrollItem::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'month' => $validated['month'],
            ],
            [
                'overtime_hours' => $validated['overtimeHours'],
                'overtime_pay' => $validated['overtimePay'],
                'holiday_pay' => $validated['holidayPay'],
                'night_differential_pay' => $validated['nightDifferentialPay'],
                'sss' => $validated['sss'],
                'philhealth' => $validated['philhealth'],
                'hdmf' => $validated['hdmf'],
                'loan' => $validated['loan'],
                'withholding_tax' => $validated['withholdingTax'],
                'other_deduction' => $validated['otherDeduction'],
            ]
        );

        return response()->json([
            'payrollItem' => $payrollItem,
            'message' => 'Monthly payroll details saved.',
        ]);
    }

    public function createEmployee(Request $request): JsonResponse
    {
        if ($request->has('position')) {
            $request->merge(['position' => trim((string) $request->input('position'))]);
        }
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:254', Rule::unique('users', 'email')],
            'position' => ['required', 'string', 'min:2', 'max:120'],
            'dayOffWeekday' => ['required', 'integer', 'between:1,7'],
            'dailyRate' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'monthlySalary' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'password' => [
                'required',
                'string',
                'min:8',
                'max:72',
                fn (string $attribute, mixed $value, \Closure $fail) => strlen($value) > 72
                    ? $fail('The password may not exceed 72 UTF-8 bytes.')
                    : null,
            ],
        ]);
        $employee = User::create([
            'name' => trim($validated['name']),
            'email' => mb_strtolower(trim($validated['email'])),
            'password' => Hash::make($validated['password']),
            'role' => 'employee',
            'position' => $validated['position'],
            'day_off_weekday' => $validated['dayOffWeekday'],
            'daily_rate' => $validated['dailyRate'],
            'monthly_salary' => $validated['monthlySalary'],
        ]);

        return response()->json(['employee' => $this->userData($employee)], 201);
    }

    public function allAttendance(Request $request): JsonResponse
    {
        $attendanceSettings = AttendanceSetting::query()->findOrFail(1);
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'role' => ['nullable', Rule::in(['employee', 'student'])],
            'search' => ['nullable', 'string', 'max:254'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'between:1,500'],
        ]);
        $query = AttendanceSession::query()
            ->with('user:id,name,email,profile_photo_path,role,work_shift')
            ->orderByDesc('clock_in')
            ->orderByDesc('id');

        if (isset($validated['role'])) {
            $query->whereHas('user', fn ($userQuery) => $userQuery->where('role', $validated['role']));
        }

        $search = trim($validated['search'] ?? '');
        if ($search !== '') {
            $query->whereHas('user', fn ($userQuery) => $userQuery
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%"));
        }

        if (isset($validated['from'])) {
            $query->whereDate('work_date', '>=', $validated['from']);
        }

        if (isset($validated['to'])) {
            $query->whereDate('work_date', '<=', $validated['to']);
        }

        $attendancePage = $query->paginate(
            (int) ($validated['perPage'] ?? 20),
            ['*'],
            'page',
            (int) ($validated['page'] ?? 1),
        );

        return response()->json([
            'entries' => $attendancePage->getCollection()
                ->map(fn (AttendanceSession $entry) => $this->entryData($entry, $attendanceSettings)),
            'totalAttendanceDays' => $attendancePage->total(),
            'pagination' => [
                'currentPage' => $attendancePage->currentPage(),
                'lastPage' => $attendancePage->lastPage(),
                'perPage' => $attendancePage->perPage(),
                'total' => $attendancePage->total(),
                'from' => $attendancePage->firstItem(),
                'to' => $attendancePage->lastItem(),
            ],
        ]);
    }

    public function createManualAttendance(Request $request): JsonResponse
    {
        $scheduleTimezone = config('app.work_schedule_timezone');
        $validated = $request->validate([
            'employeeId' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query->where('role', 'employee')),
            ],
            'date' => [
                'required',
                'date_format:Y-m-d',
                function (string $attribute, mixed $value, \Closure $fail) use ($scheduleTimezone): void {
                    if ($value > CarbonImmutable::now($scheduleTimezone)->toDateString()) {
                        $fail('Attendance cannot be entered for a future date.');
                    }
                },
            ],
            'morningIn' => ['nullable', 'date_format:H:i'],
            'morningOut' => ['nullable', 'date_format:H:i'],
            'afternoonIn' => ['nullable', 'date_format:H:i'],
            'afternoonOut' => ['nullable', 'date_format:H:i'],
            'eveningIn' => ['nullable', 'date_format:H:i'],
            'eveningOut' => ['nullable', 'date_format:H:i'],
        ]);

        $isToday = $validated['date'] === CarbonImmutable::now($scheduleTimezone)->toDateString();
        $entry = DB::transaction(function () use (
            $validated,
            $isToday,
            $scheduleTimezone
        ): AttendanceSession {
            $employee = User::query()
                ->where('role', 'employee')
                ->lockForUpdate()
                ->findOrFail($validated['employeeId']);
            $existingEntry = AttendanceSession::query()
                ->where('user_id', $employee->id)
                ->whereDate('work_date', $validated['date'])
                ->lockForUpdate()
                ->first();

            if ($existingEntry && ! $isToday) {
                throw ValidationException::withMessages([
                    'date' => 'Attendance already exists for this employee and date.',
                ]);
            }

            $times = [
                'morningIn' => $existingEntry?->morning_clock_in?->setTimezone($scheduleTimezone)->format('H:i'),
                'morningOut' => $existingEntry?->morning_clock_out?->setTimezone($scheduleTimezone)->format('H:i'),
                'afternoonIn' => $existingEntry?->afternoon_clock_in?->setTimezone($scheduleTimezone)->format('H:i'),
                'afternoonOut' => $existingEntry?->afternoon_clock_out?->setTimezone($scheduleTimezone)->format('H:i'),
                'eveningIn' => $existingEntry?->evening_clock_in?->setTimezone($scheduleTimezone)->format('H:i'),
                'eveningOut' => $existingEntry?->evening_clock_out?->setTimezone($scheduleTimezone)->format('H:i'),
            ];
            foreach ($times as $field => $existingTime) {
                $providedTime = $validated[$field] ?? null;
                if ($providedTime === null) {
                    continue;
                }

                if ($existingTime !== null && $existingTime !== $providedTime) {
                    throw ValidationException::withMessages([
                        $field => 'This attendance time has already been recorded.',
                    ]);
                }
                $times[$field] = $providedTime;
            }

            if (
                $employee->work_shift === 'late'
                && ! array_key_exists('eveningIn', $validated)
                && $times['eveningIn'] === null
                && $times['afternoonOut'] !== null
            ) {
                $times['eveningIn'] = $times['afternoonOut'];
            }

            $hasMorningIn = $times['morningIn'] !== null;
            $hasMorningOut = $times['morningOut'] !== null;
            $hasAfternoonIn = $times['afternoonIn'] !== null;
            $hasAfternoonOut = $times['afternoonOut'] !== null;
            $hasEveningIn = $times['eveningIn'] !== null;
            $hasEveningOut = $times['eveningOut'] !== null;

            if (
                ! $hasMorningIn
                && ! $hasMorningOut
                && ! $hasAfternoonIn
                && ! $hasAfternoonOut
                && ! $hasEveningIn
                && ! $hasEveningOut
            ) {
                throw ValidationException::withMessages([
                    'morningIn' => 'Enter at least one attendance time.',
                ]);
            }

            if (! $isToday && $hasMorningIn && ! $hasMorningOut) {
                throw ValidationException::withMessages([
                    'morningOut' => 'Enter morning time-out for past dates with a time-in.',
                ]);
            }
            if (! $isToday && $hasAfternoonIn !== $hasAfternoonOut) {
                throw ValidationException::withMessages([
                    $hasAfternoonIn ? 'afternoonOut' : 'afternoonIn' => 'Enter both afternoon time-in and time-out for past dates.',
                ]);
            }
            if ($hasAfternoonOut && ! $hasAfternoonIn) {
                throw ValidationException::withMessages([
                    'afternoonIn' => 'Afternoon time-in is required before afternoon time-out.',
                ]);
            }
            if ($hasAfternoonIn && $hasAfternoonOut && $times['afternoonOut'] <= $times['afternoonIn']) {
                throw ValidationException::withMessages([
                    'afternoonOut' => 'Afternoon time-out must be later than afternoon time-in.',
                ]);
            }
            if ($hasEveningIn && $hasEveningOut && $times['eveningOut'] <= $times['eveningIn']) {
                throw ValidationException::withMessages([
                    'eveningOut' => 'Evening time-out must be later than evening time-in.',
                ]);
            }
            if (
                $employee->work_shift === 'late'
                && $hasAfternoonOut
                && $hasEveningIn
                && $times['eveningIn'] !== $times['afternoonOut']
            ) {
                throw ValidationException::withMessages([
                    'eveningIn' => 'Evening time-in must match the afternoon time-out for the late shift.',
                ]);
            }

            $morningClockIn = $hasMorningIn
                ? $this->scheduleTimestamp($validated['date'], $times['morningIn'])
                : null;
            $morningClockOut = $hasMorningOut
                ? $this->scheduleTimestamp($validated['date'], $times['morningOut'])
                : null;
            $afternoonClockIn = $hasAfternoonIn
                ? $this->scheduleTimestamp($validated['date'], $times['afternoonIn'])
                : null;
            $afternoonClockOut = $hasAfternoonOut
                ? $this->scheduleTimestamp($validated['date'], $times['afternoonOut'])
                : null;
            $eveningClockIn = $hasEveningIn
                ? $this->scheduleTimestamp($validated['date'], $times['eveningIn'])
                : null;
            $eveningClockOut = $hasEveningOut
                ? $this->scheduleTimestamp($validated['date'], $times['eveningOut'])
                : null;

            $attendance = $existingEntry ?? new AttendanceSession;
            $attendance->fill([
                'user_id' => $employee->id,
                'work_date' => $validated['date'],
                'clock_in' => $morningClockIn
                    ?? $afternoonClockIn
                    ?? $eveningClockIn
                    ?? $morningClockOut
                    ?? $afternoonClockOut
                    ?? $eveningClockOut,
                'clock_out' => $eveningClockOut ?? $afternoonClockOut ?? $morningClockOut,
                'morning_clock_in' => $morningClockIn,
                'morning_clock_out' => $morningClockOut,
                'afternoon_clock_in' => $afternoonClockIn,
                'afternoon_clock_out' => $afternoonClockOut,
                'evening_clock_in' => $eveningClockIn,
                'evening_clock_out' => $eveningClockOut,
            ]);
            $attendance->save();

            return $attendance;
        });
        $entry->load('user:id,name,email,profile_photo_path,role,work_shift');

        return response()->json([
            'entry' => $this->entryData($entry, AttendanceSetting::query()->findOrFail(1)),
            'message' => $entry->wasRecentlyCreated ? 'Attendance recorded.' : 'Attendance updated.',
        ], $entry->wasRecentlyCreated ? 201 : 200);
    }

    public function updateManualAttendance(Request $request, AttendanceSession $attendance): JsonResponse
    {
        $scheduleTimezone = config('app.work_schedule_timezone');
        $validated = $request->validate([
            'employeeId' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query->where('role', 'employee')),
            ],
            'studentId' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query->where('role', 'student')),
            ],
            'date' => [
                'required',
                'date_format:Y-m-d',
                function (string $attribute, mixed $value, \Closure $fail) use ($scheduleTimezone): void {
                    if ($value > CarbonImmutable::now($scheduleTimezone)->toDateString()) {
                        $fail('Attendance cannot be entered for a future date.');
                    }
                },
            ],
            'morningIn' => ['nullable', 'date_format:H:i'],
            'morningOut' => ['nullable', 'date_format:H:i'],
            'afternoonIn' => ['nullable', 'date_format:H:i'],
            'afternoonOut' => ['nullable', 'date_format:H:i'],
            'eveningIn' => ['nullable', 'date_format:H:i'],
            'eveningOut' => ['nullable', 'date_format:H:i'],
        ]);
        $hasEmployeeId = isset($validated['employeeId']);
        $hasStudentId = isset($validated['studentId']);
        if ($hasEmployeeId === $hasStudentId) {
            throw ValidationException::withMessages([
                'studentId' => 'Choose exactly one employee or student for this attendance record.',
            ]);
        }
        $targetRole = $hasStudentId ? 'student' : 'employee';
        $targetField = $hasStudentId ? 'studentId' : 'employeeId';
        $targetUserId = $validated[$hasStudentId ? 'studentId' : 'employeeId'];
        $attendanceOwnerRole = User::query()
            ->whereKey($attendance->user_id)
            ->value('role');
        if ($attendanceOwnerRole !== $targetRole) {
            throw ValidationException::withMessages([
                $targetField => 'The selected account must have the same role as this attendance record.',
            ]);
        }

        $updatedAttendance = DB::transaction(function () use (
            $attendance,
            $validated,
            $scheduleTimezone,
            $targetRole,
            $targetUserId,
            $targetField
        ): AttendanceSession {
            $lockedAttendance = AttendanceSession::query()
                ->lockForUpdate()
                ->findOrFail($attendance->id);
            $lockedOwner = User::query()
                ->lockForUpdate()
                ->findOrFail($lockedAttendance->user_id);
            if ($lockedOwner->role !== $targetRole) {
                throw ValidationException::withMessages([
                    $targetField => 'The selected account must have the same role as this attendance record.',
                ]);
            }
            $targetUser = User::query()
                ->where('role', $targetRole)
                ->lockForUpdate()
                ->findOrFail($targetUserId);
            $timeColumns = [
                'morningIn' => 'morning_clock_in',
                'morningOut' => 'morning_clock_out',
                'afternoonIn' => 'afternoon_clock_in',
                'afternoonOut' => 'afternoon_clock_out',
                'eveningIn' => 'evening_clock_in',
                'eveningOut' => 'evening_clock_out',
            ];
            $times = [];
            foreach ($timeColumns as $field => $column) {
                $existingTime = $lockedAttendance->{$column};
                $times[$field] = array_key_exists($field, $validated)
                    ? $validated[$field]
                    : ($existingTime?->setTimezone($scheduleTimezone)->format('H:i'));
            }
            $employeeShift = $targetRole === 'employee' ? $targetUser->work_shift : null;
            if (
                $employeeShift === 'late'
                && ! array_key_exists('eveningIn', $validated)
                && $times['eveningIn'] === null
                && $times['afternoonOut'] !== null
            ) {
                $times['eveningIn'] = $times['afternoonOut'];
            }

            if (
                $times['morningIn'] === null
                && $times['morningOut'] === null
                && $times['afternoonIn'] === null
                && $times['afternoonOut'] === null
                && $times['eveningIn'] === null
                && $times['eveningOut'] === null
            ) {
                throw ValidationException::withMessages([
                    'morningIn' => 'Enter at least one attendance time.',
                ]);
            }

            if (
                $times['afternoonIn'] !== null
                && $times['afternoonOut'] !== null
                && $times['afternoonOut'] <= $times['afternoonIn']
            ) {
                throw ValidationException::withMessages([
                    'afternoonOut' => 'Afternoon time-out must be later than afternoon time-in.',
                ]);
            }
            if (
                $times['eveningIn'] !== null
                && $times['eveningOut'] !== null
                && $times['eveningOut'] <= $times['eveningIn']
            ) {
                throw ValidationException::withMessages([
                    'eveningOut' => 'Evening time-out must be later than evening time-in.',
                ]);
            }
            if (
                $employeeShift === 'late'
                && $times['afternoonOut'] !== null
                && $times['eveningIn'] !== null
                && $times['eveningIn'] !== $times['afternoonOut']
            ) {
                throw ValidationException::withMessages([
                    'eveningIn' => 'Evening time-in must match the afternoon time-out for the late shift.',
                ]);
            }

            if (AttendanceSession::query()
                ->where('user_id', $targetUser->id)
                ->whereDate('work_date', $validated['date'])
                ->where('id', '!=', $lockedAttendance->id)
                ->exists()) {
                throw ValidationException::withMessages([
                    'date' => 'Attendance already exists for this user and date.',
                ]);
            }

            $morningClockIn = $times['morningIn'] !== null
                ? $this->scheduleTimestamp($validated['date'], $times['morningIn'])
                : null;
            $morningClockOut = $times['morningOut'] !== null
                ? $this->scheduleTimestamp($validated['date'], $times['morningOut'])
                : null;
            $afternoonClockIn = $times['afternoonIn'] !== null
                ? $this->scheduleTimestamp($validated['date'], $times['afternoonIn'])
                : null;
            $afternoonClockOut = $times['afternoonOut'] !== null
                ? $this->scheduleTimestamp($validated['date'], $times['afternoonOut'])
                : null;
            $eveningClockIn = $times['eveningIn'] !== null
                ? $this->scheduleTimestamp($validated['date'], $times['eveningIn'])
                : null;
            $eveningClockOut = $times['eveningOut'] !== null
                ? $this->scheduleTimestamp($validated['date'], $times['eveningOut'])
                : null;

            $lockedAttendance->fill([
                'user_id' => $targetUser->id,
                'work_date' => $validated['date'],
                'clock_in' => $morningClockIn
                    ?? $afternoonClockIn
                    ?? $eveningClockIn
                    ?? $morningClockOut
                    ?? $afternoonClockOut
                    ?? $eveningClockOut,
                'clock_out' => $eveningClockOut ?? $afternoonClockOut ?? $morningClockOut,
                'morning_clock_in' => $morningClockIn,
                'morning_clock_out' => $morningClockOut,
                'afternoon_clock_in' => $afternoonClockIn,
                'afternoon_clock_out' => $afternoonClockOut,
                'evening_clock_in' => $eveningClockIn,
                'evening_clock_out' => $eveningClockOut,
            ]);
            $lockedAttendance->save();

            return $lockedAttendance;
        });
        $updatedAttendance->load('user:id,name,email,profile_photo_path,role,work_shift');

        return response()->json([
            'entry' => $this->entryData($updatedAttendance, AttendanceSetting::query()->findOrFail(1)),
            'message' => 'Attendance updated.',
        ]);
    }

    private function scheduleTimestamp(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse(
            "{$date} {$time}",
            config('app.work_schedule_timezone')
        )->setTimezone(config('app.timezone'));
    }

    private function userData(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'createdAt' => $user->created_at?->toIso8601String(),
            'employmentStartDate' => $this->employmentStartDate($user)?->toDateString(),
            'courseId' => $user->course_id,
            'courseName' => $user->course?->name,
            'teacherId' => $user->teacher_id,
            'teacherName' => $user->teacher?->name,
            'position' => $user->position,
            'workShift' => $user->work_shift ?? 'day',
            'dayOffWeekday' => $user->day_off_weekday,
            'dailyRate' => number_format((float) $user->daily_rate, 2, '.', ''),
            'monthlySalary' => number_format((float) $user->monthly_salary, 2, '.', ''),
            'profilePhotoUrl' => $this->profilePhotoUrl($user->profile_photo_path),
        ];
    }

    private function profilePhotoUrl(?string $path): ?string
    {
        return $path
            ? route('profile-photos.show', ['filename' => basename($path)])
            : null;
    }

    private function ensureProfileComplete(User $user): void
    {
        if ($user->role === 'student' && (! $user->course_id || ! $user->teacher_id)) {
            throw ValidationException::withMessages([
                'profile' => 'Choose a course and teacher before recording attendance.',
            ]);
        }
    }

    private function attendanceSettingsData(AttendanceSetting $settings): array
    {
        return [
            'morningStartTime' => substr($settings->morning_start_time, 0, 5),
            'afternoonStartTime' => substr($settings->afternoon_start_time, 0, 5),
            'eveningStartTime' => substr($settings->evening_start_time, 0, 5),
            'morningLateTime' => substr($settings->morning_late_time, 0, 5),
            'afternoonLateTime' => substr($settings->afternoon_late_time, 0, 5),
            'dailyRate' => number_format((float) $settings->daily_rate, 2, '.', ''),
            'deductionPerMinute' => number_format((float) $settings->deduction_per_minute, 2, '.', ''),
        ];
    }

    private function isLegacyEveningAttendance(AttendanceSession $entry): bool
    {
        if (
            $entry->afternoon_clock_in
            || $entry->afternoon_clock_out
            || $entry->evening_clock_in
            || $entry->evening_clock_out
        ) {
            return false;
        }

        $clockIn = $entry->morning_clock_in ?? $entry->clock_in;
        if (! $clockIn) {
            return false;
        }

        return $this->scheduleDateTime($clockIn, config('app.work_schedule_timezone'))->hour >= 17;
    }

    private function entryData(AttendanceSession $entry, AttendanceSetting $settings): array
    {
        $scheduleTimezone = config('app.work_schedule_timezone');
        $isLegacyEvening = $this->isLegacyEveningAttendance($entry);
        $legacyEveningClockIn = $isLegacyEvening
            ? $this->scheduleDateTime($entry->morning_clock_in ?? $entry->clock_in, $scheduleTimezone)
            : null;
        $legacyEveningClockOut = $isLegacyEvening && ($entry->morning_clock_out ?? $entry->clock_out)
            ? $this->scheduleDateTime($entry->morning_clock_out ?? $entry->clock_out, $scheduleTimezone)
            : null;
        $afternoonClockIn = $entry->afternoon_clock_in
            ? $this->scheduleDateTime($entry->afternoon_clock_in, $scheduleTimezone)
            : null;
        $eveningClockIn = $entry->evening_clock_in
            ? $this->scheduleDateTime($entry->evening_clock_in, $scheduleTimezone)
            : $legacyEveningClockIn;
        $hasExplicitPeriodClockOut = $entry->morning_clock_out
            || $entry->afternoon_clock_out
            || $entry->evening_clock_out;
        $morningClockIn = $isLegacyEvening
            ? null
            : ($entry->morning_clock_in
                ? $this->scheduleDateTime($entry->morning_clock_in, $scheduleTimezone)
                : ($afternoonClockIn || $eveningClockIn || $hasExplicitPeriodClockOut
                    ? null
                    : ($entry->clock_in
                        ? $this->scheduleDateTime($entry->clock_in, $scheduleTimezone)
                        : null)));
        $morningClockOut = $isLegacyEvening
            ? null
            : ($entry->morning_clock_out
                ?? ($afternoonClockIn
                    || $entry->afternoon_clock_out
                    || $eveningClockIn
                    || $entry->evening_clock_out
                    ? null
                    : $entry->clock_out));
        $afternoonClockOut = $entry->afternoon_clock_out;
        $morningClockOut = $morningClockOut
            ? $this->scheduleDateTime($morningClockOut, $scheduleTimezone)
            : null;
        $afternoonClockOut = $afternoonClockOut
            ? $this->scheduleDateTime($afternoonClockOut, $scheduleTimezone)
            : null;
        $eveningClockOut = $entry->evening_clock_out
            ? $this->scheduleDateTime($entry->evening_clock_out, $scheduleTimezone)
            : $legacyEveningClockOut;
        $morningLateTime = array_map('intval', explode(':', $settings->morning_late_time));
        $afternoonLateTime = array_map('intval', explode(':', $settings->afternoon_late_time));
        $eveningStartTime = array_map('intval', explode(':', $settings->evening_start_time));
        $workDate = CarbonImmutable::parse($entry->work_date->toDateString(), $scheduleTimezone);
        $morningLateCutoff = $workDate->setTime($morningLateTime[0], $morningLateTime[1]);
        $afternoonLateCutoff = $workDate->setTime($afternoonLateTime[0], $afternoonLateTime[1]);
        $eveningStart = $workDate->setTime($eveningStartTime[0], $eveningStartTime[1]);
        $overtimeClockOut = $eveningClockOut ?? $afternoonClockOut;
        if (! $overtimeClockOut && ! $afternoonClockIn && $eveningClockIn === null) {
            $overtimeClockOut = $morningClockOut;
        }
        $isLateShift = $entry->user->role === 'employee'
            && $entry->user->work_shift === 'late';
        $overtimeStart = $isLateShift ? $workDate->setTime(22, 0) : $eveningStart;
        if ($afternoonClockIn && $afternoonClockIn->greaterThan($overtimeStart)) {
            $overtimeStart = $afternoonClockIn;
        }
        if (
            $eveningClockIn
            && ! ($afternoonClockOut
                && $afternoonClockOut->greaterThanOrEqualTo($eveningStart)
                && $eveningClockIn->equalTo($afternoonClockOut))
            && $eveningClockIn->greaterThan($overtimeStart)
        ) {
            $overtimeStart = $eveningClockIn;
        }

        $overtimeMinutes = ($isLateShift ? $afternoonClockIn : $morningClockIn)
            && $overtimeClockOut
            && $overtimeClockOut->greaterThan($overtimeStart)
            ? intdiv($overtimeClockOut->getTimestamp() - $overtimeStart->getTimestamp(), 60)
            : 0;
        $finalClockOut = $eveningClockOut ?? $afternoonClockOut ?? $morningClockOut;
        $workStart = $this->attendanceWorkStart(
            $settings,
            $workDate,
            $morningClockIn,
            $morningClockOut,
            $afternoonClockIn,
            $afternoonClockOut,
            $eveningClockIn,
            $eveningClockOut,
        );
        $workedMinutes = $this->elapsedMinutes($workStart, $finalClockOut);
        $activePeriod = $morningClockIn && ! $morningClockOut
            ? 'morning'
            : ($afternoonClockIn && ! $afternoonClockOut
                && ! $eveningClockOut
                ? 'afternoon'
                : ($eveningClockIn && ! $eveningClockOut ? 'evening' : null));
        $morningLate = $morningClockIn !== null && ! $morningClockIn->lessThan($morningLateCutoff);
        $afternoonLate = $afternoonClockIn !== null && ! $afternoonClockIn->lessThan($afternoonLateCutoff);
        $lateData = $entry->user->role === 'employee'
            ? [
                'late' => $morningClockIn ? $morningLate : $afternoonLate,
                'morningLate' => $morningLate,
                'afternoonLate' => $afternoonLate,
            ]
            : [];

        return [
            'id' => $entry->id,
            'userId' => $entry->user_id,
            'name' => $entry->user->name,
            'email' => $entry->user->email,
            'profilePhotoUrl' => $this->profilePhotoUrl($entry->user->profile_photo_path),
            'date' => $entry->work_date->format('Y-m-d'),
            'morningClockIn' => $morningClockIn?->toIso8601String(),
            'morningClockOut' => $morningClockOut?->toIso8601String(),
            'afternoonClockIn' => $afternoonClockIn?->toIso8601String(),
            'afternoonClockOut' => $afternoonClockOut?->toIso8601String(),
            'eveningClockIn' => $eveningClockIn?->toIso8601String(),
            'eveningClockOut' => $eveningClockOut?->toIso8601String(),
            'clockIn' => ($morningClockIn ?? $afternoonClockIn ?? $eveningClockIn)?->toIso8601String(),
            'clockOut' => $eveningClockOut?->toIso8601String()
                ?? $afternoonClockOut?->toIso8601String()
                ?? $morningClockOut?->toIso8601String(),
            'active' => $activePeriod !== null,
            'activePeriod' => $activePeriod,
            'complete' => ($afternoonClockOut !== null
                    || (($afternoonClockIn !== null || $eveningClockIn !== null)
                        && $eveningClockOut !== null))
                && ($morningClockIn === null || $morningClockOut !== null)
                && ($afternoonClockIn === null
                    || $afternoonClockOut !== null
                    || $eveningClockOut !== null)
                && ($eveningClockIn === null || $eveningClockOut !== null),
            'halfDay' => $morningClockIn === null
                && ($afternoonClockIn !== null || $eveningClockIn !== null)
                && $workedMinutes < self::FULL_DAY_ATTENDANCE_MINUTES,
            ...$lateData,
            'workedMinutes' => $workedMinutes,
            'overtimeMinutes' => $overtimeMinutes,
        ];
    }

    private function scheduleDateTime(\DateTimeInterface|string $dateTime, string $timezone): CarbonImmutable
    {
        $dateTime = is_string($dateTime)
            ? CarbonImmutable::parse($dateTime, config('app.timezone'))
            : CarbonImmutable::instance($dateTime);

        return $dateTime->setTimezone($timezone);
    }
}
