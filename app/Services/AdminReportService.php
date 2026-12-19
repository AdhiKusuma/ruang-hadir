<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceDailyFact;
use App\Models\AttendanceRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Report read-models for the admin screen.
 *
 * The admin screens read from the normalized employee, request, attendance,
 * and daily-fact tables. The transactional tables remain the source of truth;
 * the fact table keeps long-range reports bounded and index-friendly.
 */
class AdminReportService
{
    public function __construct(
        private readonly AttendanceService $attendance,
    ) {}

    public function attendanceRows(Carbon $date, bool $includeInactive = false): Collection
    {
        $schedule = $this->attendance->scheduleFor($date);
        $cutoff = $schedule
            ? $date->copy()->setTimeFromTimeString($schedule['start'])
            : null;
        $users = User::query()
            ->with([
                'assignedOffice:id,office_name,branch_name',
                'allowedOffices:id,office_name,branch_name',
                'faceProfile:id,user_id,model_version,enrolled_at,last_verified_at,last_match_score,verification_count',
            ])
            ->select(['id', 'employee_id', 'name', 'department', 'branch', 'office_id', 'active', 'role'])
            ->where('role', 'employee')
            ->when(!$includeInactive, fn ($query) => $query->where('active', true))
            ->orderBy('name')
            ->get();

        $attendanceByEmployee = Attendance::query()
            ->select(['id', 'employee_id', 'logged_at', 'action', 'note', 'latitude', 'longitude', 'source', 'attendance_status'])
            ->where('attendance_date', $date->toDateString())
            ->get()
            ->groupBy('employee_id');

        $approvedRequests = $schedule ? AttendanceRequest::query()->approvedLeave()
            ->overlapping($date->toDateString(), $date->toDateString())->get()->groupBy('employee_id') : collect();

        return $users->map(function (User $user) use ($attendanceByEmployee, $schedule, $cutoff, $approvedRequests, $date) {
            $securityGuard = $user->isSecurityGuard();
            $records = $attendanceByEmployee->get($user->employee_id, collect());
            $checkIn = $this->preferred($records->where('action', 'CHECK_IN'));
            $checkOut = $this->preferred($records->where('action', 'CHECK_OUT'));
            $approvedRequest = $approvedRequests->get($user->employee_id)?->first();
            if ($approvedRequest) {
                $checkIn ??= $approvedRequest->scheduledAttendance($date, $schedule, 'CHECK_IN');
                $checkOut ??= $approvedRequest->scheduledAttendance($date, $schedule, 'CHECK_OUT');
            }
            $lateByTime = ! $securityGuard && $cutoff && $checkIn?->logged_at
                ? $checkIn->logged_at->format('H:i') > $cutoff->format('H:i')
                : false;

            $arrival = match (true) {
                (bool) $approvedRequest => 'leave',
                ! $checkIn => 'none',
                $checkIn->isCorrection() => 'correction',
                $lateByTime
                    || (! $securityGuard && ! $cutoff && strtoupper((string) $checkIn->attendance_status) === 'LATE') => 'late',
                default => 'on_time',
            };

            $status = match (true) {
                (bool) $approvedRequest => 'leave',
                ! $checkIn && ! $checkOut => $schedule ? 'absent' : 'off',
                $checkIn && $checkOut => 'complete',
                default => 'present',
            };

            return [
                'user' => $user,
                'office_name' => $user->assignedOffice?->office_name ?: ($user->branch ?: 'Belum dipetakan'),
                'status' => $status,
                'arrival' => $arrival,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
            ];
        });
    }

