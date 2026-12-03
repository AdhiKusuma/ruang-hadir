<?php

namespace App\Services;

use App\Models\AttendanceRequest;
use App\Models\GeofenceLog;
use App\Models\ImportBatch;
use App\Models\Office;
use App\Models\PinResetRequest;
use App\Models\Setting;
use App\Services\AttendanceFactService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Reader\Csv;

class SpreadsheetImportService
{
    /** @var array<string, string> */
    private array $pinHashCache = [];

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceFactService $facts,
    )
    {
    }

    public function import(string $path, string $filename, string $dataset, User $actor, ?string $sheetName = null): ImportBatch
    {
        // Satu workbook biasanya memakai PIN awal yang sama untuk banyak akun.
        // Cache hanya selama satu proses import agar tidak mengulang bcrypt.
        $this->pinHashCache = [];
        $batch = ImportBatch::create([
            'filename' => $filename,
            'dataset' => $dataset,
            'imported_by' => $actor->id,
            'started_at' => now(),
        ]);

        $stats = ['rows_read' => 0, 'rows_inserted' => 0, 'rows_updated' => 0, 'rows_skipped' => 0, 'error_count' => 0, 'errors' => []];
        $affectedDates = [];

        try {
            $sheet = $this->loadSheet($path, $dataset, $sheetName);
            $rows = $sheet->toArray('', true, true, false);
            $headerIndex = $this->findHeaderIndex($rows, $dataset);
            $headers = $this->headers($rows[$headerIndex] ?? []);
            if ($dataset === 'attendance' && !in_array('employee_id', $headers, true)) {
                // attendance_import_clean.txt dan export lama tertentu tidak
                // memiliki baris header. Pertahankan urutan 13 kolom lama.
                $headerIndex = -1;
                $headers = [
                    'logged_at', 'date_key', 'employee_id', 'employee_name',
                    'department', 'action', 'note', 'latitude', 'longitude',
                    'accuracy_m', 'source', 'user_agent', 'attendance_status',
                ];
            }

            DB::transaction(function () use (&$stats, &$affectedDates, $rows, $headerIndex, $headers, $dataset) {
                foreach (array_slice($rows, $headerIndex + 1) as $rowNumber => $row) {
                    if ($this->isBlankRow($row)) continue;
                    if (++$stats['rows_read'] > config('attendance.max_import_rows')) {
                        throw new \RuntimeException('Jumlah baris melebihi batas import yang diizinkan.');
                    }

                    try {
                        $data = $this->rowData($headers, $row);
                        $result = match ($dataset) {
                            'employees' => $this->importEmployee($data),
                            'offices' => $this->importOffice($data),
                            'attendance' => $this->importAttendance($data),
                            'branch_map' => $this->importBranchMap($data),
                            'geofence_logs' => $this->importGeofenceLog($data),
                            'attendance_requests' => $this->importAttendanceRequest($data),
                            'pin_reset_requests' => $this->importPinResetRequest($data),
                            'admins' => $this->importAdmin($data),
                            'settings' => $this->importSetting($data),
                            default => throw new \RuntimeException('Dataset import tidak didukung.'),
                        };
                        if ($dataset === 'attendance') {
                            $affectedDates[] = $this->dateTime($data['date_key'] ?? $data['attendance_date'] ?? $data['logged_at'] ?? null)->toDateString();
                        } elseif ($dataset === 'attendance_requests') {
                            $affectedDates[] = $this->dateTime($data['attendance_date'] ?? $data['date_key'] ?? null)->toDateString();
                        }
                        $stats[$result === 'inserted' ? 'rows_inserted' : ($result === 'updated' ? 'rows_updated' : 'rows_skipped')]++;
                    } catch (\Throwable $error) {
                        $stats['error_count']++;
                        $stats['errors'][] = 'Baris ' . ($rowNumber + $headerIndex + 2) . ': ' . $error->getMessage();
                    }
                }
            });
            if ($affectedDates !== []) {
                $this->facts->refreshDatesSafely($affectedDates);
            }
            if (in_array($dataset, ['offices', 'attendance', 'geofence_logs'], true)) {
                Cache::forget('admin:sampling-rows:v1');
            }
        } catch (\Throwable $error) {
            $stats['error_count']++;
            $stats['errors'][] = $error->getMessage();
        }

        $batch->update([
            ...$stats,
            'errors' => array_slice($stats['errors'], 0, 100),
            'finished_at' => now(),
        ]);

        return $batch->fresh();
    }

    private function loadSheet(string $path, string $dataset, ?string $sheetName)
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($extension, ['csv', 'txt'], true)) {
            $reader = new Csv();
            $reader->setDelimiter($extension === 'txt' ? "\t" : ',');
            $reader->setEnclosure('"');
            $reader->setInputEncoding('UTF-8');
            $spreadsheet = $reader->load($path);
            return $spreadsheet->getActiveSheet();
        }

        // Workbook besar tidak boleh dibaca lengkap dengan formatting dan
        // seluruh sheet. Ambil nama sheet dulu, lalu load satu sheet saja.
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $reader->setAllowExternalImages(false);

        $sheetNames = $reader->listWorksheetNames($path);
        $selectedName = $this->selectSheetName($sheetNames, $dataset, $sheetName);
        if ($selectedName !== null) {
            $reader->setLoadSheetsOnly($selectedName);
        }

        $spreadsheet = $reader->load(
            $path,
            IReader::READ_DATA_ONLY | IReader::SKIP_EMPTY_CELLS | IReader::DONT_ALLOW_EXTERNAL_IMAGES,
        );

        return $selectedName && $spreadsheet->sheetNameExists($selectedName)
            ? $spreadsheet->getSheetByName($selectedName)
            : $spreadsheet->getActiveSheet();
    }

    private function selectSheetName(array $sheetNames, string $dataset, ?string $requestedName): ?string
    {
        if ($requestedName) {
            foreach ($sheetNames as $name) {
                if (strcasecmp($name, $requestedName) === 0) return $name;
            }
        }

        $tokens = match ($dataset) {
            'employees' => ['employees', 'employee', 'pegawai'],
            'offices' => ['officelocations', 'office', 'kantor', 'master'],
            'branch_map' => ['branchmap', 'branch_map'],
            'geofence_logs' => ['geofencelogs', 'geofence'],
            'attendance_requests' => ['overnightrequests', 'attendance_requests', 'requests'],
            'pin_reset_requests' => ['pinresetrequests', 'pin_reset'],
            'admins' => ['admins', 'admin'],
            'settings' => ['config', 'settings', 'setting'],
            default => ['attendance', 'absensi', 'data lengkap'],
        };

        foreach ($sheetNames as $name) {
            $normalized = strtolower($name);
            foreach ($tokens as $token) {
                if (str_contains($normalized, $token)) return $name;
            }
        }

        return $sheetNames[0] ?? null;
    }

    private function findHeaderIndex(array $rows, string $dataset): int
    {
        $needles = match ($dataset) {
            'employees' => ['employee_id', 'name', 'branch'],
            'offices' => ['office_name', 'office_latitude', 'office_longitude'],
            'branch_map' => ['employee_id', 'name', 'branch'],
            'geofence_logs' => ['logged_at', 'employee_id', 'action'],
            'attendance_requests' => ['request_id', 'employee_id', 'request_type'],
            'pin_reset_requests' => ['request_id', 'employee_id', 'status'],
            'admins' => ['admin_id', 'name', 'pin'],
            'settings' => ['key', 'value'],
            default => ['logged_at', 'employee_id', 'action'],
        };

        foreach (array_slice($rows, 0, 20) as $index => $row) {
            $headers = $this->headers($row);
            $matches = count(array_intersect($needles, $headers));
            if ($matches >= 2) return $index;
        }

        return 0;
    }

    private function headers(array $row): array
    {
        return array_map(function ($value) {
            $value = strtolower(trim((string) $value));
            $value = preg_replace('/[^a-z0-9]+/', '_', $value);
            return trim($value, '_');
        }, array_values($row));
    }

    private function rowData(array $headers, array $row): array
    {
        $data = [];
        foreach ($headers as $index => $header) {
            if ($header !== '') $data[$header] = $row[$index] ?? null;
        }

        return $data;
    }

    private function importEmployee(array $data): string
    {
        $employeeId = trim((string) ($data['employee_id'] ?? $data['id'] ?? ''));
        $name = trim((string) ($data['name'] ?? $data['employee_name'] ?? ''));
        if ($employeeId === '' || $name === '') throw new \RuntimeException('employee_id dan name wajib diisi.');

        $user = User::firstOrNew(['employee_id' => $employeeId]);
        $user->name = $name;
        $user->department = trim((string) ($data['department'] ?? '')) ?: $user->department;
        $user->branch = trim((string) ($data['branch'] ?? $data['office_name'] ?? '')) ?: $user->branch;
        $user->role = $user->role ?: 'employee';
        $user->active = $this->booleanValue($data['active'] ?? true);
        $pin = trim((string) ($data['pin'] ?? ''));
        if ($pin !== '' && str_starts_with(strtolower($pin), 'sha256$')) {
            $user->legacy_pin_hash = $pin;
            if (!$user->exists || !$user->password) {
                $user->password = $this->hashPin('__legacy_pin_import__');
            }
        } elseif (!$user->exists && $pin === '') {
            $user->password = $this->hashPin(substr(preg_replace('/\D/', '', $employeeId), -4) ?: '0000');
        } elseif ($pin !== '') {
            $user->password = $this->hashPin($pin);
            $user->legacy_pin_hash = null;
        }
        $created = !$user->exists;
        $user->save();

        return $created ? 'inserted' : 'updated';
    }

    private function importBranchMap(array $data): string
    {
        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        $name = trim((string) ($data['name'] ?? $data['employee_name'] ?? ''));
        $branch = trim((string) ($data['branch'] ?? $data['branch_name'] ?? ''));
        if ($employeeId === '' || $name === '' || $branch === '') {
            throw new \RuntimeException('employee_id, name, dan branch wajib diisi.');
        }

        return $this->importEmployee([
            'employee_id' => $employeeId,
            'name' => $name,
            'branch' => $branch,
        ]);
    }

    private function importOffice(array $data): string
    {
        $name = trim((string) ($data['office_name'] ?? $data['name'] ?? $data['branch'] ?? ''));
        if ($name === '') throw new \RuntimeException('office_name wajib diisi.');

        $branchCode = trim((string) ($data['branch_code'] ?? $data['code'] ?? '')) ?: null;
        $office = Office::query()->where('office_name', $name)->when($branchCode, fn ($query) => $query->where('branch_code', $branchCode))->first();
        $office ??= new Office();
        $office->branch_code = $branchCode;
        $office->branch_name = trim((string) ($data['branch_name'] ?? $data['branch'] ?? '')) ?: $office->branch_name;
        $office->office_type = trim((string) ($data['office_type'] ?? $data['type'] ?? '')) ?: $office->office_type;
        $office->office_name = $name;
        $office->latitude = $this->number($data['office_latitude'] ?? $data['latitude'] ?? null);
        $office->longitude = $this->number($data['office_longitude'] ?? $data['longitude'] ?? null);
        $office->radius_m = (int) ($this->number($data['radius_m'] ?? null) ?: config('attendance.default_radius_m'));
        $office->active = $this->booleanValue($data['active'] ?? true);
        $created = !$office->exists;
        $office->save();

        return $created ? 'inserted' : 'updated';
    }

    private function importAttendance(array $data): string
    {
        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        $action = strtoupper(trim((string) ($data['action'] ?? '')));
        if ($employeeId === '' || !in_array($action, ['CHECK_IN', 'CHECK_OUT'], true)) {
            throw new \RuntimeException('employee_id atau action tidak valid.');
        }

        $loggedAt = $this->dateTime($data['logged_at'] ?? null);
        $attendanceDate = $this->dateTime($data['date_key'] ?? $data['attendance_date'] ?? $loggedAt)->toDateString();
        $officeName = trim((string) ($data['office_name'] ?? ''));
        $office = $officeName ? Office::where('office_name', $officeName)->first() : null;

        return $this->attendance->upsertImported([
            'attendance_date' => $attendanceDate,
            'logged_at' => $loggedAt,
            'employee_id' => $employeeId,
            'employee_name' => trim((string) ($data['employee_name'] ?? $data['name'] ?? '')) ?: $employeeId,
            'department' => trim((string) ($data['department'] ?? '')) ?: null,
            'action' => $action,
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
            'latitude' => $this->number($data['latitude'] ?? null),
            'longitude' => $this->number($data['longitude'] ?? null),
            'accuracy_m' => $this->number($data['accuracy_m'] ?? null),
            'source' => trim((string) ($data['source'] ?? '')) ?: 'imported-excel',
            'user_agent' => trim((string) ($data['user_agent'] ?? '')) ?: null,
            'attendance_status' => trim((string) ($data['attendance_status'] ?? '')) ?: null,
            'office_id' => $office?->id,
            'distance_m' => $this->number($data['distance_m'] ?? null),
            'geofence_status' => trim((string) ($data['geofence_status'] ?? '')) ?: null,
        ]);
    }

    private function importGeofenceLog(array $data): string
    {
        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        if ($employeeId === '') throw new \RuntimeException('employee_id wajib diisi.');

        $loggedAt = $this->dateTime($data['logged_at'] ?? null);
        $action = $this->normalizeAction($data['action'] ?? $data['expected_action'] ?? '');
        $officeName = trim((string) ($data['office_name'] ?? '')) ?: null;
        $office = $officeName ? Office::where('office_name', $officeName)->first() : null;
        $latitude = $this->number($data['latitude'] ?? null);
        $longitude = $this->number($data['longitude'] ?? null);

        $existing = GeofenceLog::query()
            ->where('employee_id', $employeeId)
            ->where('logged_at', $loggedAt)
            ->where('expected_action', $action)
            ->when($latitude !== null, fn ($query) => $query->where('latitude', $latitude))
            ->when($longitude !== null, fn ($query) => $query->where('longitude', $longitude))
            ->first();

        $values = [
            'logged_at' => $loggedAt,
            'employee_id' => $employeeId,
            'employee_name' => trim((string) ($data['employee_name'] ?? '')) ?: null,
            'department' => trim((string) ($data['department'] ?? '')) ?: null,
            'branch' => trim((string) ($data['branch'] ?? '')) ?: null,
            'expected_action' => $action,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'accuracy_m' => $this->number($data['accuracy_m'] ?? null),
            'office_id' => $office?->id,
            'office_name' => $officeName,
            'distance_m' => $this->number($data['distance_m'] ?? null),
            'radius_m' => (int) ($this->number($data['radius_m'] ?? null) ?: config('attendance.default_radius_m')),
            'status' => strtoupper(trim((string) ($data['status'] ?? '')) ?: 'UNKNOWN'),
            'source' => trim((string) ($data['source'] ?? '')) ?: 'imported-excel',
            'user_agent' => trim((string) ($data['user_agent'] ?? '')) ?: null,
        ];

        if ($existing) {
            $existing->update($values);
            return 'updated';
        }

        GeofenceLog::create($values);
        return 'inserted';
    }

    private function importAttendanceRequest(array $data): string
    {
        $requestId = trim((string) ($data['request_id'] ?? '')) ?: 'IMPORT-' . strtoupper(Str::random(20));
        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        if ($employeeId === '') throw new \RuntimeException('employee_id wajib diisi.');

        $attendanceDate = $this->dateTime($data['attendance_date'] ?? $data['date_key'] ?? null)->toDateString();
        $submittedAt = $this->dateTime($data['created_at'] ?? $data['submitted_at'] ?? $attendanceDate);
        $requestType = strtoupper(trim((string) ($data['request_type'] ?? $data['type'] ?? 'OVERNIGHT')));
        $correctionAction = $this->normalizeCorrectionAction($data['correction_action'] ?? null);
        $correctionTime = $this->timeValue($data['correction_time'] ?? null);
        $correctionTimeIn = $this->timeValue($data['correction_time_in'] ?? null);
        $correctionTimeOut = $this->timeValue($data['correction_time_out'] ?? null);

        if ($correctionAction === 'CHECK_IN' && !$correctionTimeIn) $correctionTimeIn = $correctionTime;
        if ($correctionAction === 'CHECK_OUT' && !$correctionTimeOut) $correctionTimeOut = $correctionTime;
        if ($correctionAction === 'BOTH' && !$correctionTimeIn) $correctionTimeIn = $correctionTime;
        if ($correctionAction === 'BOTH' && !$correctionTimeOut) $correctionTimeOut = $correctionTime;

        $values = [
            'request_id' => $requestId,
            'submitted_at' => $submittedAt,
            'attendance_date' => $attendanceDate,
            'employee_id' => $employeeId,
            'employee_name' => trim((string) ($data['employee_name'] ?? $employeeId)),
            'department' => trim((string) ($data['department'] ?? '')) ?: null,
            'request_type' => $requestType,
            'correction_action' => $correctionAction,
            'correction_time_in' => $correctionTimeIn,
            'correction_time_out' => $correctionTimeOut,
            'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
            'attachment_path' => trim((string) ($data['attachment_url'] ?? $data['attachment_path'] ?? $data['attachment_name'] ?? '')) ?: null,
            'status' => strtoupper(trim((string) ($data['status'] ?? 'PENDING'))),
            'admin_note' => trim((string) ($data['admin_note'] ?? '')) ?: null,
            'reviewed_at' => $this->nullableDateTime($data['reviewed_at'] ?? null),
            'reviewed_by' => $this->reviewerId($data['reviewed_by'] ?? null),
        ];

        $existing = AttendanceRequest::where('request_id', $requestId)->first();
        if ($existing) {
            $existing->update($values);
            return 'updated';
        }

        AttendanceRequest::create($values);
        return 'inserted';
    }

    private function importPinResetRequest(array $data): string
    {
        $requestId = trim((string) ($data['request_id'] ?? ''));
        if ($requestId === '') throw new \RuntimeException('request_id wajib diisi.');

        $values = [
            'request_id' => $requestId,
            'created_at_source' => $this->nullableDateTime($data['created_at'] ?? null),
            'employee_id' => trim((string) ($data['employee_id'] ?? '')),
            'employee_name' => trim((string) ($data['employee_name'] ?? '')) ?: '-',
            'department' => trim((string) ($data['department'] ?? '')) ?: null,
            'email' => trim((string) ($data['email'] ?? '')) ?: null,
            'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
            'status' => strtoupper(trim((string) ($data['status'] ?? 'PENDING'))),
            'admin_note' => trim((string) ($data['admin_note'] ?? '')) ?: null,
            'reviewed_at' => $this->nullableDateTime($data['reviewed_at'] ?? null),
            'reviewed_by' => trim((string) ($data['reviewed_by'] ?? '')) ?: null,
            'attachment_name' => trim((string) ($data['attachment_name'] ?? '')) ?: null,
            'attachment_url' => trim((string) ($data['attachment_url'] ?? '')) ?: null,
            'attachment_file_id' => trim((string) ($data['attachment_file_id'] ?? '')) ?: null,
            'notification_status' => trim((string) ($data['notification_status'] ?? '')) ?: null,
        ];

        $existing = PinResetRequest::where('request_id', $requestId)->first();
        if ($existing) {
            $existing->update($values);
            return 'updated';
        }

        PinResetRequest::create($values);
        return 'inserted';
    }

    private function importAdmin(array $data): string
    {
        $adminId = trim((string) ($data['admin_id'] ?? $data['employee_id'] ?? ''));
        $name = trim((string) ($data['name'] ?? ''));
        if ($adminId === '' || $name === '') throw new \RuntimeException('admin_id dan name wajib diisi.');

        $user = User::firstOrNew(['employee_id' => $adminId]);
        $user->name = $name;
        $user->role = 'admin';
        $user->branch = $user->branch ?: 'Kantor Pusat';
        $user->active = $this->booleanValue($data['active'] ?? true);
        $pin = trim((string) ($data['pin'] ?? ''));
        if ($pin !== '' && str_starts_with(strtolower($pin), 'sha256$')) {
            $user->legacy_pin_hash = $pin;
            if (!$user->exists || !$user->password) $user->password = $this->hashPin('__legacy_pin_import__');
        } elseif ($pin !== '') {
            $user->password = $this->hashPin($pin);
            $user->legacy_pin_hash = null;
        } elseif (!$user->exists) {
            $user->password = $this->hashPin('__legacy_admin_import__');
        }

        $created = !$user->exists;
        $user->save();
        return $created ? 'inserted' : 'updated';
    }

    private function importSetting(array $data): string
    {
        $key = trim((string) ($data['key'] ?? ''));
        if ($key === '') throw new \RuntimeException('key wajib diisi.');

        $setting = Setting::updateOrCreate(['key' => $key], ['value' => $data['value'] ?? null]);
        return $setting->wasRecentlyCreated ? 'inserted' : 'updated';
    }

    private function dateTime($value): Carbon
    {
        if ($value instanceof \DateTimeInterface) return Carbon::instance($value)->setTimezone(config('attendance.timezone'));
        if (is_numeric($value)) return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->setTimezone(config('attendance.timezone'));
        $value = trim((string) $value);
        if ($value === '') throw new \RuntimeException('Tanggal/jam wajib diisi.');
        return Carbon::parse($value, config('attendance.timezone'));
    }

    private function number($value): ?float
    {
        if ($value === null || trim((string) $value) === '') return null;
        $value = str_replace([' ', ','], ['', '.'], (string) $value);
        return is_numeric($value) ? (float) $value : null;
    }

    private function normalizeAction($value): string
    {
        return match (strtoupper(trim((string) $value))) {
            'CHECK_IN', 'CLOCK_IN', 'MASUK' => 'CHECK_IN',
            'CHECK_OUT', 'CLOCK_OUT', 'PULANG' => 'CHECK_OUT',
            default => throw new \RuntimeException('Action tidak valid.'),
        };
    }

    private function normalizeCorrectionAction($value): ?string
    {
        $value = strtoupper(trim((string) $value));
        return match ($value) {
            'CHECK_IN', 'CLOCK_IN', 'KOREKSI CLOCK IN', 'MASUK' => 'CHECK_IN',
            'CHECK_OUT', 'CLOCK_OUT', 'KOREKSI CLOCK OUT', 'PULANG' => 'CHECK_OUT',
            'BOTH', 'CHECK_IN_AND_OUT', 'CLOCK_IN_AND_OUT' => 'BOTH',
            default => $value === '' ? null : $value,
        };
    }

    private function timeValue($value): ?string
    {
        if ($value === null || trim((string) $value) === '') return null;
        if (is_numeric($value)) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->format('H:i:s');
        }

        $value = str_replace('.', ':', trim((string) $value));
        foreach (['H:i:s', 'H:i', 'G:i:s', 'G:i'] as $format) {
            try {
                return Carbon::createFromFormat($format, $value)->format('H:i:s');
            } catch (\Throwable) {
                // Coba format berikutnya.
            }
        }

        return null;
    }

    private function nullableDateTime($value): ?Carbon
    {
        if ($value === null || trim((string) $value) === '') return null;
        return $this->dateTime($value);
    }

    private function reviewerId($value): ?int
    {
        $value = trim((string) $value);
        if ($value === '') return null;
        if (ctype_digit($value)) return (int) $value;

        return User::query()
            ->where('employee_id', $value)
            ->orWhereRaw('LOWER(name) = ?', [mb_strtolower($value)])
            ->value('id');
    }

    private function hashPin(string $pin): string
    {
        return $this->pinHashCache[$pin] ??= Hash::make($pin);
    }

    private function booleanValue($value): bool
    {
        return !in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'nonaktif', 'inactive'], true);
    }

    private function isBlankRow(array $row): bool
    {
        return count(array_filter($row, fn ($value) => trim((string) $value) !== '')) === 0;
    }
}
