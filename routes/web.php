<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AttendanceRequestController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\ImportController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route(auth()->user()->isAdmin() ? 'admin.dashboard' : 'employee.dashboard')
        : redirect()->route('login');
});

Route::get('/login', [AuthController::class, 'create'])->name('login');
Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:login')->name('login.store');
Route::post('/passkey/login/options', [AuthController::class, 'passkeyLoginOptions'])->middleware('throttle:login')->name('passkey.login.options');
Route::post('/passkey/login', [AuthController::class, 'passkeyLogin'])->middleware('throttle:login')->name('passkey.login');
Route::post('/logout', [AuthController::class, 'destroy'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/login/confirmation', [AuthController::class, 'confirmation'])->name('login.confirmation');
    Route::post('/passkey/register/options', [AuthController::class, 'passkeyRegistrationOptions'])->name('passkey.register.options');
    Route::post('/passkey/register', [AuthController::class, 'passkeyRegistration'])->name('passkey.register');
    Route::get('/portal', [EmployeeController::class, 'dashboard'])->name('employee.dashboard');
    Route::post('/attendance', [EmployeeController::class, 'record'])->middleware('throttle:attendance')->name('attendance.store');
    Route::post('/requests', [EmployeeController::class, 'requestGeneral'])->name('employee.requests.general');
    Route::post('/requests/attendance-correction', [EmployeeController::class, 'requestCorrection'])->name('employee.requests.correction');

    Route::prefix('admin')->middleware('admin')->group(function () {
        Route::get('/', [AdminController::class, 'dashboard'])->name('admin.dashboard');
        Route::get('/export', [AdminController::class, 'export'])->name('admin.export');
        Route::post('/geofence', [AdminController::class, 'toggleGeofence'])->name('admin.geofence.toggle');
        Route::post('/requests/{attendanceRequest}/approve', [AttendanceRequestController::class, 'approve'])->name('admin.requests.approve');
        Route::post('/requests/{attendanceRequest}/reject', [AttendanceRequestController::class, 'reject'])->name('admin.requests.reject');
        Route::get('/imports', [ImportController::class, 'create'])->name('admin.imports.create');
        Route::post('/imports', [ImportController::class, 'store'])->name('admin.imports.store');
    });
});