    /**
     * Build one report row per active employee and date.
     *
     * The daily fact table is the read model for historical reporting. Raw
     * attendance/request rows are queried only for dates that have not been
     * materialized yet, so a multi-year report does not load the transaction
     * tables into PHP on every request.
     */
    public function attendanceReportRows(Carbon $from, Carbon $to): Collection
    {
        $users = User::query()
            ->with([
                'assignedOffice:id,office_name,branch_name',
                'allowedOffices:id,office_name,branch_name',
            ])
            ->select(['id', 'employee_id', 'name', 'department', 'branch', 'office_id', 'role'])
            ->where('role', 'employee')
            ->where('active', true)
            ->orderBy('name')
            ->get();

        if ($users->isEmpty()) {
            return collect();
        }

        $employeeIds = $users->pluck('employee_id')->filter()->values();
        $factsByDateEmployee = AttendanceDailyFact::query()
            ->select([
                'attendance_date', 'employee_id', 'employee_name', 'office_id', 'office_name',
                'work_status', 'arrival_status', 'request_type', 'check_in_at', 'check_out_at',
                'face_score', 'late_minutes',
            ])
            ->whereBetween('attendance_date', [$from->toDateString(), $to->toDateString()])
            ->where('employee_active', true)
            ->whereIn('employee_id', $employeeIds)
            ->get()
            ->keyBy(fn (AttendanceDailyFact $row) => $row->attendance_date->toDateString().':'.$row->employee_id);

        // Imports and older installations may not have a fact row yet. Keep a
        // compatibility fallback for only the missing dates. The previous
        // implementation loaded raw attendance for the entire requested
        // period when a single day (normally a day off) had no fact rows.
        // That made the report exceed PHP memory limits after history imports.
        $factCountsByDate = $factsByDateEmployee
            ->groupBy(fn (AttendanceDailyFact $row) => $row->attendance_date->toDateString())
            ->map->count();
        $missingDates = collect();
        for ($date = $from->copy()->startOfDay(); $date->lte($to); $date->addDay()) {
            if ((int) $factCountsByDate->get($date->toDateString(), 0) < $users->count()) {
                $missingDates->push($date->toDateString());
            }
        }

        $attendanceByDateEmployee = collect();
        $approvedRequests = collect();
        if ($missingDates->isNotEmpty()) {
            $attendanceByDateEmployee = Attendance::query()
                ->select([
                    'id', 'attendance_date', 'logged_at', 'employee_id', 'employee_name',
                    'action', 'attendance_status', 'source', 'office_id', 'face_score',
                ])
            ->whereIn('attendance_date', $missingDates->all())
            ->whereIn('employee_id', $employeeIds)
            ->orderBy('logged_at')
            ->get()
            ->groupBy(fn (Attendance $row) => $row->attendance_date?->toDateString().':'.$row->employee_id);

            $approvedRequests = AttendanceRequest::query()
                ->approvedLeave()
                ->overlapping($from->toDateString(), $to->toDateString())
                ->whereIn('employee_id', $employeeIds)
                ->get()
                ->groupBy('employee_id');
        }

        $rows = collect();
        for ($date = $from->copy()->startOfDay(); $date->lte($to); $date->addDay()) {
            $schedule = $this->attendance->scheduleFor($date);
            $cutoff = $schedule
                ? $date->copy()->setTimeFromTimeString($schedule['start'])
                : null;

            // One read-only date value per day avoids duplicating Carbon's
            // metadata for every employee in a monthly export.
            $reportDate = $date->copy();
            foreach ($users as $user) {
                $securityGuard = $user->isSecurityGuard();
                $key = $date->toDateString().':'.$user->employee_id;
                $fact = $factsByDateEmployee->get($key);

                if ($fact) {
                    $checkIn = $this->factAttendance($fact, 'check_in_at', 'CHECK_IN');
                    $checkOut = $this->factAttendance($fact, 'check_out_at', 'CHECK_OUT');
                    $arrival = match ($fact->arrival_status) {
                        'APPROVED_LEAVE' => 'leave',
                        'CORRECTION' => 'correction',
                        'LATE' => $securityGuard ? 'on_time' : 'late',
                        'ON_TIME' => 'on_time',
                        default => 'none',
                    };
                    $status = match ($fact->work_status) {
                        'LEAVE' => 'leave',
                        // Flexible hours do not make an empty working day a holiday.
                        'OFF' => $securityGuard && $schedule && ! $checkIn && ! $checkOut ? 'absent' : 'off',
                        'PRESENT' => $checkIn && $checkOut ? 'complete' : 'present',
                        default => 'absent',
                    };

                    $rows->push([
                        'date' => $reportDate,
                        'user' => $user,
                        'office_name' => $fact->office_name ?: ($user->assignedOffice?->office_name ?: ($user->branch ?: 'Belum dipetakan')),
                        'office_id' => $fact->office_id ?: $user->office_id,
                        'status' => $status,
                        'arrival' => $arrival,
                        'request_type' => $fact->request_type,
                        'check_in' => $checkIn,
                        'check_out' => $checkOut,
                        'late_minutes' => $securityGuard ? 0 : (int) $fact->late_minutes,
                        'face_score' => $fact->face_score,
                    ]);

                    continue;
                }

                $records = $attendanceByDateEmployee->get($key, collect());
                $checkIn = $this->preferred($records->where('action', 'CHECK_IN'));
                $checkOut = $this->preferred($records->where('action', 'CHECK_OUT'));
                $approvedRequest = $schedule ? $approvedRequests->get($user->employee_id)?->first(fn ($request) =>
                    $date->toDateString() >= ($request->start_date ?? $request->attendance_date)->toDateString()
                    && $date->toDateString() <= ($request->end_date ?? $request->start_date ?? $request->attendance_date)->toDateString()
                ) : null;
                if ($approvedRequest) {
                    $checkIn ??= $approvedRequest->scheduledAttendance($date, $schedule, 'CHECK_IN');
                    $checkOut ??= $approvedRequest->scheduledAttendance($date, $schedule, 'CHECK_OUT');
                }
                $lateByTime = ! $securityGuard && $cutoff && $checkIn?->logged_at
                    ? $checkIn->logged_at->format('H:i') > $cutoff->format('H:i')
                    : false;
                $arrival = match (true) {
                    (bool) $approvedRequest => 'leave',
                    ! $checkIn => 'none',
                    $checkIn->isCorrection() => 'correction',
                    $lateByTime
                        || (! $securityGuard && ! $cutoff && strtoupper((string) $checkIn->attendance_status) === 'LATE') => 'late',
                    default => 'on_time',
                };
                $status = $approvedRequest
                    ? 'leave'
                    : (! $checkIn && ! $checkOut
                        ? ($schedule ? 'absent' : 'off')
                        : ($checkIn && $checkOut ? 'complete' : 'present'));

                $rows->push([
                    'date' => $reportDate,
                    'user' => $user,
                    'office_name' => $user->assignedOffice?->office_name ?: ($user->branch ?: 'Belum dipetakan'),
                    'office_id' => $user->office_id,
                    'status' => $status,
                    'arrival' => $arrival,
                    'request_type' => $approvedRequest?->request_type,
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                    'late_minutes' => $arrival === 'late' ? $this->lateMinutes($checkIn?->logged_at, $cutoff) : 0,
                    'face_score' => $checkIn?->face_score ?? $checkOut?->face_score,
                ]);
            }
        }

        return $rows;
    }

