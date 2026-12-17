<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceDailyFact;
use App\Models\AttendanceRequest;
use App\Models\Holiday;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Maintains the daily attendance fact table used by admin analytics.
 *
 * The transactional tables remain the source of truth. This read model has
 * one row per employee and date, so dashboard queries stay bounded and use
 * indexed aggregates instead of scanning raw attendance history.
 */
class AttendanceFactService
{
    public function refreshDate(Carbon|string $date, bool $force = false): int
    {
        $date = $this->asDate($date);
        $userQuery = User::query()
            ->with('assignedOffice:id,office_name,branch_name')
            ->select(['id', 'employee_id', 'name', 'department', 'branch', 'office_id', 'active', 'role'])
            ->where('role', 'employee');

        if (! $force) {
            $existingEmployeeIds = AttendanceDailyFact::query()
                ->where('attendance_date', $date->toDateString())
                ->pluck('employee_id');
            $changedEmployeeIds = Attendance::query()
                ->where('attendance_date', $date->toDateString())
                ->pluck('employee_id');
            $approvedLeaveEmployeeIds = AttendanceRequest::query()
                ->approvedLeave()
                ->overlapping($date->toDateString(), $date->toDateString())
                ->pluck('employee_id');
            $newEmployeeIds = User::query()
                ->where('role', 'employee')
                ->where('active', true)
                ->whereNotIn('employee_id', $existingEmployeeIds)
                ->pluck('employee_id');
            $employeeIds = $changedEmployeeIds
                ->merge($approvedLeaveEmployeeIds)
                ->merge($newEmployeeIds)
                ->filter()
                ->unique()
                ->values();

            if ($employeeIds->isEmpty()) {
                return 0;
            }

            $userQuery->whereIn('employee_id', $employeeIds);
        }

        $users = $userQuery->get();

        return $this->refreshForUsers($date, $users);
    }

    public function refreshEmployeeDate(string $employeeId, Carbon|string $date): int
    {
        $date = $this->asDate($date);
        $user = User::query()
            ->with('assignedOffice:id,office_name,branch_name')
            ->select(['id', 'employee_id', 'name', 'department', 'branch', 'office_id', 'active', 'role'])
            ->where('role', 'employee')
            ->where('employee_id', $employeeId)
            ->first();

        if (! $user) {
            AttendanceDailyFact::query()
                ->where('attendance_date', $date->toDateString())
                ->where('employee_id', $employeeId)
                ->delete();

            return 0;
        }

        return $this->refreshForUsers($date, collect([$user]));
    }

    /**
     * Refresh the derived row without allowing analytics maintenance to break
     * the transactional attendance flow.
     */
    public function refreshEmployeeDateSafely(string $employeeId, Carbon|string $date): void
    {
        try {
            $this->refreshEmployeeDate($employeeId, $date);
        } catch (\Throwable $error) {
            report($error);
        }
    }

    /**
     * @param  iterable<Carbon|string>  $dates
     */
    public function refreshDates(iterable $dates): int
    {
        $total = 0;
        $uniqueDates = collect($dates)
            ->map(fn ($date) => $this->asDate($date)->toDateString())
            ->unique()
            ->sort()
            ->values();

        foreach ($uniqueDates as $date) {
            $total += $this->refreshDate($date);
        }

        return $total;
    }

    /**
     * Used after imports, where the source transaction has already committed.
     */
    public function refreshDatesSafely(iterable $dates): void
    {
        try {
            $this->refreshDates($dates);
        } catch (\Throwable $error) {
            report($error);
        }
    }

    public function refreshRange(Carbon|string $from, Carbon|string $to): int
    {
        $from = $this->asDate($from)->startOfDay();
        $to = $this->asDate($to)->startOfDay();
        $total = 0;

        for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
            $total += $this->refreshDate($date);
        }

