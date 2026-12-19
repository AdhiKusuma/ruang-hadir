<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AttendanceRequestController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\OfficeController;
use App\Http\Middleware\PreventBrowserCache;
use App\Http\Middleware\RecordAdminAudit;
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
// A direct navigation or browser reload must never perform a logout.
Route::get('/logout', fn () => redirect('/'));
Route::post('/logout', [AuthController::class, 'destroy'])->middleware('auth')->name('logout');

Route::middleware(['auth', 'session.lifetime', PreventBrowserCache::class])->group(function () {
    Route::get('/login/confirmation', [AuthController::class, 'confirmation'])->name('login.confirmation');
    Route::post('/login/confirmation', [AuthController::class, 'verifyConfirmation'])->middleware('throttle:login')->name('login.confirmation.verify');
    Route::post('/login/confirmation/resend', [AuthController::class, 'resendConfirmationCode'])->middleware('throttle:login')->name('login.confirmation.resend');
    Route::post('/passkey/register/options', [AuthController::class, 'passkeyRegistrationOptions'])->name('passkey.register.options');
    Route::post('/passkey/register', [AuthController::class, 'passkeyRegistration'])->name('passkey.register');
    Route::get('/portal', [EmployeeController::class, 'dashboard'])->name('employee.dashboard');
    Route::post('/notifications/{kind}/{id}/read', [EmployeeController::class, 'readNotification'])->whereNumber('id')->name('employee.notifications.read');
    Route::get('/documents/{document}/download', [EmployeeController::class, 'downloadDocument'])->name('employee.documents.download');
    Route::post('/attendance', [EmployeeController::class, 'record'])->middleware('throttle:attendance')->name('attendance.store');
    Route::get('/face/status', [EmployeeController::class, 'faceStatus'])->middleware('throttle:face')->name('face.status');
    Route::post('/face/enroll', [EmployeeController::class, 'enrollFace'])->middleware('throttle:face')->name('face.enroll');
    Route::post('/face/verify', [EmployeeController::class, 'verifyFace'])->middleware('throttle:face')->name('face.verify');
    Route::post('/location/status', [EmployeeController::class, 'locationStatus'])->middleware('throttle:location-status')->name('location.status');
    Route::post('/requests', [EmployeeController::class, 'requestGeneral'])->name('employee.requests.general');
    Route::patch('/requests/{attendanceRequest}', [EmployeeController::class, 'updateRequest'])->name('employee.requests.update');
    Route::post('/requests/attendance-correction', [EmployeeController::class, 'requestCorrection'])->name('employee.requests.correction');

    Route::prefix('admin')->middleware(['admin', RecordAdminAudit::class])->group(function () {
        Route::get('/', [AdminController::class, 'dashboard'])->name('admin.dashboard');
        Route::get('/employees', [AdminController::class, 'employees'])->name('admin.employees');
        Route::delete('/employees/{user}/face', [AdminController::class, 'deleteFace'])->name('admin.employees.face.delete');
        Route::post('/employees/reset-attendance', [AdminController::class, 'resetAttendance'])->name('admin.employees.reset-attendance');
        Route::post('/employees/assign-office', [AdminController::class, 'assignOffice'])->name('admin.employees.assign-office');
        Route::get('/assignments', [AdminController::class, 'assignments'])->name('admin.assignments');
        Route::post('/assignments/office', [AdminController::class, 'assignOffice'])->name('admin.assignments.office');
        Route::get('/approvals', [AdminController::class, 'approvals'])->name('admin.approvals');
        Route::get('/attendance', [AdminController::class, 'attendance'])->name('admin.attendance');
        Route::get('/attendance/export', [AdminController::class, 'attendanceExport'])->name('admin.attendance.export');
        Route::middleware('global-admin')->group(function () {
            Route::get('/audit-logs', [AdminController::class, 'auditLogs'])->name('admin.audit-logs');
            Route::get('/users', [AdminController::class, 'users'])->name('admin.users');
            Route::post('/users', [AdminController::class, 'storeUser'])->name('admin.users.store');
            Route::patch('/users/{user}/active', [AdminController::class, 'toggleUser'])->name('admin.users.toggle');
            Route::patch('/users/{user}', [AdminController::class, 'updateUser'])->name('admin.users.update');
            Route::delete('/users/{user}', [AdminController::class, 'deleteUser'])->name('admin.users.delete');
            Route::post('/users/{user}/password', [AdminController::class, 'resetUserPassword'])->name('admin.users.password');
            Route::get('/settings', [AdminController::class, 'settings'])->name('admin.settings');
            Route::put('/settings', [AdminController::class, 'updateSettings'])->name('admin.settings.update');
            Route::get('/schedules', [AdminController::class, 'schedules'])->name('admin.schedules');
            Route::post('/schedules', [AdminController::class, 'storeSchedule'])->name('admin.schedules.store');
            Route::post('/holidays', [AdminController::class, 'storeHoliday'])->name('admin.holidays.store');
            Route::delete('/holidays/{holiday}', [AdminController::class, 'deleteHoliday'])->name('admin.holidays.delete');
            Route::get('/leave-types', [AdminController::class, 'leaveTypes'])->name('admin.leave-types');
            Route::post('/leave-types', [AdminController::class, 'storeLeaveType'])->name('admin.leave-types.store');
            Route::put('/leave-types/{leaveType}', [AdminController::class, 'updateLeaveType'])->name('admin.leave-types.update');
            Route::patch('/leave-types/{leaveType}/status', [AdminController::class, 'toggleLeaveType'])->name('admin.leave-types.status');
            Route::delete('/leave-types/{leaveType}', [AdminController::class, 'deleteLeaveType'])->name('admin.leave-types.delete');
            Route::get('/documents', [AdminController::class, 'documents'])->name('admin.documents');
            Route::post('/documents', [AdminController::class, 'storeDocument'])->name('admin.documents.store');
            Route::get('/documents/{document}/download', [AdminController::class, 'downloadDocument'])->name('admin.documents.download');
            Route::post('/announcements', [AdminController::class, 'storeAnnouncement'])->name('admin.announcements.store');
            Route::patch('/announcements/{announcement}', [AdminController::class, 'updateAnnouncement'])->name('admin.announcements.update');
            Route::delete('/announcements/{announcement}', [AdminController::class, 'deleteAnnouncement'])->name('admin.announcements.delete');
        });
        Route::get('/claims', [AdminController::class, 'claims'])->name('admin.claims');
        Route::get('/overtime', [AdminController::class, 'overtime'])->name('admin.overtime');
        Route::middleware('global-admin')->group(function () {
            Route::get('/offices', [OfficeController::class, 'index'])->name('admin.offices');
            Route::post('/offices', [OfficeController::class, 'store'])->name('admin.offices.store');
            Route::put('/offices/{office}', [OfficeController::class, 'update'])->name('admin.offices.update');
            Route::get('/export', [AdminController::class, 'export'])->name('admin.export');
            Route::post('/geofence', [AdminController::class, 'toggleGeofence'])->name('admin.geofence.toggle');
        });
        Route::post('/requests/{attendanceRequest}/approve', [AttendanceRequestController::class, 'approve'])->name('admin.requests.approve');
        Route::post('/requests/approve-all', [AttendanceRequestController::class, 'approveAll'])->name('admin.requests.approve-all');
        Route::post('/requests/{attendanceRequest}/reject', [AttendanceRequestController::class, 'reject'])->name('admin.requests.reject');
        Route::get('/requests/{attendanceRequest}/attachment', [AttendanceRequestController::class, 'downloadAttachment'])->name('admin.requests.attachment');
        Route::middleware('global-admin')->group(function () {
            Route::get('/imports', [ImportController::class, 'create'])->name('admin.imports.create');
            Route::post('/imports', [ImportController::class, 'store'])->name('admin.imports.store');
            Route::get('/imports/export', [ImportController::class, 'export'])->name('admin.imports.export');
            Route::get('/imports/template', [ImportController::class, 'template'])->name('admin.imports.template');
        });
    });
});