    private function factAttendance(AttendanceDailyFact $fact, string $timeColumn, string $action): ?object
    {
        $storedLoggedAt = $fact->{$timeColumn};
        $loggedAt = $storedLoggedAt
            ? Carbon::createFromFormat('Y-m-d H:i:s', $storedLoggedAt->format('Y-m-d H:i:s'), config('attendance.timezone'))
            : null;
        if (! $loggedAt) {
            return null;
        }

        $source = $fact->work_status === 'LEAVE'
            ? 'approved-leave-schedule'
            : ($fact->arrival_status === 'CORRECTION' ? 'attendance-error-approved' : 'daily-fact');

        // Historical report rows only need these display values. Avoid
        // creating a full Eloquent Attendance model for every fact row;
        // large date ranges can otherwise exceed the PHP worker memory limit.
        return (object) [
            'logged_at' => $loggedAt,
            'source' => $source,
            'attendance_status' => $action === 'CHECK_IN' ? $fact->arrival_status : null,
            'face_score' => $fact->face_score,
        ];
    }

    private function preferred(Collection $rows): ?Attendance
    {
        return $rows->sort(function (Attendance $left, Attendance $right): int {
            $correctionOrder = (int) $right->isCorrection() <=> (int) $left->isCorrection();
            if ($correctionOrder !== 0) {
                return $correctionOrder;
            }

            return ($left->logged_at?->timestamp ?? PHP_INT_MAX)
                <=> ($right->logged_at?->timestamp ?? PHP_INT_MAX);
        })->first();
    }

    private function lateMinutes(?Carbon $loggedAt, ?Carbon $cutoff): int
    {
        if (! $loggedAt || ! $cutoff) {
            return 0;
        }

        $loggedMinute = ($loggedAt->hour * 60) + $loggedAt->minute;
        $cutoffMinute = ($cutoff->hour * 60) + $cutoff->minute;

        return max(0, $loggedMinute - $cutoffMinute);
    }

}
