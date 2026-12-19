<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\GeofenceLog;
use App\Models\Holiday;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AttendanceService
{
    public function __construct(
        private readonly OfficeResolver $offices,
        private readonly AttendanceFactService $facts,
        private readonly FaceRecognitionService $faces,
    ) {}

    public function state(User $user, Carbon $date): array
    {
        $rows = Attendance::query()
            ->where('employee_id', $user->employee_id)
            ->where('attendance_date', $date->toDateString())
            ->orderBy('logged_at')
            ->get()
            ->keyBy('action');

        if ($user->isSecurityGuard() && $date->isSameDay(Carbon::now(config('attendance.timezone'))) && ! $rows->get('CHECK_IN')) {
            $openShift = $this->openSecurityShift($user, Carbon::now(config('attendance.timezone')));
            if ($openShift) {
                $rows->put('CHECK_IN', $openShift);
            }
        }

        return [
            'date' => $date->toDateString(),
            'check_in' => $rows->get('CHECK_IN'),
            'check_out' => $rows->get('CHECK_OUT'),
        ];
    }

    public function scheduleFor(Carbon $date): ?array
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
            // The config fallback keeps attendance usable during first deploys
            // before the optional admin schedule tables have been migrated.
            report($error);
        }

        $schedule = config('attendance.weekly_schedule.'.$date->isoWeekday());

        return is_array($schedule) ? $schedule : null;
    }

    public function scheduleLabelFor(Carbon $date): string
    {
        $schedule = $this->scheduleFor($date);

        return $schedule
            ? $schedule['start'].'–'.$schedule['end']
            : 'Libur';
    }

    public function locationStatus(User $user, float $latitude, float $longitude): array
    {
        $radiusFallback = (int) config('attendance.default_radius_m');
        $match = $this->offices->nearest($user, $latitude, $longitude);
        $office = $match['office'] ?? null;
        $distance = isset($match['distance_m']) ? (float) $match['distance_m'] : null;
        $radius = $office ? (int) ($office->radius_m ?: $radiusFallback) : null;

        if (! $this->geofenceEnabled()) {
            return [
                'status' => 'disabled',
                'label' => 'Radius nonaktif · '.$radiusFallback.' m',
                'distance_m' => $distance !== null ? (int) round($distance) : null,
                'radius_m' => $radius,
                'office_name' => $office?->office_name,
                'office_latitude' => $office ? (float) $office->latitude : null,
                'office_longitude' => $office ? (float) $office->longitude : null,
            ];
        }

        if (! $match) {
            return [
                'status' => 'unmapped',
                'label' => 'Kantor belum dipetakan',
                'office_name' => null,
                'office_latitude' => null,
                'office_longitude' => null,
            ];
        }

        $distance = (float) $distance;
        $within = $distance <= $radius;

        return [
            'status' => $within ? 'within' : 'outside',
            'label' => ($within ? 'Dalam area · ' : 'Di luar area · ').$radius.' m',
            'distance_m' => (int) round($distance),
            'radius_m' => $radius,
            'office_name' => $office->office_name,
            'office_latitude' => (float) $office->latitude,
            'office_longitude' => (float) $office->longitude,
        ];
    }

    public function record(User $user, string $action, float $latitude, float $longitude, ?float $accuracy, ?string $userAgent, string $faceCapture = ''): Attendance
    {
        $action = $this->normalizeAction($action);
        $now = Carbon::now(config('attendance.timezone'));
        $officeMatch = $this->offices->nearest($user, $latitude, $longitude);
        $geofenceEnabled = $this->geofenceEnabled();
        $office = $officeMatch['office'] ?? null;
        $distance = $officeMatch['distance_m'] ?? null;
        $radius = $office ? (int) ($office->radius_m ?: config('attendance.default_radius_m')) : null;
        $status = $geofenceEnabled ? 'WITHIN_RADIUS' : 'RADIUS_DISABLED';
        $openShift = $user->isSecurityGuard() ? $this->openSecurityShift($user, $now) : null;
        if ($user->isSecurityGuard() && $action === 'CHECK_IN' && $openShift) {
            throw new RuntimeException('Shift Satpam sebelumnya belum clock out. Catat pulang terlebih dahulu.');
        }
        if ($user->isSecurityGuard() && $action === 'CHECK_OUT' && ! $openShift) {
            throw new RuntimeException('Tidak ada clock in Satpam yang masih terbuka. Ajukan koreksi jika lupa clock in.');
        }
        $attendanceDate = $openShift && $action === 'CHECK_OUT'
            ? $openShift->attendance_date->toDateString()
            : $now->toDateString();

        if ($geofenceEnabled && ! $office) {
            throw new RuntimeException('Koordinat kantor untuk branch Anda belum tersedia. Hubungi admin untuk melengkapi pemetaan kantor.');
        }

        if ($geofenceEnabled && $distance > $radius) {
            $this->logGeofence($user, $action, $latitude, $longitude, $accuracy, $office, $distance, $radius, 'OUTSIDE_RADIUS', $userAgent);
            throw new RuntimeException(sprintf(
                'Lokasi Anda berada %.0f meter dari %s. Batas absensi %d meter.',
                $distance,
                $office->office_name,
                $radius,
            ));
        }

        if (! $geofenceEnabled) {
            $this->logGeofence($user, $action, $latitude, $longitude, $accuracy, $office, $distance, $radius, $status, $userAgent);
        }

        $faceVerification = $user->isAdmin() || ! $this->faces->enabled()
            ? ['score' => null, 'model_version' => null]
            : $this->faces->verify($user, $faceCapture);

        $existing = Attendance::query()
            ->where('attendance_date', $attendanceDate)
            ->where('employee_id', $user->employee_id)
            ->where('action', $action)
            ->first();

        if ($existing) {
            throw new RuntimeException('Absensi '.($action === 'CHECK_IN' ? 'masuk' : 'pulang').' untuk tanggal ini sudah tercatat.');
        }

        try {
            $created = Attendance::create([
                'attendance_date' => $attendanceDate,
                'logged_at' => $now,
                'employee_id' => $user->employee_id,
                'employee_name' => $user->name,
                'department' => $user->department,
                'action' => $action,
                'note' => null,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'accuracy_m' => $accuracy,
                'source' => 'browser-geolocation',
                'user_agent' => $userAgent,
                'attendance_status' => $action === 'CHECK_IN'
                    ? ($user->isSecurityGuard() || ! $this->isLateAt($now) ? 'ON_TIME' : 'LATE')
                    : null,
                'office_id' => $office?->id,
                'distance_m' => $distance,
                'geofence_status' => $status,
                'face_score' => $faceVerification['score'],
                'face_verified_at' => $now,
                'face_model_version' => $faceVerification['model_version'],
            ]);
            $this->facts->refreshEmployeeDateSafely($user->employee_id, $attendanceDate);

            return $created;
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('Absensi ini baru saja tercatat di perangkat lain. Muat ulang halaman.');
        }
    }

    private function openSecurityShift(User $user, Carbon $now): ?Attendance
    {
        $checkIn = Attendance::query()
            ->where('employee_id', $user->employee_id)
            ->where('action', 'CHECK_IN')
            ->where('logged_at', '>=', $now->copy()->subHours(36))
            ->where('logged_at', '<=', $now)
            ->latest('logged_at')
            ->first();

        if (! $checkIn || Attendance::query()
            ->where('employee_id', $user->employee_id)
            ->where('action', 'CHECK_OUT')
            ->where('logged_at', '>=', $checkIn->logged_at)
            ->where('logged_at', '<=', $now)
            ->exists()) {
            return null;
        }

        return $checkIn;
    }

    public function allowsRangeCorrectionOn(?User $employee, Carbon $date): bool
    {
        if ($employee?->isSecurityGuard()) {
            return true;
        }
        if ($date->isSunday()) {
            return false;
        }

        return $this->scheduleFor($date) !== null;
    }

    public function applyCorrection(AttendanceRequest $request, bool $refreshFacts = true): void
    {
        $today = now(config('attendance.timezone'))->startOfDay();
        if ($request->attendance_date->toDateString() > $today->toDateString()) {
            throw new RuntimeException('Koreksi tanggal '.$request->attendance_date->format('d/m/Y')
                .' tidak dapat disetujui karena melebihi hari ini ('.$today->format('d/m/Y').' WIB).');
        }
        if ($request->isCorrectionRangeMember() && ! $this->allowsRangeCorrectionOn($request->user, $request->attendance_date)) {
            throw new RuntimeException('Koreksi tanggal '.$request->attendance_date->format('d/m/Y')
                .' merupakan hari libur dalam pengajuan rentang tanggal dan tidak dapat disetujui. Hari libur tidak dibuatkan absensi otomatis.');
        }
        DB::transaction(function () use ($request) {
            $existingIn = $this->findAttendance($request->employee_id, $request->attendance_date, 'CHECK_IN');
            $existingOut = $this->findAttendance($request->employee_id, $request->attendance_date, 'CHECK_OUT');
            $action = strtoupper((string) $request->correction_action);

            if (! in_array($action, ['CHECK_IN', 'CHECK_OUT', 'BOTH'], true)) {
                $action = ! $existingIn || $this->isLate($existingIn) ? 'CHECK_IN' : 'CHECK_OUT';
            }
            if ($action === 'CHECK_OUT' && ! $existingIn) {
                $action = 'BOTH';
            }
            if ($action === 'BOTH' && $existingIn && ! $this->isLate($existingIn)) {
                $action = 'CHECK_OUT';
            }

            $schedule = $this->scheduleFor($request->attendance_date);
            if (in_array($action, ['CHECK_IN', 'BOTH'], true)) {
                $time = $request->correction_time_in ?: ($schedule['start'] ?? config('attendance.default_clock_in'));
                $this->upsertCorrection($request, 'CHECK_IN', $time, $existingIn);
            }
            if (in_array($action, ['CHECK_OUT', 'BOTH'], true)) {
                $time = $request->correction_time_out ?: ($schedule['end'] ?? config('attendance.default_clock_out'));
                $this->upsertCorrection($request, 'CHECK_OUT', $time, $existingOut);
            }
        });

        if ($refreshFacts) {
            $this->facts->refreshEmployeeDateSafely($request->employee_id, $request->attendance_date);
        }
    }

    /**
     * Close an open attendance session for an approved overnight request.
     *
     * An overnight request is not leave: it represents a clock-in that
     * remains open across one or more dates. The automatic clock-out belongs
     * to the last date in the requested period and uses that day's scheduled
     * end time. Existing clock-outs are preserved and a missing clock-in is
     * never manufactured.
     */
    public function closeOvernight(AttendanceRequest $request, bool $refreshFacts = true): bool
    {
        $start = ($request->start_date ?? $request->attendance_date)->copy()->startOfDay();
        $end = ($request->end_date ?? $start)->copy()->startOfDay();

        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }

        $checkIn = Attendance::query()
            ->where('employee_id', $request->employee_id)
            ->whereBetween('attendance_date', [$start->toDateString(), $end->toDateString()])
            ->where('action', 'CHECK_IN')
            ->orderBy('logged_at')
            ->get()
            ->first(function (Attendance $attendance): bool {
                return ! Attendance::query()
                    ->where('employee_id', $attendance->employee_id)
                    ->where('attendance_date', $attendance->attendance_date->toDateString())
                    ->where('action', 'CHECK_OUT')
                    ->exists();
            });

        if (! $checkIn) {
            return false;
        }

        $existingCheckOut = Attendance::query()
            ->where('employee_id', $request->employee_id)
            ->where('attendance_date', $end->toDateString())
            ->where('action', 'CHECK_OUT')
            ->first();

        if ($existingCheckOut) {
            return false;
        }

        $schedule = $this->scheduleFor($end);
        $clockOut = $schedule['end'] ?? config('attendance.default_clock_out');
        $loggedAt = Carbon::parse($end->format('Y-m-d').' '.$this->normalizeTime($clockOut), config('attendance.timezone'));

        DB::transaction(function () use ($request, $end, $loggedAt, $checkIn): void {
            Attendance::create([
                'attendance_date' => $end->toDateString(),
                'logged_at' => $loggedAt,
                'employee_id' => $request->employee_id,
                'employee_name' => $request->employee_name,
                'department' => $request->department,
                'action' => 'CHECK_OUT',
                'note' => 'Clock out otomatis dari pengajuan lintas hari yang disetujui admin: '.$request->reason,
                'source' => 'overnight-approved',
                'attendance_status' => null,
                'office_id' => $checkIn->office_id,
                'geofence_status' => 'OVERNIGHT_APPROVED',
            ]);
        });

        if ($refreshFacts) {
            $this->facts->refreshEmployeeDateSafely($request->employee_id, $checkIn->attendance_date);
            $this->facts->refreshEmployeeDateSafely($request->employee_id, $end);
        }

        return true;
    }

    public function upsertImported(array $data): string
    {
        $key = Attendance::query()
            ->where('attendance_date', $data['attendance_date'])
            ->where('employee_id', $data['employee_id'])
            ->where('action', $data['action']);
        $existing = $key->orderByDesc('id')->first();
        $incomingCorrection = $this->isCorrectionSource($data['source'] ?? '', $data['note'] ?? '');

        if ($existing && $existing->isCorrection() && ! $incomingCorrection) {
            return 'skipped';
        }
        if ($existing && ! $incomingCorrection && $existing->logged_at && Carbon::parse($existing->logged_at)->greaterThan(Carbon::parse($data['logged_at']))) {
            return 'skipped';
        }

        $values = [
            'attendance_date' => $data['attendance_date'],
            'logged_at' => $data['logged_at'],
            'employee_id' => $data['employee_id'],
            'employee_name' => $data['employee_name'],
            'department' => $data['department'] ?? null,
            'action' => $data['action'],
            'note' => $data['note'] ?? null,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'accuracy_m' => $data['accuracy_m'] ?? null,
            'source' => $data['source'] ?? 'imported-excel',
            'user_agent' => $data['user_agent'] ?? null,
            'attendance_status' => $data['attendance_status'] ?? null,
            'office_id' => $data['office_id'] ?? null,
            'distance_m' => $data['distance_m'] ?? null,
            'geofence_status' => $data['geofence_status'] ?? null,
            'face_score' => $data['face_score'] ?? null,
            'face_verified_at' => $data['face_verified_at'] ?? null,
            'face_model_version' => $data['face_model_version'] ?? null,
        ];

        if ($existing) {
            $existing->update($values);

            return 'updated';
        }

        Attendance::create($values);

        return 'inserted';
    }

    public function geofenceEnabled(): bool
    {
        // Setting::get() is backed by a 1-hour cache; no DB hit on most requests.
        $setting = Setting::get('geofence_enabled');
        if ($setting === null) {
            return (bool) config('attendance.geofence_enabled');
        }

        return ! in_array(strtolower(trim((string) $setting)), ['0', 'false', 'off', 'no', 'nonaktif'], true);
    }

    public function setGeofenceEnabled(bool $enabled): void
    {
        Setting::updateOrCreate(['key' => 'geofence_enabled'], ['value' => $enabled ? 'true' : 'false']);
        // Model::saved event flushes the cache automatically.
    }

    private function upsertCorrection(AttendanceRequest $request, string $action, string $time, ?Attendance $current): void
    {
        $existingRows = Attendance::query()
            ->where('attendance_date', $request->attendance_date->toDateString())
            ->where('employee_id', $request->employee_id)
            ->where('action', $action)
            ->lockForUpdate()
            ->orderByDesc('id')
            ->get();

        $target = $existingRows->first(fn (Attendance $row) => $row->isCorrection())
            ?: $existingRows->first()
            ?: $current;
        $loggedAt = Carbon::parse($request->attendance_date->format('Y-m-d').' '.$this->normalizeTime($time), config('attendance.timezone'));
        $values = [
            'attendance_date' => $request->attendance_date->toDateString(),
            'logged_at' => $loggedAt,
            'employee_id' => $request->employee_id,
            'employee_name' => $request->employee_name,
            'department' => $request->department,
            'action' => $action,
            'note' => 'Koreksi '.strtolower($action === 'CHECK_IN' ? 'clock in' : 'clock out').' disetujui admin: '.$request->reason,
            'source' => 'attendance-error-approved',
            'attendance_status' => $action === 'CHECK_IN' ? ($this->isLateAt($loggedAt) ? 'LATE' : 'ON_TIME') : null,
        ];

        if ($target) {
            // Lokasi lama tetap dipertahankan saat koreksi hanya memperbaiki jam.
            $target->update($values);
        } else {
            Attendance::create($values);
        }

        $targetId = $target?->id;
        $existingRows->filter(fn (Attendance $row) => $row->id !== $targetId)->each->delete();
    }

    private function findAttendance(string $employeeId, $date, string $action): ?Attendance
    {
        return Attendance::query()
            ->where('attendance_date', $date instanceof Carbon ? $date->toDateString() : $date)
            ->where('employee_id', $employeeId)
            ->where('action', $action)
            ->first();
    }

    private function isLate(Attendance $attendance): bool
    {
        // When a schedule exists, the local clock-in time is authoritative.
        // Legacy imports may contain a stale LATE label even for an early
        // arrival, so only use that label when no timestamp is available.
        return $attendance->logged_at
            ? $this->isLateAt($attendance->logged_at)
            : $attendance->attendance_status === 'LATE';
    }

    private function isLateAt(?Carbon $loggedAt): bool
    {
        if (! $loggedAt) {
            return false;
        }

        $schedule = $this->scheduleFor($loggedAt);

        // Hari libur tetap boleh dicatat secara fleksibel, tetapi tidak dianggap terlambat.
        if (! $schedule) {
            return false;
        }

        return $loggedAt->format('H:i') > $schedule['start'];
    }

    private function normalizeAction(string $action): string
    {
        $action = strtoupper(trim($action));

        return match ($action) {
            'CHECK_IN', 'CLOCK_IN', 'MASUK' => 'CHECK_IN',
            'CHECK_OUT', 'CLOCK_OUT', 'PULANG' => 'CHECK_OUT',
            default => throw new RuntimeException('Action absensi tidak valid.'),
        };
    }

    private function normalizeTime(string $time): string
    {
        $time = trim(str_replace('.', ':', $time));
        foreach (['H:i', 'H:i:s', 'G:i', 'G:i:s'] as $format) {
            try {
                return Carbon::createFromFormat($format, $time)->format('H:i:s');
            } catch (\Throwable) {
                // Lanjut ke format berikutnya.
            }
        }
        throw new RuntimeException('Format jam koreksi tidak valid. Gunakan HH:MM.');
    }

    private function isCorrectionSource(string $source, string $note): bool
    {
        return strtolower(trim($source)) === 'attendance-error-approved'
            || str_starts_with(strtolower(trim($note)), 'koreksi clock');
    }

    private function logGeofence(User $user, string $action, float $latitude, float $longitude, ?float $accuracy, $officeMatch, ?float $distance, ?int $radius, string $status, ?string $userAgent): void
    {
        GeofenceLog::create([
            'logged_at' => Carbon::now(config('attendance.timezone')),
            'employee_id' => $user->employee_id,
            'expected_action' => $action,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'accuracy_m' => $accuracy,
            'office_id' => $officeMatch?->id,
            'office_name' => $officeMatch?->office_name,
            'distance_m' => $distance,
            'radius_m' => $radius,
            'status' => $status,
            'source' => 'browser-geolocation',
            'user_agent' => $userAgent,
        ]);
    }
}