        return $total;
    }

    public function summaryForDate(Carbon|string $date): ?array
    {
        $date = $this->asDate($date);
        $base = AttendanceDailyFact::query()
            ->where('attendance_date', $date->toDateString())
            ->where('employee_active', true);

        if (! $base->exists()) {
            return null;
        }

        $stats = (clone $base)
            ->selectRaw('COUNT(*) as active_employees')
            ->selectRaw('SUM(check_in_at IS NOT NULL) as checked_in')
            ->selectRaw('SUM(check_out_at IS NOT NULL) as checked_out')
            ->selectRaw("SUM(arrival_status = 'LATE') as late")
            ->selectRaw("SUM(work_status = 'LEAVE') as leave_count")
            ->selectRaw("SUM(work_status = 'ABSENT') as absent_count")
            ->selectRaw('AVG(NULLIF(late_minutes, 0)) as average_late_minutes')
            ->first();

        $activeEmployees = (int) $stats->active_employees;
        $checkedIn = (int) $stats->checked_in;
        $checkedOut = (int) $stats->checked_out;
        $late = (int) $stats->late;
        $leave = (int) $stats->leave_count;
        $absent = (int) $stats->absent_count;
        $schedule = $this->scheduleFor($date);
        $arrivalBuckets = collect();
        if ($schedule) {
            [$arrivalHour, $arrivalMinute] = array_map('intval', explode(':', $schedule['start']));
            $arrivalBuckets = collect(range(0, 13))->map(function (int $offset) use ($date, $base, $arrivalHour, $arrivalMinute) {
                $minutes = $arrivalHour * 60 + $arrivalMinute + ($offset * 10);
                $start = $date->copy()->setTime(intdiv($minutes, 60), $minutes % 60);
                $end = $start->copy()->addMinutes(10);
                $bucket = (clone $base)
                    ->whereNotNull('check_in_at')
                    ->where('check_in_at', '>=', $start)
                    ->where('check_in_at', '<', $end)
                    ->selectRaw("SUM(arrival_status IN ('ON_TIME', 'CORRECTION')) as on_time")
                    ->selectRaw("SUM(arrival_status = 'LATE') as late")
                    ->first();

                return [
                    'label' => $start->format('H.i'),
                    'on_time' => (int) ($bucket->on_time ?? 0),
                    'late' => (int) ($bucket->late ?? 0),
                ];
            })->values();
        }

        $unitRows = (clone $base)
            ->select('department')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(check_in_at IS NOT NULL) as checked')
            ->selectRaw("SUM(arrival_status = 'LATE') as late")
            ->groupBy('department')
            ->get()
            ->map(function ($row) {
                $total = (int) $row->total;
                $checked = (int) $row->checked;
                $late = (int) $row->late;

                return [
                    'name' => trim((string) $row->department) ?: 'Lainnya',
                    'employee_count' => $total,
                    'percentage' => $total > 0 ? (int) round(($checked / $total) * 100) : 0,
                    'on_time_percentage' => $total > 0 ? (int) round((max(0, $checked - $late) / $total) * 100) : 0,
                    'late_percentage' => $total > 0 ? (int) round(($late / $total) * 100) : 0,
                ];
            })
            ->sortByDesc('employee_count')
            ->take(6)
            ->values();

        return [
            'activeEmployees' => $activeEmployees,
            'checkedIn' => $checkedIn,
            'checkedOut' => $checkedOut,
            'late' => $late,
            'leave' => $leave,
            'absent' => $absent,
            'averageLateMinutes' => (int) round((float) ($stats->average_late_minutes ?? 0)),
            'arrivalBuckets' => $arrivalBuckets,
            'unitRows' => $unitRows,
        ];
    }

    private function refreshForUsers(Carbon $date, Collection $users): int
    {
        if ($users->isEmpty()) {
            return 0;
        }

        $employeeIds = $users->pluck('employee_id')->filter()->values();
        $attendanceByEmployee = Attendance::query()
            ->select(['id', 'employee_id', 'logged_at', 'action', 'note', 'latitude', 'longitude', 'source', 'attendance_status', 'office_id'])
            ->where('attendance_date', $date->toDateString())
            ->whereIn('employee_id', $employeeIds)
            ->get()
            ->groupBy('employee_id');
        $approvedRequests = AttendanceRequest::query()
            ->approvedLeave()
            ->overlapping($date->toDateString(), $date->toDateString())
            ->whereIn('employee_id', $employeeIds)
            ->get()
            ->groupBy('employee_id');
        $schedule = $this->scheduleFor($date);
        $cutoff = $schedule
            ? $date->copy()->setTimeFromTimeString($schedule['start'])
            : null;
        $timestamp = now();

        $rows = $users->map(function (User $user) use ($date, $attendanceByEmployee, $approvedRequests, $cutoff, $schedule, $timestamp) {
            $securityGuard = $user->isSecurityGuard();
            $records = $attendanceByEmployee->get($user->employee_id, collect());
            $checkIn = $this->preferred($records->where('action', 'CHECK_IN'));
            $checkOut = $this->preferred($records->where('action', 'CHECK_OUT'));
            $approvedRequest = $schedule ? $approvedRequests->get($user->employee_id)?->first() : null;
            if ($approvedRequest) {
                $checkIn ??= $approvedRequest->scheduledAttendance($date, $schedule, 'CHECK_IN');
                $checkOut ??= $approvedRequest->scheduledAttendance($date, $schedule, 'CHECK_OUT');
            }
            $lateByTime = ! $securityGuard && $cutoff && $checkIn?->logged_at
                ? $checkIn->logged_at->format('H:i') > $cutoff->format('H:i')
                : false;
            $arrivalStatus = match (true) {
                (bool) $approvedRequest => 'APPROVED_LEAVE',
                ! $checkIn => 'NONE',
                $checkIn->isCorrection() => 'CORRECTION',
                $lateByTime
                    || (! $securityGuard && ! $cutoff && strtoupper((string) $checkIn->attendance_status) === 'LATE') => 'LATE',
                default => 'ON_TIME',
            };
            $workStatus = $approvedRequest
                ? 'LEAVE'
                : ($checkIn || $checkOut ? 'PRESENT' : ($schedule && ! $securityGuard ? 'ABSENT' : 'OFF'));
            $lateMinutes = $arrivalStatus === 'LATE' ? $this->lateMinutes($checkIn?->logged_at, $cutoff) : 0;

            return [
                'attendance_date' => $date->toDateString(),
                'employee_id' => $user->employee_id,
                'employee_name' => $user->name,
                'department' => $user->department,
                'branch' => $user->branch,
                'employee_active' => (bool) $user->active,
                'office_id' => $checkIn?->office_id ?: ($checkOut?->office_id ?: $user->office_id),
                'office_name' => $user->assignedOffice?->office_name ?: $user->branch,
                'work_status' => $workStatus,
                'arrival_status' => $arrivalStatus,
                'request_type' => $approvedRequest?->request_type,
                'check_in_at' => $checkIn?->logged_at,
                'check_out_at' => $checkOut?->logged_at,
                'face_score' => $checkIn?->face_score ?? $checkOut?->face_score,
                'late_minutes' => $lateMinutes,
                'worked_minutes' => $checkIn?->logged_at && $checkOut?->logged_at
                    ? max(0, (int) round($checkIn->logged_at->diffInMinutes($checkOut->logged_at)))
                    : null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        })->values()->all();

        AttendanceDailyFact::query()->upsert(
            $rows,
            ['attendance_date', 'employee_id'],
            [
                'employee_name', 'department', 'branch', 'employee_active', 'office_id', 'office_name',
                'work_status', 'arrival_status', 'request_type', 'check_in_at', 'check_out_at',
                'face_score', 'late_minutes', 'worked_minutes', 'updated_at',
            ],
        );

        return count($rows);
    }

    private function scheduleFor(Carbon $date): ?array
    {
        try {
            if (Holiday::query()->where('holiday_date', $date->toDateString())->where('active', true)->exists()) {
                return null;
            }

            $stored = WorkSchedule::query()
                ->where('weekday', $date->isoWeekday())
                ->first();
            if ($stored) {
                if (! $stored->active || ! $stored->clock_in || ! $stored->clock_out) {
                    return null;
                }

                return [
                    'start' => substr((string) $stored->clock_in, 0, 5),
                    'end' => substr((string) $stored->clock_out, 0, 5),
                ];
            }
        } catch (\Throwable $error) {
            report($error);
        }

        $schedule = config('attendance.weekly_schedule.'.$date->isoWeekday());

        return is_array($schedule) ? $schedule : null;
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

    private function asDate(Carbon|string $date): Carbon
    {
        return $date instanceof Carbon
            ? $date->copy()->startOfDay()
            : Carbon::parse($date, config('attendance.timezone'))->startOfDay();
    }
}
