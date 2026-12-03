<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
use App\Services\AttendanceFactService;
use App\Services\AttendanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

class AttendanceRequestController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceFactService $facts,
    )
    {
    }

    public function approve(Request $request, AttendanceRequest $attendanceRequest): RedirectResponse
    {
        abort_unless($attendanceRequest->status === 'PENDING', 409, 'Pengajuan sudah diproses.');

        try {
            if ($attendanceRequest->request_type === 'ATTENDANCE_ERROR') {
                $this->attendance->applyCorrection($attendanceRequest);
            }
            $attendanceRequest->update([
                'status' => 'APPROVED',
                'admin_note' => $request->string('admin_note')->toString() ?: null,
                'reviewed_at' => now(config('attendance.timezone')),
                'reviewed_by' => $request->user()->id,
            ]);
            if ($attendanceRequest->request_type !== 'ATTENDANCE_ERROR') {
                $this->facts->refreshEmployeeDateSafely($attendanceRequest->employee_id, $attendanceRequest->attendance_date);
            }
        } catch (Throwable $error) {
            return back()->withErrors(['request' => $error->getMessage()]);
        }

        return back()->with('success', 'Pengajuan disetujui.');
    }

    public function reject(Request $request, AttendanceRequest $attendanceRequest): RedirectResponse
    {
        abort_unless($attendanceRequest->status === 'PENDING', 409, 'Pengajuan sudah diproses.');
        $validated = $request->validate(['admin_note' => ['required', 'string', 'max:500']]);
        $attendanceRequest->update([
            'status' => 'REJECTED',
            'admin_note' => $validated['admin_note'],
            'reviewed_at' => now(config('attendance.timezone')),
            'reviewed_by' => $request->user()->id,
        ]);

        return back()->with('success', 'Pengajuan ditolak.');
    }
}
