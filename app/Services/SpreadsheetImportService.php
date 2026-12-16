<?php

namespace App\Services;

use App\Models\AttendanceRequest;
use App\Models\GeofenceLog;
use App\Models\ImportBatch;
use App\Models\Office;
use App\Models\PinResetRequest;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class SpreadsheetImportService
{
    private const HEADER_SCAN_ROWS = 20;

    /** @var array<string, string> */
    private array $pinHashCache = [];
    private bool $allowLowGpsAccuracy = false;
    private ?Collection $officeReferenceCandidates = null;

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceFactService $facts,
    ) {}

    public function import(string $path, string $filename, string $dataset, User $actor, ?string $sheetName = null, bool $allowLowGpsAccuracy = false): ImportBatch
    {
        $this->allowLowGpsAccuracy = $dataset === 'attendance' && $allowLowGpsAccuracy;
        $this->officeReferenceCandidates = null;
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
            $source = $this->sourceInfo($path, $dataset, $sheetName);
            $headerRows = $this->readSourceRows($source, 1, self::HEADER_SCAN_ROWS);
            $headerRowsForDetection = array_values($headerRows);
            $headerIndex = $this->findHeaderIndex($headerRowsForDetection, $dataset);
            $headerRow = $headerRowsForDetection[$headerIndex] ?? [];
            $headerRowNumbers = array_keys($headerRows);
            $headerRowNumber = (int) ($headerRowNumbers[$headerIndex] ?? 1);
            $headers = $this->canonicalHeaders($this->headers($headerRow), $dataset);
            if ($dataset === 'attendance' && ! in_array('employee_id', $headers, true)) {
                // attendance_import_clean.txt dan export lama tertentu tidak
                // memiliki baris header. Pertahankan urutan 13 kolom lama.
                $headerRowNumber = 0;
                $headers = [
                    'logged_at', 'attendance_date', 'employee_id', 'employee_name',
                    'department', 'action', 'note', 'latitude', 'longitude',
                    'accuracy_m', 'source', 'user_agent', 'attendance_status',
                ];
            }
            $this->validateImportHeaders($headers, $dataset);

            DB::transaction(function () use (&$stats, &$affectedDates, $source, $headerRowNumber, $headers, $dataset) {
                $chunkSize = max(1, (int) config('attendance.import_chunk_size', 500));
                $maxRows = max(1, (int) config('attendance.max_import_rows', 10000));
                $firstDataRow = max(1, $headerRowNumber + 1);

                for ($chunkStart = $firstDataRow; $chunkStart <= $source['total_rows']; $chunkStart += $chunkSize) {
                    $chunkEnd = min($source['total_rows'], $chunkStart + $chunkSize - 1);
                    $rows = $this->readSourceRows($source, $chunkStart, $chunkEnd);

                    foreach ($rows as $absoluteRowNumber => $row) {
                        if ($this->isBlankRow($row)) {
                            continue;
                        }
                        if (++$stats['rows_read'] > $maxRows) {
                            throw new \RuntimeException('Jumlah baris melebihi batas import yang diizinkan ('.$maxRows.' baris).');
                        }

                        $data = [];
                        try {
                            $data = $this->rowData($headers, array_values($row));
                            $this->validateImportRow($data, $dataset);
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
                                $importedRequest = AttendanceRequest::query()
                                    ->where('request_id', $data['request_id'] ?? null)
                                    ->first();
                                if ($importedRequest) {
                                    $this->appendApprovedLeaveDates($affectedDates, $importedRequest);
                                }
                            }
                            $stats[$result === 'inserted' ? 'rows_inserted' : ($result === 'updated' ? 'rows_updated' : 'rows_skipped')]++;
                        } catch (\Throwable $error) {
                            $stats['error_count']++;
                            $stats['errors'][] = 'Baris '.((int) $absoluteRowNumber).': '
                                .$this->importRowIdentity($data, $dataset).$error->getMessage();
                        }
                    }
                }
            });
            if ($dataset === 'attendance_requests' && $affectedDates !== []) {
                $correctionDates = array_values(array_unique($affectedDates));
                AttendanceRequest::query()
                    ->whereIn('request_type', ['ATTENDANCE_ERROR', 'OVERNIGHT'])
                    ->where('status', 'APPROVED')
                    ->whereIn('attendance_date', $correctionDates)
                    ->orderBy('id')
                    ->get()
                    ->each(function (AttendanceRequest $attendanceRequest) use (&$stats, &$affectedDates): void {
                        try {
                            // An imported APPROVED request already represents a
                            // completed approval, so replay its idempotent
                            // attendance effect without refreshing the fact row
                            // once per request.
                            if ($attendanceRequest->request_type === 'OVERNIGHT') {
                                $this->attendance->closeOvernight($attendanceRequest, false);
                            } else {
                                $this->attendance->applyCorrection($attendanceRequest, false);
                            }
                            $affectedDates[] = ($attendanceRequest->start_date ?? $attendanceRequest->attendance_date)->toDateString();
                            $affectedDates[] = ($attendanceRequest->end_date ?? $attendanceRequest->start_date ?? $attendanceRequest->attendance_date)->toDateString();
                        } catch (\Throwable $error) {
                            $stats['error_count']++;
                            $stats['errors'][] = 'Koreksi '.$attendanceRequest->request_id.': '.$error->getMessage();
                        }
                    });
            }
            if ($affectedDates !== []) {
                $this->facts->refreshDatesSafely($affectedDates);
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

    private function importRowIdentity(array $data, string $dataset): string
    {
        $parts = [];
        if ($dataset === 'attendance_requests' && $this->hasValue($data['request_id'] ?? null)) {
            $parts[] = 'ID pengajuan '.trim((string) $data['request_id']);
        }
        if (in_array($dataset, ['attendance', 'attendance_requests', 'geofence_logs'], true)) {
            if ($this->hasValue($data['employee_id'] ?? null)) {
                $parts[] = 'ID pegawai '.trim((string) $data['employee_id']);
            }
            if ($this->hasValue($data['employee_name'] ?? null)) {
                $parts[] = trim((string) $data['employee_name']);
            }
            if ($dataset === 'attendance' && $this->hasValue($data['action'] ?? null)) {
                $parts[] = trim((string) $data['action']);
            }
        }

        return $parts === [] ? '' : implode(' · ', $parts).' — ';
    }

    /**
     * Resolve lightweight metadata without loading the workbook cells.
     * The actual rows are read in small windows by readSourceRows().
     *
     * @return array{path:string, extension:string, delimiter:?string, sheet_name:?string, total_rows:int, max_column:string}
     */
    private function sourceInfo(string $path, string $dataset, ?string $sheetName): array
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $isText = in_array($extension, ['csv', 'txt'], true);
        $delimiter = $isText ? ($extension === 'txt' ? "\t" : $this->detectCsvDelimiter($path)) : null;

        if ($isText) {
            [$totalRows, $totalColumns] = $this->textSourceInfo($path, $delimiter ?? ',');
            $maxColumns = max(1, (int) config('attendance.import_max_columns', 64));
            if ($totalColumns > $maxColumns) {
                throw new \RuntimeException('File memiliki '.$totalColumns.' kolom terpakai. Maksimal '.$maxColumns.' kolom agar import tetap aman. Hapus kolom kosong di sebelah kanan lalu simpan ulang.');
            }

            return [
                'path' => $path,
                'extension' => $extension,
                'delimiter' => $delimiter,
                'sheet_name' => null,
                'total_rows' => max(1, $totalRows),
                'max_column' => Coordinate::stringFromColumnIndex(max(1, $totalColumns)),
            ];
        }

        $reader = IOFactory::createReaderForFile($path);

        $selectedName = null;
        if (! $isText) {
            $selectedName = $this->selectSheetName($reader->listWorksheetNames($path), $dataset, $sheetName);
        }

        $worksheetInfo = $reader->listWorksheetInfo($path);
        $selectedInfo = $worksheetInfo[0] ?? [];
        if ($selectedName !== null) {
            foreach ($worksheetInfo as $info) {
                if (($info['worksheetName'] ?? null) === $selectedName) {
                    $selectedInfo = $info;
                    break;
                }
            }
        }

        $totalColumns = max(1, (int) ($selectedInfo['totalColumns'] ?? 1));
        $maxColumns = max(1, (int) config('attendance.import_max_columns', 64));
        if ($totalColumns > $maxColumns) {
            throw new \RuntimeException('Workbook memiliki '.$totalColumns.' kolom terpakai. Maksimal '.$maxColumns.' kolom agar import tetap aman. Hapus kolom/format kosong di sebelah kanan lalu simpan ulang.');
        }

        return [
            'path' => $path,
            'extension' => $extension,
            'delimiter' => $delimiter,
            'sheet_name' => $selectedName,
            'total_rows' => max(1, (int) ($selectedInfo['totalRows'] ?? 1)),
            'max_column' => Coordinate::stringFromColumnIndex($totalColumns),
        ];
    }

    private function createReader(array $source): IReader
    {
        $reader = IOFactory::createReaderForFile($source['path']);
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $reader->setAllowExternalImages(false);
        if ($source['sheet_name'] !== null) {
            $reader->setLoadSheetsOnly($source['sheet_name']);
        }

        return $reader;
    }

    /**
     * Read only one row window. The returned keys are the actual spreadsheet
     * row numbers so validation messages always point to the source row.
     */
    private function readSourceRows(array $source, int $startRow, int $endRow): array
    {
        if (in_array($source['extension'], ['csv', 'txt'], true)) {
            return $this->readTextRows($source, $startRow, $endRow);
        }

        $reader = $this->createReader($source);
        $reader->setReadFilter(new class($startRow, $endRow) implements IReadFilter
        {
            public function __construct(private readonly int $startRow, private readonly int $endRow) {}

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row >= $this->startRow && $row <= $this->endRow;
            }
        });

        $spreadsheet = $reader->load(
            $source['path'],
            IReader::READ_DATA_ONLY | IReader::SKIP_EMPTY_CELLS | IReader::DONT_ALLOW_EXTERNAL_IMAGES,
        );

        try {
            $sheet = $source['sheet_name'] !== null && $spreadsheet->sheetNameExists($source['sheet_name'])
                ? $spreadsheet->getSheetByName($source['sheet_name'])
                : $spreadsheet->getActiveSheet();

            return $sheet->rangeToArray(
                'A'.$startRow.':'.$source['max_column'].$endRow,
                '',
                true,
                true,
                true,
            );
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
            gc_collect_cycles();
        }
    }

    /**
     * Inspect a CSV/TXT file without creating a PhpSpreadsheet worksheet.
     *
     * @return array{0:int, 1:int}
     */
    private function textSourceInfo(string $path, string $delimiter): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('File import tidak dapat dibaca.');
        }

        $totalRows = 0;
        $totalColumns = 1;
        try {
            while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
                $totalRows++;
                $totalColumns = max($totalColumns, count($row));
            }
        } finally {
            fclose($handle);
        }

        return [$totalRows, $totalColumns];
    }

    /**
     * Read only the requested CSV/TXT row window while keeping memory flat.
     * fgetcsv() also handles quoted delimiters and embedded line breaks.
     *
     * @return array<int, array<int, mixed>>
     */
    private function readTextRows(array $source, int $startRow, int $endRow): array
    {
        $handle = fopen($source['path'], 'rb');
        if ($handle === false) {
            throw new \RuntimeException('File import tidak dapat dibaca.');
        }

        $rows = [];
        $rowNumber = 0;
        $delimiter = $source['delimiter'] ?? ',';
        try {
            while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
                $rowNumber++;
                if ($rowNumber < $startRow) {
                    continue;
                }
                if ($rowNumber > $endRow) {
                    break;
                }
                $rows[$rowNumber] = $row;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    private function detectCsvDelimiter(string $path): string
    {
        $sample = file_get_contents($path, false, null, 0, 16384);
        if ($sample === false || $sample === '') {
            return ',';
        }

        $firstLine = preg_split('/\r\n|\r|\n/', $sample, 2)[0] ?? $sample;
        $counts = [
            ';' => substr_count($firstLine, ';'),
            ',' => substr_count($firstLine, ','),
            "\t" => substr_count($firstLine, "\t"),
        ];
        arsort($counts);
        $delimiter = array_key_first($counts);

        return $counts[$delimiter] > 0 ? $delimiter : ',';
    }

    private function selectSheetName(array $sheetNames, string $dataset, ?string $requestedName): ?string
    {
        if ($requestedName !== null && trim($requestedName) !== '') {
            $requestedName = trim($requestedName);
            if (! in_array($requestedName, $sheetNames, true)) {
                throw new \RuntimeException('Sheet tidak ditemukan: '.$requestedName.'.');
            }

            return $requestedName;
        }

        // Template import memiliki sheet kedua khusus contoh pengisian.
        // Tanpa pilihan eksplisit, hanya sheet pertama yang diproses agar data
        // contoh tidak ikut masuk.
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
            $headers = $this->canonicalHeaders($this->headers($row), $dataset);
            $matches = count(array_intersect($needles, $headers));
            if ($matches >= 2) {
                return $index;
            }
        }

        return 0;
    }

    private function headers(array $row): array
    {
        return array_map(function ($value) {
            $value = ltrim((string) $value, "\xEF\xBB\xBF");
            $value = strtolower(trim($value));
            $value = preg_replace('/[^a-z0-9]+/', '_', $value);

            return trim($value, '_');
        }, array_values($row));
    }

    private function canonicalHeaders(array $headers, string $dataset): array
    {
        $aliases = match ($dataset) {
            'offices' => [
                'kode_kantor' => 'office_code',
                'nama_kantor' => 'office_name',
                'jenis_kantor' => 'office_type',
                'kode_cabang' => 'branch_code',
                'nama_cabang' => 'branch_name',
                'alamat' => 'address',
                'latitude_kantor' => 'office_latitude',
                'longitude_kantor' => 'office_longitude',
                'latitude' => 'office_latitude',
                'longitude' => 'office_longitude',
                'radius_meter' => 'radius_m',
                'aktif' => 'active',
            ],
            'attendance' => [
                'date_key' => 'attendance_date',
                'tanggal_absensi' => 'attendance_date',
                'tanggal' => 'attendance_date',
                'jam_tercatat' => 'logged_at',
                'id_pegawai' => 'employee_id',
                'nama_pegawai' => 'employee_name',
                'name' => 'employee_name',
                'departemen' => 'department',
                'aksi_absensi' => 'action',
                'catatan' => 'note',
                'akurasi_m' => 'accuracy_m',
                'sumber' => 'source',
                'status_absensi' => 'attendance_status',
                'id_kantor' => 'office_id',
                'kode_kantor' => 'office_code',
                'nama_kantor' => 'office_name',
                'jarak_m' => 'distance_m',
                'status_radius' => 'geofence_status',
                'skor_wajah' => 'face_score',
                'waktu_verifikasi_wajah' => 'face_verified_at',
                'versi_model_wajah' => 'face_model_version',
            ],
            'attendance_requests' => [
                'id_pengajuan' => 'request_id',
                'created_at' => 'submitted_at',
                'diajukan_pada' => 'submitted_at',
                'date_key' => 'attendance_date',
                'tanggal_absensi' => 'attendance_date',
                'tanggal_mulai' => 'start_date',
                'tanggal_selesai' => 'end_date',
                'dari_tanggal' => 'start_date',
                'sampai_tanggal' => 'end_date',
                'id_pegawai' => 'employee_id',
                'nama_pegawai' => 'employee_name',
                'departemen' => 'department',
                'type' => 'request_type',
                'jenis_pengajuan' => 'request_type',
                'bagian_koreksi' => 'correction_action',
                'jam_clock_in' => 'correction_time_in',
                'jam_clock_out' => 'correction_time_out',
                'alasan' => 'reason',
                'lampiran' => 'attachment_path',
                'catatan_admin' => 'admin_note',
                'ditinjau_pada' => 'reviewed_at',
                'ditinjau_oleh' => 'reviewed_by',
            ],
            'geofence_logs' => [
                'kode_kantor' => 'office_code',
                'nama_kantor' => 'office_name',
            ],
            default => [],
        };

        return array_map(fn (string $header) => $aliases[$header] ?? $header, $headers);
    }

    /**
     * Header contract for every dataset exposed in the admin UI.
     * The names here are the canonical database/import names, while friendly
     * Indonesian headers are translated by canonicalHeaders() first.
     *
     * @return array{required: list<string>, allowed: list<string>}
     */
    private function importHeaderContract(string $dataset): array
    {
        return match ($dataset) {
            'employees' => [
                'required' => ['employee_id', 'name'],
                'allowed' => ['employee_id', 'name', 'department', 'branch', 'role', 'active', 'pin'],
            ],
            'offices' => [
                'required' => ['office_name', 'office_latitude', 'office_longitude', 'radius_m'],
                'allowed' => [
                    'office_code', 'office_name', 'address', 'office_type', 'branch_code', 'branch_name',
                    'office_latitude', 'office_longitude', 'radius_m', 'active',
                ],
            ],
            'attendance' => [
                'required' => ['attendance_date', 'logged_at', 'employee_id', 'employee_name', 'action'],
                'allowed' => [
                    'attendance_date', 'date_key', 'logged_at', 'employee_id', 'employee_name',
                    'department', 'action', 'note', 'latitude', 'longitude', 'accuracy_m',
                    'source', 'user_agent', 'attendance_status', 'office_id', 'office_name',
                    'office_code',
                    'office_latitude', 'office_longitude', 'radius_m', 'distance_m',
                    'geofence_status', 'face_score', 'face_verified_at',
                    'face_model_version',
                ],
            ],
            'branch_map' => [
                'required' => ['employee_id', 'name', 'branch'],
                'allowed' => ['employee_id', 'name', 'branch'],
            ],
            'geofence_logs' => [
                'required' => ['logged_at', 'employee_id', 'expected_action'],
                'allowed' => [
                    'logged_at', 'employee_id', 'employee_name', 'department', 'branch',
                    'expected_action', 'action', 'latitude', 'longitude', 'accuracy_m',
                    'office_id', 'office_code', 'office_name', 'distance_m', 'radius_m', 'status', 'source',
                    'user_agent',
                ],
            ],
            'attendance_requests' => [
                'required' => [
                    'request_id', 'submitted_at', 'attendance_date', 'employee_id',
                    'employee_name', 'request_type',
                ],
                'allowed' => [
                    'request_id', 'submitted_at', 'created_at', 'attendance_date', 'date_key',
                    'start_date', 'end_date',
                    'employee_id', 'employee_name', 'department', 'request_type', 'type',
                    'correction_action', 'correction_time', 'correction_time_in',
                    'correction_time_out', 'reason', 'attachment_path', 'attachment_url',
                    'attachment_name', 'attachment_file_id', 'check_in_at', 'status',
                    'admin_note', 'reviewed_at', 'reviewed_by',
                ],
            ],
            'pin_reset_requests' => [
                'required' => ['request_id', 'employee_id', 'status'],
                'allowed' => [
                    'request_id', 'created_at', 'employee_id', 'employee_name', 'department',
                    'email', 'reason', 'status', 'admin_note', 'reviewed_at', 'reviewed_by',
                    'attachment_name', 'attachment_url', 'attachment_file_id', 'notification_status',
                ],
            ],
            'admins' => [
                'required' => ['admin_id', 'name'],
                'allowed' => ['admin_id', 'name', 'pin', 'active'],
            ],
            'settings' => [
                'required' => ['key', 'value'],
                'allowed' => ['key', 'value'],
            ],
            default => ['required' => [], 'allowed' => []],
        };
    }

    private function validateImportHeaders(array $headers, string $dataset): void
    {
        $contract = $this->importHeaderContract($dataset);
        if ($contract['allowed'] === []) {
            return;
        }

        $headers = array_values(array_filter($headers, static fn (string $header): bool => $header !== ''));
        if ($headers === []) {
            throw new \RuntimeException('Baris header tidak ditemukan. Gunakan header dari file export aplikasi.');
        }

        $duplicates = array_keys(array_filter(array_count_values($headers), static fn (int $count): bool => $count > 1));
        if ($duplicates !== []) {
            throw new \RuntimeException('Header duplikat: '.implode(', ', $duplicates).'.');
        }

        $missing = array_values(array_diff($contract['required'], $headers));
        if ($missing !== []) {
            $datasetLabels = [
                'attendance' => 'Rekap absensi',
                'attendance_requests' => 'Pengajuan pegawai',
                'employees' => 'Data pegawai',
                'offices' => 'Daftar lokasi kantor',
                'branch_map' => 'Pemetaan cabang pegawai',
                'geofence_logs' => 'Log lokasi/radius',
                'pin_reset_requests' => 'Permintaan reset PIN',
                'admins' => 'Akun admin',
                'settings' => 'Pengaturan aplikasi',
            ];
            foreach ($datasetLabels as $candidate => $label) {
                if ($candidate === $dataset) {
                    continue;
                }
                $candidateHeaders = $this->canonicalHeaders($headers, $candidate);
                $candidateContract = $this->importHeaderContract($candidate);
                if (array_diff($candidateContract['required'], $candidateHeaders) === []
                    && array_diff($candidateHeaders, $candidateContract['allowed']) === []) {
                    throw new \RuntimeException('Jenis data tidak sesuai. File ini berisi '.$label.'. Pilih "'.$label.'" pada Jenis data, lalu import kembali.');
                }
            }
            throw new \RuntimeException('Kolom wajib belum ada: '.implode(', ', $missing).'.');
        }

        $unknown = array_values(array_diff($headers, $contract['allowed']));
        if ($unknown !== []) {
            throw new \RuntimeException('Kolom tidak dikenali: '.implode(', ', $unknown).'.');
        }
    }

    private function validateImportRow(array &$data, string $dataset): void
    {
        match ($dataset) {
            'employees' => $this->validateEmployeeRow($data),
            'offices' => $this->validateOfficeRow($data),
            'attendance' => $this->validateAttendanceRow($data),
            'branch_map' => $this->validateBranchMapRow($data),
            'geofence_logs' => $this->validateGeofenceLogRow($data),
            'attendance_requests' => $this->validateAttendanceRequestRow($data),
            'pin_reset_requests' => $this->validatePinResetRequestRow($data),
            'admins' => $this->validateAdminRow($data),
            'settings' => $this->validateSettingRow($data),
            default => null,
        };
    }

    private function validateEmployeeRow(array $data): void
    {
        $this->textValue($data['employee_id'] ?? null, 'ID pegawai', 80, true);
        $this->textValue($data['name'] ?? null, 'Nama pegawai', 255, true);
        $this->textValue($data['department'] ?? null, 'Departemen', 255);
        $this->textValue($data['branch'] ?? null, 'Cabang', 255);
        $this->enumValue($data['role'] ?? null, 'Role', ['EMPLOYEE', 'ADMIN']);
        $this->booleanInput($data['active'] ?? null, 'Aktif');
        $this->textValue($data['pin'] ?? null, 'PIN', 128);
    }

    private function validateBranchMapRow(array $data): void
    {
        $this->textValue($data['employee_id'] ?? null, 'ID pegawai', 80, true);
        $this->textValue($data['name'] ?? null, 'Nama pegawai', 255, true);
        $this->textValue($data['branch'] ?? null, 'Cabang', 255, true);
    }

    private function validateGeofenceLogRow(array &$data): void
    {
        $this->dateTime($data['logged_at'] ?? null);
        $this->textValue($data['employee_id'] ?? null, 'ID pegawai', 80, true);
        $data['expected_action'] = $this->normalizeAction($data['expected_action'] ?? $data['action'] ?? '');
        $this->numberValue($data['latitude'] ?? null, 'Latitude', -90, 90);
        $this->numberValue($data['longitude'] ?? null, 'Longitude', -180, 180);
        $this->numberValue($data['accuracy_m'] ?? null, 'Akurasi (m)', 0, 100000);
        $this->numberValue($data['distance_m'] ?? null, 'Jarak (m)', 0, 100000000);
        $this->integerValue($data['radius_m'] ?? null, 'Radius (meter)', 1, 100000, false);
        $this->textValue($data['status'] ?? null, 'Status radius', 40);
        $this->textValue($data['source'] ?? null, 'Sumber', 80);
        $this->textValue($data['user_agent'] ?? null, 'User agent', 1000);
        $this->validateOfficeReference($data);
    }

    private function validatePinResetRequestRow(array $data): void
    {
        $this->textValue($data['request_id'] ?? null, 'ID pengajuan', 80, true);
        $this->textValue($data['employee_id'] ?? null, 'ID pegawai', 80, true);
        $this->textValue($data['employee_name'] ?? null, 'Nama pegawai', 255);
        $this->dateTime($data['created_at'] ?? now());
        $this->enumValue($data['status'] ?? null, 'Status', ['PENDING', 'APPROVED', 'REJECTED']);
        $this->nullableDateTime($data['reviewed_at'] ?? null);
    }

    private function validateAdminRow(array $data): void
    {
        $this->textValue($data['admin_id'] ?? null, 'ID admin', 80, true);
        $this->textValue($data['name'] ?? null, 'Nama admin', 255, true);
        $this->textValue($data['pin'] ?? null, 'PIN', 128);
        $this->booleanInput($data['active'] ?? null, 'Aktif');
    }

    private function validateSettingRow(array $data): void
    {
        $this->textValue($data['key'] ?? null, 'Key pengaturan', 255, true);
        $this->textValue($data['value'] ?? null, 'Value pengaturan', 10000, true);
    }

    private function validateOfficeRow(array $data): void
    {
        $this->textValue($data['office_code'] ?? null, 'Kode kantor', 40);
        $this->textValue($data['office_name'] ?? null, 'Nama kantor', 255, true);
        $this->textValue($data['address'] ?? null, 'Alamat', 2000);
        $this->textValue($data['office_type'] ?? null, 'Jenis kantor', 40);
        $this->textValue($data['branch_code'] ?? null, 'Kode cabang', 40);
        $this->textValue($data['branch_name'] ?? null, 'Nama cabang', 255);
        $this->numberValue($data['office_latitude'] ?? null, 'Latitude kantor', -90, 90);
        $this->numberValue($data['office_longitude'] ?? null, 'Longitude kantor', -180, 180);
        $this->integerValue($data['radius_m'] ?? null, 'Radius (meter)', 1, 100000, true);
        $this->booleanInput($data['active'] ?? null, 'Aktif');
    }

    private function validateAttendanceRow(array &$data): void
    {
        $this->dateTime($data['attendance_date'] ?? $data['date_key'] ?? null);
        $this->dateTime($data['logged_at'] ?? null);
        $this->textValue($data['employee_id'] ?? null, 'ID pegawai', 80, true);
        $this->textValue($data['employee_name'] ?? $data['name'] ?? null, 'Nama pegawai', 255, true);
        $data['action'] = $this->normalizeAction($data['action'] ?? '');
        $this->textValue($data['department'] ?? null, 'Departemen', 255);
        $this->numberValue($data['latitude'] ?? null, 'Latitude', -90, 90);
        $this->numberValue($data['longitude'] ?? null, 'Longitude', -180, 180);
        // Historical device accuracy is measurement metadata, not the office
        // radius. Preserve large source values without rejecting the attendance.
        if ($this->hasValue($data['accuracy_m'] ?? null)) {
            $accuracy = $this->number($data['accuracy_m']);
            if ($accuracy === null || ! is_finite($accuracy) || $accuracy < 0) {
                throw new \RuntimeException('Akurasi (m) harus berupa angka valid yang tidak negatif.');
            }
            if ($accuracy > 100000 && ! $this->allowLowGpsAccuracy) {
                throw new \RuntimeException('Akurasi GPS melebihi 100000 m. Jika tetap ingin memasukkan riwayat ini, centang pilihan izin akurasi GPS rendah lalu impor ulang.');
            }
        }
        $this->textValue($data['source'] ?? null, 'Sumber', 80);
        $this->textValue($data['attendance_status'] ?? null, 'Status absensi', 30);
        $this->enumValue($data['attendance_status'] ?? null, 'Status absensi', ['ON_TIME', 'LATE']);
        if ($this->hasValue($data['attendance_status'] ?? null)) {
            $data['attendance_status'] = strtoupper(trim((string) $data['attendance_status']));
        }
        $this->validateOfficeReference($data);
        $this->numberValue($data['distance_m'] ?? null, 'Jarak (m)', 0, 100000000);
        $this->enumValue($data['geofence_status'] ?? null, 'Status radius', ['WITHIN_RADIUS', 'OUTSIDE_RADIUS', 'RADIUS_DISABLED']);
        if ($this->hasValue($data['geofence_status'] ?? null)) {
            $data['geofence_status'] = strtoupper(trim((string) $data['geofence_status']));
        }
        $this->numberValue($data['face_score'] ?? null, 'Skor wajah (%)', 0, 100);
        if ($this->hasValue($data['face_verified_at'] ?? null)) {
            $this->dateTime($data['face_verified_at']);
        }
        $this->textValue($data['face_model_version'] ?? null, 'Versi model wajah', 80);
    }

    private function validateAttendanceRequestRow(array &$data): void
    {
        $this->textValue($data['request_id'] ?? null, 'ID pengajuan', 80, true);
        $this->dateTime($data['submitted_at'] ?? $data['created_at'] ?? null);
        $this->dateTime($data['attendance_date'] ?? $data['date_key'] ?? null);
        $this->textValue($data['employee_id'] ?? null, 'ID pegawai', 80, true);
        $this->textValue($data['employee_name'] ?? null, 'Nama pegawai', 255, true);
        $this->textValue($data['department'] ?? null, 'Departemen', 255);
        $data['request_type'] = $this->normalizeRequestType($data['request_type'] ?? $data['type'] ?? '');
        $data['correction_action'] = $this->normalizeCorrectionAction($data['correction_action'] ?? null);

        $this->timeValue($data['correction_time'] ?? null);
        $this->timeValue($data['correction_time_in'] ?? null);
        $this->timeValue($data['correction_time_out'] ?? null);
        if ($data['correction_action'] === 'CHECK_IN' && ! $this->hasValue($data['correction_time_in'] ?? null) && ! $this->hasValue($data['correction_time'] ?? null)) {
            throw new \RuntimeException('Jam clock in wajib diisi untuk koreksi CHECK_IN.');
        }
        if ($data['correction_action'] === 'CHECK_OUT' && ! $this->hasValue($data['correction_time_out'] ?? null) && ! $this->hasValue($data['correction_time'] ?? null)) {
            throw new \RuntimeException('Jam clock out wajib diisi untuk koreksi CHECK_OUT.');
        }
        if ($data['correction_action'] === 'BOTH' && ((! $this->hasValue($data['correction_time_in'] ?? null) && ! $this->hasValue($data['correction_time'] ?? null)) || (! $this->hasValue($data['correction_time_out'] ?? null) && ! $this->hasValue($data['correction_time'] ?? null)))) {
            throw new \RuntimeException('Jam clock in dan clock out wajib diisi untuk koreksi BOTH.');
        }

        $this->textValue($data['reason'] ?? null, 'Alasan', 2000);
        $this->textValue($data['attachment_path'] ?? $data['attachment_url'] ?? $data['attachment_name'] ?? null, 'Lampiran', 255);
        $data['status'] = $this->normalizeRequestStatus($data['status'] ?? 'PENDING');
        $this->textValue($data['admin_note'] ?? null, 'Catatan admin', 2000);
        $this->nullableDateTime($data['reviewed_at'] ?? null);
        if ($this->hasValue($data['reviewed_by'] ?? null)) {
            $this->reviewerId($data['reviewed_by']);
        }
    }

    private function validateOfficeReference(array $data): void
    {
        $officeId = $data['office_id'] ?? null;
        if ($this->hasValue($officeId)) {
            $this->integerValue($officeId, 'ID kantor', 1, PHP_INT_MAX, true);
        }

        $officeCode = trim((string) ($data['office_code'] ?? ''));
        $officeByCode = $officeCode !== ''
            ? Office::query()->where('office_code', $officeCode)->first()
            : null;
        if ($officeCode !== '' && ! $officeByCode) {
            throw new \RuntimeException('Kode kantor tidak ditemukan di tabel offices: '.$officeCode.'.');
        }

        $officeName = trim((string) ($data['office_name'] ?? ''));
        if ($officeByCode && $officeName !== '' && $officeByCode->office_name !== $officeName) {
            throw new \RuntimeException('Kode kantor '.$officeCode.' menunjuk "'.$officeByCode->office_name.'" di sistem, tetapi Nama kantor pada file adalah "'.$officeName.'". Perbaiki salah satu kolom kantor.');
        }
        if ($officeByCode) {
            return;
        }

        if ($officeName !== '') {
            $this->resolveOfficeByName($officeName);

            return;
        }

        if ($this->hasValue($officeId) && ! Office::query()->whereKey((int) $officeId)->exists()) {
            throw new \RuntimeException('ID kantor tidak ditemukan di tabel offices.');
        }
    }

    private function textValue($value, string $label, int $maxLength, bool $required = false): void
    {
        if ($value !== null && ! is_scalar($value)) {
            throw new \RuntimeException($label.' harus berupa teks.');
        }
        if ($value === null || trim((string) $value) === '') {
            if ($required) {
                throw new \RuntimeException($label.' wajib diisi.');
            }

            return;
        }
        if (mb_strlen(trim((string) $value)) > $maxLength) {
            throw new \RuntimeException($label.' maksimal '.$maxLength.' karakter.');
        }
    }

    private function numberValue($value, string $label, float $min, float $max): ?float
    {
        if (! $this->hasValue($value)) {
            return null;
        }
        $number = $this->number($value);
        if ($number === null || $number < $min || $number > $max) {
            throw new \RuntimeException($label.' harus berupa angka antara '.$min.' dan '.$max.'.');
        }

        return $number;
    }

    private function integerValue($value, string $label, int $min, int $max, bool $required = false): ?int
    {
        if (! $this->hasValue($value)) {
            if ($required) {
                throw new \RuntimeException($label.' wajib diisi.');
            }

            return null;
        }
        $number = $this->number($value);
        if ($number === null || $number < $min || $number > $max || fmod($number, 1.0) !== 0.0) {
            throw new \RuntimeException($label.' harus berupa bilangan bulat antara '.$min.' dan '.$max.'.');
        }

        return (int) $number;
    }

    private function enumValue($value, string $label, array $allowed): void
    {
        if (! $this->hasValue($value)) {
            return;
        }
        $normalized = strtoupper(trim((string) $value));
        if (! in_array($normalized, $allowed, true)) {
            throw new \RuntimeException($label.' tidak valid. Pilihan: '.implode(', ', $allowed).'.');
        }
    }

    private function booleanInput($value, string $label): void
    {
        if (! $this->hasValue($value)) {
            return;
        }
        if (is_bool($value)) {
            return;
        }
        $normalized = strtolower(trim((string) $value));
        if (! in_array($normalized, ['1', '0', 'true', 'false', 'yes', 'no', 'ya', 'tidak', 'aktif', 'nonaktif', 'active', 'inactive'], true)) {
            throw new \RuntimeException($label.' harus berupa 1/0, true/false, ya/tidak, atau aktif/nonaktif.');
        }
    }

    private function hasValue($value): bool
    {
        if (is_bool($value)) {
            return true;
        }

        return $value !== null && trim((string) $value) !== '';
    }

    private function rowData(array $headers, array $row): array
    {
        $data = [];
        foreach ($headers as $index => $header) {
            if ($header !== '') {
                $data[$header] = $row[$index] ?? null;
            }
        }

        return $data;
    }

    private function importEmployee(array $data): string
    {
        $employeeId = trim((string) ($data['employee_id'] ?? $data['id'] ?? ''));
        $name = trim((string) ($data['name'] ?? $data['employee_name'] ?? ''));
        if ($employeeId === '' || $name === '') {
            throw new \RuntimeException('employee_id dan name wajib diisi.');
        }

        $user = User::firstOrNew(['employee_id' => $employeeId]);
        $user->name = $name;
        $user->department = trim((string) ($data['department'] ?? '')) ?: $user->department;
        $user->branch = trim((string) ($data['branch'] ?? $data['office_name'] ?? '')) ?: $user->branch;
        $role = strtolower(trim((string) ($data['role'] ?? '')));
        if ($role !== '' && ! in_array($role, ['employee', 'admin'], true)) {
            throw new \RuntimeException('Role pegawai tidak valid.');
        }
        $user->role = $role ?: ($user->role ?: 'employee');
        $user->active = $this->booleanValue($data['active'] ?? true);
        $pin = trim((string) ($data['pin'] ?? ''));
        if ($user->role === 'admin' && ! $user->exists && $pin === '') {
            throw new \RuntimeException('PIN wajib diisi untuk akun admin baru. Gunakan dataset Akun admin untuk mengelolanya.');
        }
        if ($pin !== '' && str_starts_with(strtolower($pin), 'sha256$')) {
            $user->legacy_pin_hash = $pin;
            if (! $user->exists || ! $user->password) {
                $user->password = $this->hashPin('__legacy_pin_import__');
            }
        } elseif (! $user->exists && $pin === '') {
            $user->password = $this->hashPin(substr(preg_replace('/\D/', '', $employeeId), -4) ?: '0000');
        } elseif ($pin !== '') {
            $user->password = $this->hashPin($pin);
            $user->legacy_pin_hash = null;
        }
        $created = ! $user->exists;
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

        $user = User::query()->where('employee_id', $employeeId)->first();
        if (! $user) {
            throw new \RuntimeException('Pegawai tidak ditemukan: '.$employeeId.'. Import dataset Employees terlebih dahulu.');
        }

        // BranchMap only changes placement metadata. It must never create an
        // account, reactivate a user, or reset a PIN as a side effect.
        $user->name = $name;
        $user->branch = $branch;
        $user->save();

        return 'updated';
    }

    private function importOffice(array $data): string
    {
        $officeCode = trim((string) ($data['office_code'] ?? '')) ?: null;
        $name = trim((string) ($data['office_name'] ?? $data['name'] ?? $data['branch'] ?? ''));
        if ($name === '') {
            throw new \RuntimeException('office_name wajib diisi.');
        }

        $branchCode = trim((string) ($data['branch_code'] ?? $data['code'] ?? '')) ?: null;
        $office = $officeCode
            ? Office::query()->where('office_code', $officeCode)->first()
            : null;
        $office ??= Office::query()->where('office_name', $name)->when($branchCode, fn ($query) => $query->where('branch_code', $branchCode))->first();
        $office ??= new Office;
        $office->office_code = $officeCode ?: $office->office_code;
        $office->branch_code = $branchCode;
        $office->branch_name = trim((string) ($data['branch_name'] ?? $data['branch'] ?? '')) ?: $office->branch_name;
        $office->office_type = trim((string) ($data['office_type'] ?? $data['type'] ?? '')) ?: $office->office_type;
        $office->office_name = $name;
        $office->address = trim((string) ($data['address'] ?? '')) ?: $office->address;
        $office->latitude = $this->number($data['office_latitude'] ?? $data['latitude'] ?? null);
        $office->longitude = $this->number($data['office_longitude'] ?? $data['longitude'] ?? null);
        $office->radius_m = (int) ($this->number($data['radius_m'] ?? null) ?: config('attendance.default_radius_m'));
        $office->active = $this->booleanValue($data['active'] ?? true);
        $created = ! $office->exists;
        $office->save();

        return $created ? 'inserted' : 'updated';
    }

    private function importAttendance(array $data): string
    {
        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        $action = $this->normalizeAction($data['action'] ?? '');
        if ($employeeId === '') {
            throw new \RuntimeException('employee_id wajib diisi.');
        }

        $loggedAt = $this->dateTime($data['logged_at'] ?? null);
        $attendanceDate = $this->dateTime($data['date_key'] ?? $data['attendance_date'] ?? $loggedAt)->toDateString();
        $office = $this->resolveOfficeReference($data);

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
            'face_score' => $this->number($data['face_score'] ?? null),
            'face_verified_at' => $this->hasValue($data['face_verified_at'] ?? null) ? $this->dateTime($data['face_verified_at']) : null,
            'face_model_version' => trim((string) ($data['face_model_version'] ?? '')) ?: null,
        ]);
    }

    private function importGeofenceLog(array $data): string
    {
        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        if ($employeeId === '') {
            throw new \RuntimeException('employee_id wajib diisi.');
        }

        $loggedAt = $this->dateTime($data['logged_at'] ?? null);
        $action = $this->normalizeAction($data['action'] ?? $data['expected_action'] ?? '');
        $officeName = trim((string) ($data['office_name'] ?? '')) ?: null;
        $office = $this->resolveOfficeReference($data);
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

    private function resolveOfficeReference(array $data): ?Office
    {
        $officeCode = trim((string) ($data['office_code'] ?? ''));
        if ($officeCode !== '') {
            return Office::query()->where('office_code', $officeCode)->first();
        }

        $officeName = trim((string) ($data['office_name'] ?? ''));
        if ($officeName !== '') {
            return $this->resolveOfficeByName($officeName);
        }

        $officeId = $data['office_id'] ?? null;
        if ($this->hasValue($officeId)) {
            return Office::query()->find((int) $officeId);
        }

        return null;
    }

    private function resolveOfficeByName(string $name): Office
    {
        // Numeric office IDs are local to the exporting database. Legacy
        // names such as "Kantor Cabang Utama" also need to match the coded
        // master office "Kc. Utama" in the target database.
        $normalizedName = mb_strtolower(Office::displayName($name));
        $this->officeReferenceCandidates ??= Office::query()->get();
        $matches = $this->officeReferenceCandidates->filter(
            static fn (Office $office): bool => mb_strtolower(Office::displayName($office->office_name)) === $normalizedName,
        );
        $coded = $matches->filter(static fn (Office $office): bool => trim((string) $office->office_code) !== '');
        $preferred = $coded->isNotEmpty() ? $coded : $matches;

        if ($preferred->isEmpty()) {
            throw new \RuntimeException('Nama kantor tidak ditemukan di tabel offices: '.$name.'.');
        }
        if ($preferred->count() > 1) {
            throw new \RuntimeException('Nama kantor tidak unik: '.$name.'. Isi Kode kantor agar impor tepat.');
        }

        return $preferred->first();
    }

    private function importAttendanceRequest(array &$data): string
    {
        $requestId = trim((string) ($data['request_id'] ?? '')) ?: 'IMPORT-'.strtoupper(Str::random(20));
        $data['request_id'] = $requestId;
        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        if ($employeeId === '') {
            throw new \RuntimeException('employee_id wajib diisi.');
        }

        $attendanceDate = $this->dateTime($data['attendance_date'] ?? $data['date_key'] ?? null)->toDateString();
        $requestType = $this->normalizeRequestType($data['request_type'] ?? $data['type'] ?? '');
        $reasonRange = $this->requestReasonDateRange($data['reason'] ?? null, $requestType);
        $startDate = $this->dateTime(
            $this->hasValue($data['start_date'] ?? null)
                ? $data['start_date']
                : ($reasonRange['start'] ?? $attendanceDate),
        )->toDateString();
        $endDate = $this->dateTime(
            $this->hasValue($data['end_date'] ?? null)
                ? $data['end_date']
                : ($reasonRange['end'] ?? $startDate),
        )->toDateString();
        if ($endDate < $startDate) {
            throw new \RuntimeException('Tanggal selesai tidak boleh sebelum tanggal mulai.');
        }
        if ($requestType === 'DINAS_LUAR') {
            $rangeError = AttendanceRequest::dinasLuarDateRangeError($startDate, $endDate);
            if ($rangeError !== null) {
                throw new \RuntimeException($rangeError);
            }
        }
        $submittedAt = $this->dateTime($data['created_at'] ?? $data['submitted_at'] ?? $attendanceDate);
        $correctionAction = $this->normalizeCorrectionAction($data['correction_action'] ?? null);
        $correctionTime = $this->timeValue($data['correction_time'] ?? null);
        $correctionTimeIn = $this->timeValue($data['correction_time_in'] ?? null);
        $correctionTimeOut = $this->timeValue($data['correction_time_out'] ?? null);

        if ($correctionAction === 'CHECK_IN' && ! $correctionTimeIn) {
            $correctionTimeIn = $correctionTime;
        }
        if ($correctionAction === 'CHECK_OUT' && ! $correctionTimeOut) {
            $correctionTimeOut = $correctionTime;
        }
        if ($correctionAction === 'BOTH' && ! $correctionTimeIn) {
            $correctionTimeIn = $correctionTime;
        }
        if ($correctionAction === 'BOTH' && ! $correctionTimeOut) {
            $correctionTimeOut = $correctionTime;
        }

        $values = [
            'request_id' => $requestId,
            'submitted_at' => $submittedAt,
            'attendance_date' => $attendanceDate,
            'start_date' => $startDate,
            'end_date' => $endDate,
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
            if ($existing->status === 'APPROVED' && $values['status'] !== 'APPROVED') {
                // A source export can be older than the current database. Never
                // downgrade or roll back the business fields of an approval that
                // has already been executed.
                $values['status'] = 'APPROVED';
                $values['attendance_date'] = $existing->attendance_date;
                $values['start_date'] = $existing->start_date;
                $values['end_date'] = $existing->end_date;
                $values['request_type'] = $existing->request_type;
                $values['correction_action'] = $existing->correction_action;
                $values['correction_time_in'] = $existing->correction_time_in;
                $values['correction_time_out'] = $existing->correction_time_out;
                $values['admin_note'] = $existing->admin_note;
                $values['reviewed_at'] = $existing->reviewed_at;
                $values['reviewed_by'] = $existing->reviewed_by;
            }
            $existing->update($values);

            return 'updated';
        }

        AttendanceRequest::create($values);

        return 'inserted';
    }

    /**
     * Keep imported approved leave rows aligned with the normal approval flow.
     * A request can cover several dates, and every affected daily fact must be
     * rebuilt so historical reports do not keep stale ABSENT rows.
     */
    private function appendApprovedLeaveDates(array &$affectedDates, AttendanceRequest $request): void
    {
        if ($request->status !== 'APPROVED' || ! in_array($request->request_type, ['SAKIT', 'CUTI', 'DINAS_LUAR'], true)) {
            return;
        }

        $from = $request->start_date ?? $request->attendance_date;
        $to = $request->end_date ?? $from;
        for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
            $affectedDates[] = $date->toDateString();
        }
    }

    /**
     * Legacy exports sometimes stored a multi-day period only in the reason,
     * for example: "Periode: 02/12/2026 s/d 15/12/2026". Recover that range
     * only for leave types and only when structured date columns are absent.
     *
     * @return array{start:string,end:string}|null
     */
    private function requestReasonDateRange(mixed $reason, string $requestType): ?array
    {
        if (! in_array($requestType, ['SAKIT', 'CUTI', 'DINAS_LUAR'], true)) {
            return null;
        }

        $reason = trim((string) $reason);
        if ($reason === '' || ! preg_match(
            '/(?<!\d)(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})\s*(?:s\s*\/\s*d|sd|sampai|hingga|[-–—])\s*(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})(?!\d)/iu',
            $reason,
            $matches,
        )) {
            return null;
        }

        try {
            $start = Carbon::createFromFormat('!d/m/Y', $matches[1].'/'.$matches[2].'/'.$matches[3], config('attendance.timezone'));
            $end = Carbon::createFromFormat('!d/m/Y', $matches[4].'/'.$matches[5].'/'.$matches[6], config('attendance.timezone'));
        } catch (\Throwable) {
            return null;
        }

        if ($end->lt($start)) {
            return null;
        }

        return ['start' => $start->toDateString(), 'end' => $end->toDateString()];
    }

    private function importPinResetRequest(array $data): string
    {
        $requestId = trim((string) ($data['request_id'] ?? ''));
        if ($requestId === '') {
            throw new \RuntimeException('request_id wajib diisi.');
        }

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
        if ($adminId === '' || $name === '') {
            throw new \RuntimeException('admin_id dan name wajib diisi.');
        }

        $user = User::firstOrNew(['employee_id' => $adminId]);
        $user->name = $name;
        $user->role = 'admin';
        $user->branch = $user->branch ?: 'Kantor Pusat';
        $user->active = $this->booleanValue($data['active'] ?? true);
        $pin = trim((string) ($data['pin'] ?? ''));
        if (! $user->exists && $pin === '') {
            throw new \RuntimeException('PIN wajib diisi untuk akun admin baru.');
        }
        if ($pin !== '' && str_starts_with(strtolower($pin), 'sha256$')) {
            $user->legacy_pin_hash = $pin;
            if (! $user->exists || ! $user->password) {
                $user->password = $this->hashPin('__legacy_pin_import__');
            }
        } elseif ($pin !== '') {
            $user->password = $this->hashPin($pin);
            $user->legacy_pin_hash = null;
        } elseif (! $user->exists) {
            $user->password = $this->hashPin('__legacy_admin_import__');
        }

        $created = ! $user->exists;
        $user->save();

        return $created ? 'inserted' : 'updated';
    }

    private function importSetting(array $data): string
    {
        $key = trim((string) ($data['key'] ?? ''));
        if ($key === '') {
            throw new \RuntimeException('key wajib diisi.');
        }

        $setting = Setting::updateOrCreate(['key' => $key], ['value' => $data['value'] ?? null]);

        return $setting->wasRecentlyCreated ? 'inserted' : 'updated';
    }

    private function dateTime($value): Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            // Excel stores date/time cells as a wall-clock value. PhpSpreadsheet
            // returns that value in the PHP default timezone, so converting the
            // object with setTimezone() would add the local offset a second time.
            return Carbon::createFromFormat(
                'Y-m-d H:i:s',
                $value->format('Y-m-d H:i:s'),
                config('attendance.timezone'),
            );
        }
        if (is_numeric($value)) {
            $excelDate = ExcelDate::excelToDateTimeObject((float) $value);

            return Carbon::createFromFormat(
                'Y-m-d H:i:s',
                $excelDate->format('Y-m-d H:i:s'),
                config('attendance.timezone'),
            );
        }
        $value = trim((string) $value);
        if ($value === '') {
            throw new \RuntimeException('Tanggal/jam wajib diisi.');
        }

        return Carbon::parse($value, config('attendance.timezone'));
    }

    private function number($value): ?float
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $value = str_replace([' ', ','], ['', '.'], (string) $value);
        if (! is_numeric($value)) {
            throw new \RuntimeException('Nilai angka tidak valid: '.$value.'.');
        }

        return (float) $value;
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
            'BOTH', 'CHECK_IN_AND_OUT', 'CLOCK_IN_AND_OUT', 'KEDUANYA' => 'BOTH',
            default => $value === '' ? null : throw new \RuntimeException('Bagian koreksi tidak valid. Pilihan: CHECK_IN, CHECK_OUT, atau BOTH.'),
        };
    }

    private function normalizeRequestType($value): string
    {
        return match (strtoupper(trim((string) $value))) {
            'ATTENDANCE_ERROR', 'CORRECTION', 'KOREKSI', 'KOREKSI ABSENSI' => 'ATTENDANCE_ERROR',
            'OVERNIGHT', 'LINTAS_HARI', 'LINTAS HARI' => 'OVERNIGHT',
            'SAKIT', 'IZIN' => 'SAKIT',
            'CUTI' => 'CUTI',
            'DINAS_LUAR', 'DINAS LUAR', 'DINAS' => 'DINAS_LUAR',
            'KLAIM', 'REIMBURSEMENT', 'REIMBURSE' => 'KLAIM',
            'LEMBUR', 'OVERTIME' => 'LEMBUR',
            default => throw new \RuntimeException('Jenis pengajuan tidak valid. Pilihan: ATTENDANCE_ERROR, OVERNIGHT, SAKIT, CUTI, DINAS_LUAR, KLAIM, atau LEMBUR.'),
        };
    }

    private function normalizeRequestStatus($value): string
    {
        return match (strtoupper(trim((string) $value))) {
            'PENDING', 'MENUNGGU' => 'PENDING',
            'APPROVED', 'DISETUJUI' => 'APPROVED',
            'REJECTED', 'DITOLAK' => 'REJECTED',
            default => throw new \RuntimeException('Status pengajuan tidak valid. Pilihan: PENDING, APPROVED, atau REJECTED.'),
        };
    }

    private function timeValue($value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (is_numeric($value) && (float) $value >= 0 && (float) $value < 1) {
            $excelTime = ExcelDate::excelToDateTimeObject((float) $value);

            return Carbon::createFromFormat(
                'H:i:s',
                $excelTime->format('H:i:s'),
                config('attendance.timezone'),
            )->format('H:i:s');
        }

        $value = str_replace('.', ':', trim((string) $value));
        foreach (['H:i:s', 'H:i', 'G:i:s', 'G:i'] as $format) {
            try {
                return Carbon::createFromFormat($format, $value)->format('H:i:s');
            } catch (\Throwable) {
                // Coba format berikutnya.
            }
        }

        throw new \RuntimeException('Format jam tidak valid: '.$value.'. Gunakan HH:MM atau HH:MM:SS.');
    }

    private function nullableDateTime($value): ?Carbon
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return $this->dateTime($value);
    }

    private function reviewerId($value): ?int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            $id = User::query()->whereKey((int) $value)->value('id');
            if (! $id) {
                throw new \RuntimeException('Reviewer tidak ditemukan dengan ID: '.$value.'.');
            }

            return (int) $id;
        }

        $id = User::query()
            ->where('employee_id', $value)
            ->orWhereRaw('LOWER(name) = ?', [mb_strtolower($value)])
            ->value('id');
        if (! $id) {
            throw new \RuntimeException('Reviewer tidak ditemukan: '.$value.'.');
        }

        return (int) $id;
    }

    private function hashPin(string $pin): string
    {
        return $this->pinHashCache[$pin] ??= Hash::make($pin);
    }

    private function booleanValue($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return ! in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'nonaktif', 'inactive'], true);
    }

    private function isBlankRow(array $row): bool
    {
        return count(array_filter($row, fn ($value) => trim((string) $value) !== '')) === 0;
    }
}
