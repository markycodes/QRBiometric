<?php

use App\Http\Controllers\AttendanceController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'attendance')->name('login');
Route::get('/profile-photos/{filename}', [AttendanceController::class, 'profilePhoto'])
    ->where('filename', '[A-Za-z0-9._-]+')
    ->name('profile-photos.show');

Route::prefix('api')->name('api.')->group(function () {
    Route::post('/auth/register', [AttendanceController::class, 'register'])->middleware('throttle:registration');
    Route::post('/auth/login', [AttendanceController::class, 'login'])->middleware('throttle:10,15');
    Route::post('/auth/password/email', [AttendanceController::class, 'sendPasswordResetLink'])
        ->middleware('throttle:30,1');
    Route::post('/auth/password/reset', [AttendanceController::class, 'resetPassword'])
        ->middleware('throttle:10,1');

    Route::middleware('auth')->group(function () {
        Route::get('/auth/me', [AttendanceController::class, 'me']);
        Route::post('/auth/logout', [AttendanceController::class, 'logout']);
        Route::get('/profile', [AttendanceController::class, 'profile']);
        Route::post('/profile', [AttendanceController::class, 'updateProfile'])
            ->middleware('throttle:10,1');
        Route::put('/profile/password', [AttendanceController::class, 'updatePassword'])
            ->middleware('throttle:5,1');
        Route::get('/courses', [AttendanceController::class, 'courses']);
        Route::get('/teachers', [AttendanceController::class, 'teachers']);
        Route::get('/attendance', [AttendanceController::class, 'myAttendance']);
        Route::get('/attendance/salary', [AttendanceController::class, 'myMonthlySalary']);
        Route::post('/attendance/scan-qr', [AttendanceController::class, 'scanAttendanceQr']);

        Route::prefix('admin')->middleware('admin')->group(function () {
            Route::get('/overview', [AttendanceController::class, 'adminOverview']);
            Route::get('/attendance/settings', [AttendanceController::class, 'attendanceSettings']);
            Route::put('/attendance/settings', [AttendanceController::class, 'updateAttendanceSettings']);
            Route::get('/payroll', [AttendanceController::class, 'adminPayroll']);
            Route::get('/employees', [AttendanceController::class, 'employees']);
            Route::post('/employees', [AttendanceController::class, 'createEmployee'])
                ->middleware('throttle:10,1');
            Route::put('/employees/{user}/schedule', [AttendanceController::class, 'updateEmployeeSchedule']);
            Route::put('/employees/{user}/payroll', [AttendanceController::class, 'updateEmployeePayroll']);
            Route::put('/employees/{user}/payroll-items', [AttendanceController::class, 'updateMonthlyPayrollItems'])
                ->middleware('throttle:30,1');
            Route::get('/students', [AttendanceController::class, 'students']);
            Route::post('/teachers', [AttendanceController::class, 'createTeacher'])
                ->middleware('throttle:10,1');
            Route::delete('/teachers/{teacher}', [AttendanceController::class, 'deleteTeacher']);
            Route::post('/courses', [AttendanceController::class, 'createCourse'])
                ->middleware('throttle:10,1');
            Route::delete('/courses/{course}', [AttendanceController::class, 'deleteCourse']);
            Route::get('/attendance', [AttendanceController::class, 'allAttendance']);
            Route::post('/attendance/manual', [AttendanceController::class, 'createManualAttendance'])
                ->middleware('throttle:120,1');
            Route::put('/attendance/{attendance}', [AttendanceController::class, 'updateManualAttendance'])
                ->middleware('throttle:120,1');
            Route::post('/attendance/qr-challenge', [AttendanceController::class, 'createQrChallenge'])
                ->middleware('throttle:30,1');
            Route::get('/attendance/kiosk-scans', [AttendanceController::class, 'recentKioskAttendanceScans'])
                ->middleware('throttle:120,1');
            Route::post('/attendance/close-kiosk', [AttendanceController::class, 'closeKiosk']);
        });
    });
});
