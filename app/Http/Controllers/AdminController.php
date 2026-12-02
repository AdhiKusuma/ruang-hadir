<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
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

        return view('admin.dashboard', [
            'date' => $date,
            'summary' => compact('activeEmployees', 'checkedIn', 'checkedOut'),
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
