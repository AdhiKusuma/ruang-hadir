<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AttendanceRequestController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\OfficeController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route(auth()->user()->isAdmin() ? 'admin.dashboard' : 'employee.dashboard')
        : redirect()->route('login');
});

Route::get('/login', [AuthController::class, 'create'])->name('login');
Route::post('/login/identify', [AuthController::class, 'identify'])->middleware('throttle:login-identify')->name('login.identify');
Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:login')->name('login.store');
Route::post('/passkey/login/options', [AuthController::class, 'passkeyLoginOptions'])->middleware('throttle:login')->name('passkey.login.options');
Route::post('/passkey/login', [AuthController::class, 'passkeyLogin'])->middleware('throttle:login')->name('passkey.login');
Route::post('/logout', [AuthController::class, 'destroy'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/login/confirmation', [AuthController::class, 'confirmation'])->name('login.confirmation');
    Route::post('/login/confirmation', [AuthController::class, 'verifyConfirmation'])->middleware('throttle:login')->name('login.confirmation.verify');
    Route::post('/login/confirmation/resend', [AuthController::class, 'resendConfirmationCode'])->middleware('throttle:login')->name('login.confirmation.resend');
    Route::post('/passkey/register/options', [AuthController::class, 'passkeyRegistrationOptions'])->name('passkey.register.options');
    Route::post('/passkey/register', [AuthController::class, 'passkeyRegistration'])->name('passkey.register');
    Route::get('/portal', [EmployeeController::class, 'dashboard'])->name('employee.dashboard');
    Route::post('/attendance', [EmployeeController::class, 'record'])->middleware('throttle:attendance')->name('attendance.store');
    Route::get('/face/status', [EmployeeController::class, 'faceStatus'])->middleware('throttle:face')->name('face.status');
    Route::post('/face/enroll', [EmployeeController::class, 'enrollFace'])->middleware('throttle:face')->name('face.enroll');
    Route::post('/face/verify', [EmployeeController::class, 'verifyFace'])->middleware('throttle:face')->name('face.verify');
    Route::post('/location/status', [EmployeeController::class, 'locationStatus'])->middleware('throttle:location-status')->name('location.status');
    Route::post('/requests', [EmployeeController::class, 'requestGeneral'])->name('employee.requests.general');
    Route::post('/requests/attendance-correction', [EmployeeController::class, 'requestCorrection'])->name('employee.requests.correction');

    Route::prefix('admin')->middleware('admin')->group(function () {
        Route::get('/', [AdminController::class, 'dashboard'])->name('admin.dashboard');
        Route::get('/employees', [AdminController::class, 'employees'])->name('admin.employees');
        Route::post('/employees/reset-attendance', [AdminController::class, 'resetAttendance'])->name('admin.employees.reset-attendance');
        Route::post('/employees/assign-office', [AdminController::class, 'assignOffice'])->name('admin.employees.assign-office');
        Route::get('/assignments', [AdminController::class, 'assignments'])->name('admin.assignments');
        Route::post('/assignments/office', [AdminController::class, 'assignOffice'])->name('admin.assignments.office');
        Route::get('/approvals', [AdminController::class, 'approvals'])->name('admin.approvals');
        Route::get('/reports', [AdminController::class, 'reports'])->name('admin.reports');
        Route::get('/offices', [OfficeController::class, 'index'])->name('admin.offices');
        Route::post('/offices', [OfficeController::class, 'store'])->name('admin.offices.store');
        Route::put('/offices/{office}', [OfficeController::class, 'update'])->name('admin.offices.update');
        Route::get('/export', [AdminController::class, 'export'])->name('admin.export');
        Route::post('/geofence', [AdminController::class, 'toggleGeofence'])->name('admin.geofence.toggle');
        Route::post('/requests/{attendanceRequest}/approve', [AttendanceRequestController::class, 'approve'])->name('admin.requests.approve');
        Route::post('/requests/{attendanceRequest}/reject', [AttendanceRequestController::class, 'reject'])->name('admin.requests.reject');
        Route::get('/imports', [ImportController::class, 'create'])->name('admin.imports.create');
        Route::post('/imports', [ImportController::class, 'store'])->name('admin.imports.store');
        Route::get('/imports/export', [ImportController::class, 'export'])->name('admin.imports.export');
        Route::get('/imports/template', [ImportController::class, 'template'])->name('admin.imports.template');
    });
});
