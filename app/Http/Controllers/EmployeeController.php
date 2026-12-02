<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class EmployeeController extends Controller
{
    public function __construct(private readonly AttendanceService $attendance)
    {
    }

    public function dashboard(Request $request): View
    {
        $date = Carbon::parse($request->string('date')->toString() ?: now(), config('attendance.timezone'));

        return view('employee.dashboard', [
            'state' => $this->attendance->state($request->user(), $date),
            'geofenceEnabled' => $this->attendance->geofenceEnabled(),
            'radius' => config('attendance.default_radius_m'),
            'requests' => AttendanceRequest::query()
                ->where('employee_id', $request->user()->employee_id)
                ->latest('submitted_at')
                ->limit(10)
                ->get(),
        ]);
    }

    public function record(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:CHECK_IN,CHECK_OUT'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        try {
            $this->attendance->record(
                $request->user(),
                $validated['action'],
                (float) $validated['latitude'],
                (float) $validated['longitude'],
                isset($validated['accuracy_m']) ? (float) $validated['accuracy_m'] : null,
                $request->userAgent(),
            );
        } catch (Throwable $error) {
            return back()->withErrors(['attendance' => $error->getMessage()]);
        }

        return back()->with('success', 'Absensi berhasil dicatat.');
    }

    public function requestCorrection(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'attendance_date' => ['required', 'date'],
            'correction_action' => ['required', 'in:CHECK_IN,CHECK_OUT,BOTH'],
            'correction_time_in' => ['nullable', 'date_format:H:i'],
            'correction_time_out' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:2000'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:1024'],
        ]);

        $path = $request->file('attachment')?->store('attendance-requests');
        AttendanceRequest::create([
            'request_id' => (string) str()->uuid(),
            'submitted_at' => now(config('attendance.timezone')),
            'attendance_date' => $validated['attendance_date'],
            'employee_id' => $request->user()->employee_id,
            'employee_name' => $request->user()->name,
            'department' => $request->user()->department,
            'request_type' => 'ATTENDANCE_ERROR',
            'correction_action' => $validated['correction_action'],
            'correction_time_in' => $validated['correction_time_in'] ?? null,
            'correction_time_out' => $validated['correction_time_out'] ?? null,
            'reason' => $validated['reason'],
            'attachment_path' => $path,
            'status' => 'PENDING',
        ]);

        return back()->with('success', 'Pengajuan koreksi absensi dikirim untuk ditinjau admin.');
    }
}
