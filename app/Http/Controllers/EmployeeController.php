<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
use App\Models\Attendance;
use App\Services\AttendanceService;
use App\Services\FaceRecognitionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class EmployeeController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly FaceRecognitionService $faces,
    )
    {
    }

    public function dashboard(Request $request): View
    {
        $date = Carbon::parse($request->string('date')->toString() ?: now(), config('attendance.timezone'));
        $assignedOffice = $request->user()->assignedOffice;

        return view('employee.dashboard', [
            'state' => $this->attendance->state($request->user(), $date),
            'schedule' => $this->attendance->scheduleFor($date),
            'scheduleLabel' => $this->attendance->scheduleLabelFor($date),
            'geofenceEnabled' => $this->attendance->geofenceEnabled(),
            'radius' => $assignedOffice?->radius_m ?: config('attendance.default_radius_m'),
            // Admin accounts do not use the employee attendance flow and do not need face enrollment.
            'faceEnrolled' => $request->user()->isAdmin() || $this->faces->isEnrolled($request->user()),
            'faceRequired' => !$request->user()->isAdmin(),
            'faceMatchThreshold' => $this->faces->threshold(),
            'officeName' => $assignedOffice?->office_name ?: ($request->user()->branch ?: 'Kantor belum dipetakan'),
            'history' => Attendance::query()
                ->visibleTo($request->user())
                ->whereBetween('attendance_date', [
                    $date->copy()->subDays(60)->toDateString(),
                    $date->toDateString(),
                ])
                ->orderByDesc('attendance_date')
                ->orderBy('action')
                ->get(),
            'requests' => AttendanceRequest::query()
                ->visibleTo($request->user())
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
            'face_capture' => ['nullable', 'string', 'max:1200000'],
        ]);

        try {
            $attendance = $this->attendance->record(
                $request->user(),
                $validated['action'],
                (float) $validated['latitude'],
                (float) $validated['longitude'],
                isset($validated['accuracy_m']) ? (float) $validated['accuracy_m'] : null,
                $request->userAgent(),
                (string) ($validated['face_capture'] ?? ''),
            );
        } catch (Throwable $error) {
            return back()->withErrors(['attendance' => $error->getMessage()]);
        }

        $message = 'Absensi berhasil dicatat.';
        if ($attendance->face_score !== null) {
            $message .= sprintf(' Kecocokan wajah %.2f%%.', (float) $attendance->face_score);
        }

        return back()->with('success', $message);
    }

    public function faceStatus(Request $request): JsonResponse
    {
        return response()->json([
            'enrolled' => $this->faces->isEnrolled($request->user()),
            'threshold' => $this->faces->threshold(),
            'model_version' => FaceRecognitionService::MODEL_VERSION,
            'engine_available' => $this->faces->engineAvailable(),
        ]);
    }

    public function verifyFace(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'capture' => ['required', 'string', 'max:1200000'],
        ]);

        try {
            $result = $this->faces->verify($request->user(), $validated['capture'], false);
        } catch (Throwable $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'score' => $result['score'],
            'threshold' => $result['threshold'],
            'model_version' => $result['model_version'],
        ]);
    }

    public function enrollFace(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'capture' => ['required', 'string', 'max:1200000'],
            'consent' => ['accepted'],
        ]);

        try {
            $profile = $this->faces->enroll(
                $request->user(),
                $validated['capture'],
                $request->boolean('consent'),
            );
        } catch (Throwable $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'enrolled' => true,
            'enrolled_at' => $profile->enrolled_at?->toIso8601String(),
        ], 201);
    }

    public function locationStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return response()->json($this->attendance->locationStatus(
            $request->user(),
            (float) $validated['latitude'],
            (float) $validated['longitude'],
        ));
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

    public function requestGeneral(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'request_type' => ['required', 'in:SAKIT,CUTI,DINAS_LUAR'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'max:2000'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:1024'],
        ]);

        $start = Carbon::parse($validated['start_date'], config('attendance.timezone'));
        $end = Carbon::parse($validated['end_date'], config('attendance.timezone'));
        $period = $start->isSameDay($end)
            ? 'Tanggal: ' . $start->format('d/m/Y')
            : 'Periode: ' . $start->format('d/m/Y') . ' s/d ' . $end->format('d/m/Y');
        $path = $request->file('attachment')?->store('attendance-requests');

        AttendanceRequest::create([
            'request_id' => (string) str()->uuid(),
            'submitted_at' => now(config('attendance.timezone')),
            'attendance_date' => $start->toDateString(),
            'employee_id' => $request->user()->employee_id,
            'employee_name' => $request->user()->name,
            'department' => $request->user()->department,
            'request_type' => $validated['request_type'],
            'reason' => $period . "\n\n" . $validated['reason'],
            'attachment_path' => $path,
            'status' => 'PENDING',
        ]);

        return back()->with('success', 'Pengajuan berhasil dikirim untuk ditinjau admin.');
    }
}
