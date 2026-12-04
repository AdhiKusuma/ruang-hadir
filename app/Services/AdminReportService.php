<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\GeofenceLog;
use App\Models\Office;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Report read-models for the admin screen.
 *
 * The native app renders these reports from Employees/Attendance/GeofenceLogs.
 * In Laravel they are deliberately calculated from the normalized SQL tables
 * so no duplicate report table has to be maintained.
 */
class AdminReportService
{
    public function __construct(
        private readonly AttendanceService $attendance,
    ) {}

    public function attendanceRows(Carbon $date): Collection
    {
        $schedule = $this->attendance->scheduleFor($date);
        $cutoff = $schedule
            ? $date->copy()->setTimeFromTimeString($schedule['start'])
            : null;
        $users = User::query()
            ->with('assignedOffice:id,office_name,branch_name')
            ->select(['id', 'employee_id', 'name', 'department', 'branch', 'office_id'])
            ->where('role', 'employee')
            ->where('active', true)
            ->orderBy('name')
            ->get();

        $attendanceByEmployee = Attendance::query()
            ->select(['id', 'employee_id', 'logged_at', 'action', 'note', 'latitude', 'longitude', 'source', 'attendance_status'])
            ->where('attendance_date', $date->toDateString())
            ->get()
            ->groupBy('employee_id');

        return $users->map(function (User $user) use ($attendanceByEmployee, $schedule, $cutoff) {
            $records = $attendanceByEmployee->get($user->employee_id, collect());
            $checkIn = $this->preferred($records->where('action', 'CHECK_IN'));
            $checkOut = $this->preferred($records->where('action', 'CHECK_OUT'));

            $arrival = match (true) {
                ! $checkIn => 'none',
                $checkIn->isCorrection() => 'correction',
                strtoupper((string) $checkIn->attendance_status) === 'LATE'
                    || ($cutoff && $checkIn->logged_at && $checkIn->logged_at->greaterThan($cutoff)) => 'late',
                default => 'on_time',
            };

            $status = match (true) {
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
     * Build one report row per active employee and date. The report deliberately
     * keeps the raw attendance records as the source of truth, while filling in
     * absent employees so the admin can see the full population for a period.
     */
    public function attendanceReportRows(Carbon $from, Carbon $to): Collection
    {
        $users = User::query()
            ->with('assignedOffice:id,office_name,branch_name')
            ->select(['id', 'employee_id', 'name', 'department', 'branch', 'office_id'])
            ->where('role', 'employee')
            ->where('active', true)
            ->orderBy('name')
            ->get();

        if ($users->isEmpty()) {
            return collect();
        }

        $employeeIds = $users->pluck('employee_id')->filter()->values();
        $attendanceByDateEmployee = Attendance::query()
            ->select([
                'id', 'attendance_date', 'logged_at', 'employee_id', 'employee_name',
                'action', 'attendance_status', 'source', 'office_id', 'face_score',
            ])
            ->whereBetween('attendance_date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('employee_id', $employeeIds)
            ->orderBy('logged_at')
            ->get()
            ->groupBy(fn (Attendance $row) => $row->attendance_date?->toDateString().':'.$row->employee_id);

        $approvedRequests = AttendanceRequest::query()
            ->select(['employee_id', 'attendance_date', 'request_type'])
            ->approvedLeave()
            ->whereBetween('attendance_date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('employee_id', $employeeIds)
            ->get()
            ->groupBy(fn (AttendanceRequest $request) => $request->attendance_date?->toDateString().':'.$request->employee_id);

        $rows = collect();
        for ($date = $from->copy()->startOfDay(); $date->lte($to); $date->addDay()) {
            $schedule = $this->attendance->scheduleFor($date);
            $cutoff = $schedule
                ? $date->copy()->setTimeFromTimeString($schedule['start'])
                : null;

            foreach ($users as $user) {
                $key = $date->toDateString().':'.$user->employee_id;
                $records = $attendanceByDateEmployee->get($key, collect());
                $checkIn = $this->preferred($records->where('action', 'CHECK_IN'));
                $checkOut = $this->preferred($records->where('action', 'CHECK_OUT'));
                $approvedRequest = $approvedRequests->get($key)?->first();
                $arrival = match (true) {
                    ! $checkIn => 'none',
                    $checkIn->isCorrection() => 'correction',
                    strtoupper((string) $checkIn->attendance_status) === 'LATE'
                        || ($cutoff && $checkIn->logged_at && $checkIn->logged_at->greaterThan($cutoff)) => 'late',
                    default => 'on_time',
                };
                $status = $approvedRequest
                    ? 'leave'
                    : (! $checkIn && ! $checkOut
                        ? ($schedule ? 'absent' : 'off')
                        : ($checkIn && $checkOut ? 'complete' : 'present'));

                $rows->push([
                    'date' => $date->copy(),
                    'user' => $user,
                    'office_name' => $user->assignedOffice?->office_name ?: ($user->branch ?: 'Belum dipetakan'),
                    'office_id' => $user->office_id,
                    'status' => $status,
                    'arrival' => $arrival,
                    'request_type' => $approvedRequest?->request_type,
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                    'late_minutes' => $arrival === 'late' && $cutoff && $checkIn?->logged_at && $checkIn->logged_at->greaterThan($cutoff)
                        ? (int) round($cutoff->diffInMinutes($checkIn->logged_at))
                        : 0,
                    'face_score' => $checkIn?->face_score ?? $checkOut?->face_score,
                ]);
            }
        }

        return $rows;
    }

    public function samplingRows(): Collection
    {
        return Cache::remember('admin:sampling-rows:v1', now()->addMinutes(5), fn () => $this->buildSamplingRows());
    }

    private function buildSamplingRows(): Collection
    {
        $offices = Office::query()
            ->where('active', true)
            ->get();
        $officeById = $offices->keyBy('id');
        $branches = User::query()
            ->whereNotNull('employee_id')
            ->pluck('branch', 'employee_id');

        // Attendance contains the historical samples. GeofenceLogs contains
        // samples recorded after radius validation was introduced.
        $attendance = Attendance::query()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get();
        $geofenceLogs = GeofenceLog::query()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get();

        $groups = collect();
        $seen = [];

        foreach ($attendance as $row) {
            $office = $row->office_id
                ? $officeById->get($row->office_id)
                : $this->resolveOffice($branches->get($row->employee_id), $offices);

            if (! $office) {
                continue;
            }

            $key = $this->sampleKey(
                $row->employee_id,
                $row->attendance_date?->toDateString() ?: $row->logged_at?->toDateString(),
                $row->action,
                $row->latitude,
                $row->longitude,
            );
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $this->addPoint($groups, $office, $row);
        }

        foreach ($geofenceLogs as $row) {
            $office = $row->office_id
                ? $officeById->get($row->office_id)
                : $this->resolveOffice($row->office_name ?: $row->branch, $offices);

            if (! $office) {
                continue;
            }

            $key = $this->sampleKey(
                $row->employee_id,
                $row->logged_at?->toDateString(),
                $row->expected_action,
                $row->latitude,
                $row->longitude,
            );
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $this->addPoint($groups, $office, $row);
        }

        return $groups
            ->map(fn (Collection $group) => $this->summarizeGroup($group))
            ->sortByDesc(fn (array $row) => [$row['needs_review'] ? 1 : 0, $row['sample_count']])
            ->values();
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

    private function addPoint(Collection &$groups, Office $office, object $row): void
    {
        $group = $groups->get($office->id);
        if (! $group) {
            $group = collect([
                'office' => $office,
                'points' => collect(),
            ]);
            $groups->put($office->id, $group);
        }

        $group->get('points')->push([
            'employee_id' => (string) $row->employee_id,
            'latitude' => (float) $row->latitude,
            'longitude' => (float) $row->longitude,
            'accuracy_m' => $row->accuracy_m !== null ? (float) $row->accuracy_m : null,
            'logged_at' => $row->logged_at,
        ]);
    }

    private function summarizeGroup(Collection $group): array
    {
        /** @var Office $office */
        $office = $group->get('office');
        /** @var Collection<int, array> $points */
        $points = $group->get('points');
        $radius = (int) ($office->radius_m ?: config('attendance.default_radius_m'));
        $seed = $this->densestPoint($points, max(50, $radius));
        $cluster = $points->filter(fn (array $point) => OfficeResolver::distanceMeters(
            $point['latitude'],
            $point['longitude'],
            $seed['latitude'],
            $seed['longitude'],
        ) <= max(50, $radius)
        )->values();
        $recommendation = $this->medianPoint($cluster);
        $spread = $cluster->max(fn (array $point) => OfficeResolver::distanceMeters(
            $point['latitude'],
            $point['longitude'],
            $recommendation['latitude'],
            $recommendation['longitude'],
        )) ?: 0;
        $officialDistance = $office->latitude !== null && $office->longitude !== null
            ? OfficeResolver::distanceMeters(
                (float) $office->latitude,
                (float) $office->longitude,
                $recommendation['latitude'],
                $recommendation['longitude'],
            )
            : null;
        $employees = $points->pluck('employee_id')->unique()->count();
        $clusterEmployees = $cluster->pluck('employee_id')->unique()->count();
        $hasEnoughData = $cluster->count() >= 5 && $clusterEmployees >= 2;
        $needsReview = $officialDistance === null || $officialDistance > $radius;
        $outsideRadius = $office->latitude !== null && $office->longitude !== null
            ? $points->filter(fn (array $point) => OfficeResolver::distanceMeters(
                (float) $office->latitude,
                (float) $office->longitude,
                $point['latitude'],
                $point['longitude'],
            ) > $radius)->count()
            : 0;

        return [
            'office' => $office,
            'office_name' => $office->office_name,
            'official_latitude' => $office->latitude,
            'official_longitude' => $office->longitude,
            'recommended_latitude' => $recommendation['latitude'],
            'recommended_longitude' => $recommendation['longitude'],
            'difference_m' => $officialDistance,
            'radius_m' => $radius,
            'sample_count' => $points->count(),
            'employee_count' => $employees,
            'cluster_sample_count' => $cluster->count(),
            'cluster_employee_count' => $clusterEmployees,
            'outlier_count' => $points->count() - $cluster->count(),
            'outside_radius_count' => $outsideRadius,
            'spread_m' => $spread,
            'best_accuracy_m' => $points->pluck('accuracy_m')->filter(fn ($value) => $value !== null)->min(),
            'sampled_at' => $points->max('logged_at'),
            'status' => $officialDistance === null
                ? 'Belum ada koordinat resmi'
                : ($hasEnoughData && $needsReview ? 'Kandidat koordinat' : ($needsReview ? 'Perlu verifikasi' : 'Sesuai')),
            'needs_review' => $needsReview,
        ];
    }

    private function densestPoint(Collection $points, int $threshold): array
    {
        $best = $points->first();
        $bestCount = -1;

        foreach ($points as $candidate) {
            $count = 0;
            foreach ($points as $point) {
                if (OfficeResolver::distanceMeters(
                    $candidate['latitude'],
                    $candidate['longitude'],
                    $point['latitude'],
                    $point['longitude'],
                ) <= $threshold) {
                    $count++;
                }
            }
            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }

        return $best ?: ['latitude' => 0.0, 'longitude' => 0.0];
    }

    private function medianPoint(Collection $points): array
    {
        if ($points->isEmpty()) {
            return ['latitude' => 0.0, 'longitude' => 0.0];
        }

        $latitudes = $points->pluck('latitude')->sort()->values();
        $longitudes = $points->pluck('longitude')->sort()->values();
        $middle = intdiv($points->count(), 2);

        return [
            'latitude' => (float) ($latitudes->count() % 2
                ? $latitudes->get($middle)
                : (($latitudes->get($middle - 1) + $latitudes->get($middle)) / 2)),
            'longitude' => (float) ($longitudes->count() % 2
                ? $longitudes->get($middle)
                : (($longitudes->get($middle - 1) + $longitudes->get($middle)) / 2)),
        ];
    }

    private function resolveOffice(?string $label, Collection $offices): ?Office
    {
        $normalized = OfficeResolver::normalize($label);
        if ($normalized === '') {
            return null;
        }

        return $offices->first(function (Office $office) use ($normalized) {
            $name = OfficeResolver::normalize($office->office_name);
            $branch = OfficeResolver::normalize($office->branch_name);

            return $normalized === $name
                || ($branch !== '' && $normalized === $branch)
                || str_contains($normalized, $name)
                || str_contains($name, $normalized);
        });
    }

    private function sampleKey(string $employeeId, ?string $date, string $action, $latitude, $longitude): string
    {
        return implode('|', [
            $employeeId,
            $date ?: '',
            strtoupper($action),
            number_format((float) $latitude, 7, '.', ''),
            number_format((float) $longitude, 7, '.', ''),
        ]);
    }
}
