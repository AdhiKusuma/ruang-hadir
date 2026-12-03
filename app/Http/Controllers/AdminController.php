<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
use App\Models\Attendance;
use App\Services\AdminReportService;
use App\Services\AttendanceService;
use App\Services\AttendanceFactService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AdminController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AdminReportService $reports,
        private readonly AttendanceFactService $facts,
    )
    {
    }

    public function dashboard(Request $request): View
    {
        return $this->renderDashboard($request, 'summary');
    }

    public function employees(Request $request): View
    {
        return $this->renderDashboard($request, 'employees');
    }

    public function approvals(Request $request): View
    {
        return $this->renderDashboard($request, 'approvals');
    }

    public function reports(Request $request): View
    {
        return $this->renderDashboard($request, 'reports');
    }

    private function renderDashboard(Request $request, string $activeAdminTab): View
    {
        $date = Carbon::parse($request->string('date')->toString() ?: now(), config('attendance.timezone'));
        $pendingCount = AttendanceRequest::query()->where('status', 'PENDING')->count();

        $baseData = [
            'date' => $date,
            'pendingCount' => $pendingCount,
            'activeAdminTab' => $activeAdminTab,
        ];

        if ($activeAdminTab === 'summary') {
            return view('admin.dashboard', $baseData + $this->summaryData($date));
        }

        if ($activeAdminTab === 'employees') {
            $allAttendanceRows = $this->reports->attendanceRows($date);
            $approvedLeaveQuery = AttendanceRequest::query()
                ->where('status', 'APPROVED')
                ->where('attendance_date', $date->toDateString())
                ->whereNotIn('request_type', ['ATTENDANCE_ERROR', 'OVERNIGHT']);

            return view('admin.dashboard', $baseData + [
                'employeeRows' => $allAttendanceRows,
                'employeeUnitCount' => $allAttendanceRows
                    ->map(fn (array $row) => trim((string) ($row['user']->department ?: 'Lainnya')))
                    ->filter()
                    ->unique()
                    ->count(),
                'approvedLeaveEmployeeIds' => $approvedLeaveQuery->pluck('employee_id')->map(fn ($id) => (string) $id)->all(),
                'schedule' => $this->attendance->scheduleFor($date),
            ]);
        }

        if ($activeAdminTab === 'approvals') {
            return view('admin.dashboard', $baseData + [
                'requests' => $this->pendingRequests($request),
                'approvalType' => strtoupper($request->string('approval_type')->toString()),
                'approvalCounts' => $this->approvalCounts(),
            ]);
        }

        $samplingRows = $this->reports->samplingRows()
            ->when($request->filled('sampling_search'), function (Collection $rows) use ($request) {
                $search = mb_strtolower(trim($request->string('sampling_search')->toString()));
                return $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['office_name']), $search));
            })
            ->when($request->filled('sampling_status'), function (Collection $rows) use ($request) {
                return $rows->where('status', $request->string('sampling_status')->toString());
            })
            ->values();

        return view('admin.dashboard', $baseData + [
            'samplingRows' => $this->paginateCollection($samplingRows, 10, 'sampling_page'),
        ]);
    }

    private function summaryData(Carbon $date): array
    {
        try {
            $factSummary = $this->facts->summaryForDate($date);
        } catch (Throwable $error) {
            report($error);
            $factSummary = null;
        }
        if ($factSummary !== null) {
            $schedule = $this->attendance->scheduleFor($date);

            return [
                'summary' => [
                    'activeEmployees' => $factSummary['activeEmployees'],
                    'checkedIn' => $factSummary['checkedIn'],
                    'checkedOut' => $factSummary['checkedOut'],
                ],
                'dashboardStats' => [
                    'present' => $factSummary['checkedIn'],
                    'on_time' => max(0, $factSummary['checkedIn'] - $factSummary['late']),
                    'late' => $factSummary['late'],
                    'leave' => $factSummary['leave'],
                    'absent' => $factSummary['absent'],
                    'average_late_minutes' => $factSummary['averageLateMinutes'],
                    'attendance_rate' => $factSummary['activeEmployees'] > 0
                        ? (int) round(($factSummary['checkedIn'] / $factSummary['activeEmployees']) * 100)
                        : 0,
                ],
                'arrivalBuckets' => $factSummary['arrivalBuckets'],
                'unitRows' => $factSummary['unitRows'],
                'activityRows' => Attendance::query()
                    ->with('office')
                    ->where('attendance_date', $date->toDateString())
                    ->where('action', 'CHECK_IN')
                    ->latest('logged_at')
                    ->limit(6)
                    ->get(),
                'approvalPreview' => AttendanceRequest::query()
                    ->where('status', 'PENDING')
                    ->latest('submitted_at')
                    ->limit(3)
                    ->get(),
                'geofenceEnabled' => $this->attendance->geofenceEnabled(),
                'schedule' => $schedule,
            ];
        }

        $allAttendanceRows = $this->reports->attendanceRows($date);
        $activeEmployees = $allAttendanceRows->count();
        $checkedIn = $allAttendanceRows->filter(fn (array $row) => $row['check_in'] !== null)->count();
        $checkedOut = $allAttendanceRows->filter(fn (array $row) => $row['check_out'] !== null)->count();
        $lateToday = $allAttendanceRows->where('arrival', 'late')->count();
        $onTimeToday = max(0, $checkedIn - $lateToday);
        $approvedLeave = AttendanceRequest::query()
            ->where('status', 'APPROVED')
            ->where('attendance_date', $date->toDateString())
            ->whereNotIn('request_type', ['ATTENDANCE_ERROR', 'OVERNIGHT'])
            ->count();
        $schedule = $this->attendance->scheduleFor($date);
        $cutoff = $date->copy()->setTimeFromTimeString($schedule['start'] ?? config('attendance.default_clock_in'));
        $lateMinutes = $allAttendanceRows
            ->filter(fn (array $row) => $row['arrival'] === 'late' && $row['check_in']?->logged_at)
            ->map(fn (array $row) => $row['check_in']->logged_at->greaterThan($cutoff) ? $cutoff->diffInMinutes($row['check_in']->logged_at) : 0);
        $averageLateMinutes = $lateMinutes->isNotEmpty() ? (int) round($lateMinutes->avg()) : 0;

        $arrivalStart = $schedule['start'] ?? config('attendance.default_clock_in');
        [$arrivalHour, $arrivalMinute] = array_map('intval', explode(':', $arrivalStart));
        $arrivalBuckets = collect(range(0, 13))->map(function (int $offset) use ($date, $allAttendanceRows, $arrivalHour, $arrivalMinute) {
            $minutes = $arrivalHour * 60 + $arrivalMinute + ($offset * 10);
            $start = $date->copy()->setTime(intdiv($minutes, 60), $minutes % 60);
            $end = $start->copy()->addMinutes(10);
            $rows = $allAttendanceRows->filter(function (array $row) use ($start, $end) {
                $loggedAt = $row['check_in']?->logged_at;
                return $loggedAt && $loggedAt->gte($start) && $loggedAt->lt($end);
            });

            return [
                'label' => $start->format('H.i'),
                'on_time' => $rows->whereIn('arrival', ['on_time', 'correction'])->count(),
                'late' => $rows->where('arrival', 'late')->count(),
            ];
        })->values();

        $unitRows = $allAttendanceRows
            ->groupBy(fn (array $row) => trim((string) ($row['user']->department ?: 'Lainnya')) ?: 'Lainnya')
            ->map(function (Collection $rows, string $unit) {
                $total = $rows->count();
                $checked = $rows->whereNotNull('check_in')->count();
                $late = $rows->where('arrival', 'late')->count();

                return [
                    'name' => $unit,
                    'percentage' => $total > 0 ? (int) round(($checked / $total) * 100) : 0,
                    'on_time_percentage' => $total > 0 ? (int) round((max(0, $checked - $late) / $total) * 100) : 0,
                    'late_percentage' => $total > 0 ? (int) round(($late / $total) * 100) : 0,
                ];
            })
            ->sortByDesc('percentage')
            ->take(6)
            ->values();

        return [
            'summary' => compact('activeEmployees', 'checkedIn', 'checkedOut'),
            'dashboardStats' => [
                'present' => $checkedIn,
                'on_time' => $onTimeToday,
                'late' => $lateToday,
                'leave' => $approvedLeave,
                'absent' => max(0, $activeEmployees - $checkedIn - $approvedLeave),
                'average_late_minutes' => $averageLateMinutes,
                'attendance_rate' => $activeEmployees > 0 ? (int) round(($checkedIn / $activeEmployees) * 100) : 0,
            ],
            'arrivalBuckets' => $arrivalBuckets,
            'unitRows' => $unitRows,
            'activityRows' => Attendance::query()
                ->with('office')
                ->where('attendance_date', $date->toDateString())
                ->where('action', 'CHECK_IN')
                ->latest('logged_at')
                ->limit(6)
                ->get(),
            'approvalPreview' => AttendanceRequest::query()
                ->where('status', 'PENDING')
                ->latest('submitted_at')
                ->limit(3)
                ->get(),
            'geofenceEnabled' => $this->attendance->geofenceEnabled(),
            'schedule' => $schedule,
        ];
    }

    private function pendingRequests(Request $request): LengthAwarePaginator
    {
        $search = trim($request->string('search')->toString());
        $requestType = strtoupper($request->string('approval_type')->toString() ?: $request->string('type')->toString());

        return AttendanceRequest::query()
            ->where('status', 'PENDING')
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $q->where('employee_name', 'like', '%' . $search . '%')
                    ->orWhere('employee_id', 'like', '%' . $search . '%')
                    ->orWhere('reason', 'like', '%' . $search . '%');
            }))
            ->when($request->filled('attendance_date'), fn ($query) => $query->where('attendance_date', $request->date('attendance_date')->toDateString()))
            ->when($request->filled('submitted_date'), fn ($query) => $query->whereDate('submitted_at', $request->date('submitted_date')))
            ->when(in_array($requestType, ['ATTENDANCE_ERROR', 'OVERNIGHT', 'SAKIT', 'CUTI', 'DINAS_LUAR'], true), fn ($query) => $query->where('request_type', $requestType))
            ->latest('submitted_at')
            ->paginate(10)
            ->withQueryString();
    }

    private function approvalCounts(): array
    {
        $counts = AttendanceRequest::query()
            ->where('status', 'PENDING')
            ->select('request_type')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('request_type')
            ->pluck('total', 'request_type')
            ->map(fn ($count) => (int) $count);

        return [
            'all' => $counts->sum(),
            'ATTENDANCE_ERROR' => $counts->get('ATTENDANCE_ERROR', 0),
            'OVERNIGHT' => $counts->get('OVERNIGHT', 0),
            'SAKIT' => $counts->get('SAKIT', 0),
            'CUTI' => $counts->get('CUTI', 0),
            'DINAS_LUAR' => $counts->get('DINAS_LUAR', 0),
        ];
    }

    public function toggleGeofence(Request $request): RedirectResponse
    {
        $this->attendance->setGeofenceEnabled($request->boolean('enabled'));

        return back()->with('success', $request->boolean('enabled') ? 'Radius diaktifkan.' : 'Radius dinonaktifkan. Lokasi tetap direkam.');
    }

    public function export(Request $request): StreamedResponse
    {
        $date = Carbon::parse($request->string('date')->toString() ?: now(), config('attendance.timezone'));
        $rows = $this->reports->attendanceRows($date);

        return response()->streamDownload(function () use ($rows, $date): void {
            $handle = fopen('php://output', 'wb');
            fputcsv($handle, ['Tanggal', 'ID pegawai', 'Nama', 'Kantor', 'Departemen', 'Status', 'Kedatangan', 'Masuk', 'Pulang'], ';');

            foreach ($rows as $row) {
                $user = $row['user'];
                fputcsv($handle, [
                    $date->toDateString(),
                    $user->employee_id,
                    $user->name,
                    $row['office_name'],
                    $user->department ?: '',
                    $row['status'],
                    $row['arrival'],
                    $row['check_in']?->logged_at?->format('H:i:s') ?: '',
                    $row['check_out']?->logged_at?->format('H:i:s') ?: '',
                ], ';');
            }

            fclose($handle);
        }, 'ruang-hadir-' . $date->toDateString() . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function paginateCollection(Collection $items, int $perPage, string $pageName): LengthAwarePaginator
    {
        $page = LengthAwarePaginator::resolveCurrentPage($pageName);

        return (new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'pageName' => $pageName,
            ],
        ))->withQueryString();
    }
}
