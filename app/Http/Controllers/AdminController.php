<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
use App\Models\Attendance;
use App\Models\GeofenceLog;
use App\Models\User;
use App\Services\AdminReportService;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AdminReportService $reports,
    )
    {
    }

    public function dashboard(Request $request): View
    {
        $date = Carbon::parse($request->string('date')->toString() ?: now(), config('attendance.timezone'));
        $search = trim($request->string('search')->toString());
        $requestType = strtoupper($request->string('type')->toString());
        $allAttendanceRows = $this->reports->attendanceRows($date);
        $activeEmployees = User::query()->where('role', 'employee')->where('active', true)->count();
        $checkedIn = $allAttendanceRows->filter(fn (array $row) => $row['check_in'] !== null)->count();
        $checkedOut = $allAttendanceRows->filter(fn (array $row) => $row['check_out'] !== null)->count();
        $lateToday = $allAttendanceRows->where('arrival', 'late')->count();
        $onTimeToday = max(0, $checkedIn - $lateToday);
        $approvedLeave = AttendanceRequest::query()
            ->where('status', 'APPROVED')
            ->whereDate('attendance_date', $date->toDateString())
            ->whereNotIn('request_type', ['ATTENDANCE_ERROR', 'OVERNIGHT'])
            ->count();
        $absentToday = max(0, $activeEmployees - $checkedIn - $approvedLeave);
        $lateMinutes = $allAttendanceRows
            ->filter(fn (array $row) => $row['arrival'] === 'late' && $row['check_in']?->logged_at)
            ->map(function (array $row) use ($date) {
                $schedule = $this->attendance->scheduleFor($date);
                $cutoff = $date->copy()->setTimeFromTimeString($schedule['start'] ?? config('attendance.default_clock_in'));
                $loggedAt = $row['check_in']->logged_at;

                return $loggedAt->greaterThan($cutoff) ? $cutoff->diffInMinutes($loggedAt) : 0;
            });
        $averageLateMinutes = $lateMinutes->isNotEmpty() ? (int) round($lateMinutes->avg()) : 0;

        $arrivalStart = $this->attendance->scheduleFor($date)['start'] ?? config('attendance.default_clock_in');
        [$arrivalHour, $arrivalMinute] = array_map('intval', explode(':', $arrivalStart));
        $arrivalBuckets = collect(range(0, 13))->map(function (int $offset) use ($date, $allAttendanceRows, $arrivalHour, $arrivalMinute) {
            $minutes = $arrivalHour * 60 + $arrivalMinute + ($offset * 10);
            $hour = intdiv($minutes, 60);
            $minute = $minutes % 60;
            $start = $date->copy()->setTime($hour, $minute);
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

        $attendanceRows = $allAttendanceRows
            ->when($request->filled('attendance_search'), function (Collection $rows) use ($request) {
                $search = mb_strtolower(trim($request->string('attendance_search')->toString()));

                return $rows->filter(function (array $row) use ($search) {
                    $user = $row['user'];
                    return str_contains(mb_strtolower((string) $user->name), $search)
                        || str_contains(mb_strtolower((string) $user->employee_id), $search)
                        || str_contains(mb_strtolower((string) $user->department), $search)
                        || str_contains(mb_strtolower((string) $user->branch), $search);
                });
            })
            ->when($request->filled('attendance_status'), function (Collection $rows) use ($request) {
                $status = $request->string('attendance_status')->toString();

                return $status === 'present'
                    ? $rows->whereIn('status', ['present', 'complete'])
                    : $rows->where('status', $status);
            })
            ->when($request->filled('arrival'), function (Collection $rows) use ($request) {
                return $rows->where('arrival', $request->string('arrival')->toString());
            })
            ->when($request->filled('attendance_office'), function (Collection $rows) use ($request) {
                return $rows->where('office_name', $request->string('attendance_office')->toString());
            })
            ->values();

        $attendancePagination = $this->paginateCollection($attendanceRows, 15, 'attendance_page');

        $samplingRows = $this->reports->samplingRows()
            ->when($request->filled('sampling_search'), function (Collection $rows) use ($request) {
                $search = mb_strtolower(trim($request->string('sampling_search')->toString()));
                return $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['office_name']), $search));
            })
            ->when($request->filled('sampling_status'), function (Collection $rows) use ($request) {
                return $rows->where('status', $request->string('sampling_status')->toString());
            })
            ->values();
        $samplingPagination = $this->paginateCollection($samplingRows, 10, 'sampling_page');

        $pendingCount = AttendanceRequest::query()->where('status', 'PENDING')->count();
        $requests = AttendanceRequest::query()->where('status', 'PENDING')
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $q->where('employee_name', 'like', '%' . $search . '%')
                    ->orWhere('employee_id', 'like', '%' . $search . '%')
                    ->orWhere('reason', 'like', '%' . $search . '%');
            }))
            ->when($request->filled('attendance_date'), fn ($query) => $query->whereDate('attendance_date', $request->date('attendance_date')))
            ->when($request->filled('submitted_date'), fn ($query) => $query->whereDate('submitted_at', $request->date('submitted_date')))
            ->when(in_array($requestType, ['ATTENDANCE_ERROR', 'OVERNIGHT', 'SAKIT', 'DINAS_LUAR'], true), fn ($query) => $query->where('request_type', $requestType))
            ->latest('submitted_at')
            ->paginate(10)
            ->withQueryString();

        $activityRows = Attendance::query()
            ->with('office')
            ->whereDate('attendance_date', $date->toDateString())
            ->where('action', 'CHECK_IN')
            ->latest('logged_at')
            ->limit(6)
            ->get();

        $approvalPreview = $requests->getCollection()->take(3)->values();

        return view('admin.dashboard', [
            'date' => $date,
            'summary' => compact('activeEmployees', 'checkedIn', 'checkedOut'),
            'dashboardStats' => [
                'present' => $checkedIn,
                'on_time' => $onTimeToday,
                'late' => $lateToday,
                'leave' => $approvedLeave,
                'absent' => $absentToday,
                'average_late_minutes' => $averageLateMinutes,
                'attendance_rate' => $activeEmployees > 0 ? (int) round(($checkedIn / $activeEmployees) * 100) : 0,
            ],
            'arrivalBuckets' => $arrivalBuckets,
            'unitRows' => $unitRows,
            'activityRows' => $activityRows,
            'approvalPreview' => $approvalPreview,
            'pendingCount' => $pendingCount,
            'schedule' => $this->attendance->scheduleFor($date),
            'attendanceRows' => $attendancePagination,
            'attendanceOffices' => $allAttendanceRows->pluck('office_name')->unique()->sort()->values(),
            'requests' => $requests,
            'samplingRows' => $samplingPagination,
            'geofenceEnabled' => $this->attendance->geofenceEnabled(),
            'geofenceLogs' => GeofenceLog::latest('logged_at')->limit(20)->get(),
        ]);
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
            fputcsv($handle, ['Tanggal', 'ID pegawai', 'Nama', 'Kantor', 'Departemen', 'Status', 'Kedatangan', 'Masuk', 'Pulang']);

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
                ]);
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
