<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\GeofenceLog;
use App\Models\ImportBatch;
use App\Models\Office;
use App\Models\PinResetRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\SpreadsheetImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController extends Controller
{
    private const DATASETS = 'employees,offices,branch_map,attendance,geofence_logs,attendance_requests,pin_reset_requests,admins,settings';

    public function create(): View
    {
        return view('imports.create', [
            'batches' => ImportBatch::query()->latest('id')->limit(10)->get(),
        ]);
    }

    public function store(Request $request, SpreadsheetImportService $importer): RedirectResponse
    {
        try {
            $uploadedFile = $request->file('file');
            $extension = strtolower((string) $uploadedFile?->getClientOriginalExtension());
            $maxKilobytes = in_array($extension, ['csv', 'txt'], true)
                ? config('attendance.import_max_csv_kb')
                : config('attendance.import_max_xlsx_kb');

            $validated = $request->validate([
                'dataset' => ['required', 'in:'.self::DATASETS],
                'sheet_name' => ['nullable', 'string', 'max:100'],
                'allow_low_gps_accuracy' => ['sometimes', 'boolean'],
                'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:'.$maxKilobytes],
            ]);

            $batch = $importer->import(
                $uploadedFile->getRealPath(),
                $uploadedFile->getClientOriginalName(),
                $validated['dataset'],
                $request->user(),
                $validated['sheet_name'] ?? null,
                $request->boolean('allow_low_gps_accuracy'),
            );

            $redirect = back()->withInput($request->only('dataset'))->with('import_batch', $batch);
            if ($batch->error_count > 0) {
                $redirect->with('import_error', 'Import selesai dengan '.$batch->error_count.' error. Periksa detail baris pada hasil import.');
            }

            return $redirect;
        } catch (ValidationException $error) {
            $message = collect($error->errors())->flatten()->first() ?: 'Periksa kembali file dan pilihan import.';

            return back()->withInput()->with('import_error', $message);
        } catch (\Throwable $error) {
            report($error);

            $message = trim($error->getMessage());
            if ($message === '' || str_contains(strtolower($message), 'allowed memory size')) {
                $message = 'Import gagal diproses oleh server. Gunakan CSV, hapus kolom kosong, atau pecah file menjadi beberapa bagian.';
            }

            return back()->withInput()->with('import_error', $message);
        }
    }

    public function export(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'dataset' => ['required', 'in:'.self::DATASETS],
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $dataset = $validated['dataset'];
        $from = $validated['from'] ?? $validated['date'] ?? null;
        $to = $validated['to'] ?? $from;
        $filename = 'ruang-hadir-'.$dataset.'-'.now(config('attendance.timezone'))->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($dataset, $from, $to): void {
            $handle = fopen('php://output', 'wb');
            fwrite($handle, "\xEF\xBB\xBF");

            match ($dataset) {
                'employees' => $this->exportEmployees($handle),
                'offices' => $this->exportOffices($handle),
                'branch_map' => $this->exportBranchMap($handle),
                'attendance' => $this->exportAttendance($handle, $from, $to),
                'geofence_logs' => $this->exportGeofenceLogs($handle, $from, $to),
                'attendance_requests' => $this->exportAttendanceRequests($handle, $from, $to),
                'pin_reset_requests' => $this->exportPinResetRequests($handle, $from, $to),
                'admins' => $this->exportAdmins($handle),
                'settings' => $this->exportSettings($handle),
            };

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function template(Request $request): StreamedResponse
    {
        $dataset = $request->validate([
            'dataset' => ['required', 'in:'.self::DATASETS],
        ])['dataset'];
        $filename = 'template-import-'.$dataset.'.xlsx';

        return response()->streamDownload(function () use ($dataset): void {
            $workbook = new Spreadsheet;
            $importSheet = $workbook->getActiveSheet();
            $importSheet->setTitle('Import');
            $this->fillTemplateSheet($importSheet, $this->templateHeaders($dataset));

            $exampleSheet = $workbook->createSheet();
            $exampleSheet->setTitle('Contoh pengisian');
            $this->fillTemplateSheet($exampleSheet, $this->templateHeaders($dataset), $this->templateExamples($dataset));

            (new Xlsx($workbook))->save('php://output');
            $workbook->disconnectWorksheets();
            unset($workbook);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function exportEmployees($handle): void
    {
        $this->csv($handle, ['employee_id', 'name', 'department', 'branch', 'role', 'active']);

        foreach (User::query()->where('role', 'employee')->select(['employee_id', 'name', 'department', 'branch', 'role', 'active'])->orderBy('name')->cursor() as $user) {
            $this->csv($handle, [$user->employee_id, $user->name, $user->department, $user->branch, $user->role, $user->active ? 1 : 0]);
        }
    }

    private function exportOffices($handle): void
    {
        $this->csv($handle, $this->templateHeaders('offices'));

        foreach (Office::query()->orderBy('office_name')->cursor() as $office) {
            $this->csv($handle, [$office->office_code, $office->office_name, $office->address, $office->office_type, $office->branch_code, $office->branch_name, $office->latitude, $office->longitude, $office->radius_m, $office->active ? 1 : 0]);
        }
    }

    private function exportBranchMap($handle): void
    {
        $this->csv($handle, ['employee_id', 'name', 'branch']);

        foreach (User::query()->select(['employee_id', 'name', 'branch'])->whereNotNull('employee_id')->orderBy('name')->cursor() as $user) {
            $this->csv($handle, [$user->employee_id, $user->name, $user->branch]);
        }
    }

    private function exportAttendance($handle, ?string $from, ?string $to): void
    {
        $this->csv($handle, $this->templateHeaders('attendance'));

        $officeNames = Office::query()->pluck('office_name', 'id');
        $officeCodes = Office::query()->pluck('office_code', 'id');

        Attendance::query()
            ->when($from, fn ($query) => $query->whereDate('attendance_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('attendance_date', '<=', $to))
            ->orderBy('logged_at')
            ->cursor()
            ->each(function (Attendance $row) use ($handle, $officeNames, $officeCodes): void {
                $this->csv($handle, [$row->attendance_date?->format('Y-m-d'), $row->logged_at?->format('Y-m-d H:i:s'), $row->employee_id, $row->employee_name, $row->department, $row->action, $row->note, $row->latitude, $row->longitude, $row->accuracy_m, $row->source, $row->user_agent, $row->attendance_status, $row->office_id, $officeCodes->get($row->office_id), $officeNames->get($row->office_id), $row->distance_m, $row->geofence_status, $row->face_score, $row->face_verified_at?->format('Y-m-d H:i:s'), $row->face_model_version]);
            });
    }

    private function exportGeofenceLogs($handle, ?string $from, ?string $to): void
    {
        $this->csv($handle, ['logged_at', 'employee_id', 'employee_name', 'department', 'branch', 'expected_action', 'latitude', 'longitude', 'accuracy_m', 'office_id', 'office_code', 'office_name', 'distance_m', 'radius_m', 'status', 'source', 'user_agent']);
        $officeCodes = Office::query()->pluck('office_code', 'id');

        GeofenceLog::query()
            ->when($from, fn ($query) => $query->whereDate('logged_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('logged_at', '<=', $to))
            ->orderBy('logged_at')
            ->cursor()
            ->each(function (GeofenceLog $row) use ($handle, $officeCodes): void {
                $this->csv($handle, [$row->logged_at?->format('Y-m-d H:i:s'), $row->employee_id, $row->employee_name, $row->department, $row->branch, $row->expected_action, $row->latitude, $row->longitude, $row->accuracy_m, $row->office_id, $officeCodes->get($row->office_id), $row->office_name, $row->distance_m, $row->radius_m, $row->status, $row->source, $row->user_agent]);
            });
    }

    private function exportAttendanceRequests($handle, ?string $from, ?string $to): void
    {
        $this->csv($handle, $this->templateHeaders('attendance_requests'));
        $reviewerEmployeeIds = User::query()->whereNotNull('employee_id')->pluck('employee_id', 'id');

        AttendanceRequest::query()
            ->when($from && $to, fn ($query) => $query->overlapping($from, $to))
            ->orderBy('submitted_at')
            ->cursor()
            ->each(fn (AttendanceRequest $row) => $this->csv($handle, [$row->request_id, $row->submitted_at?->format('Y-m-d H:i:s'), $row->attendance_date?->format('Y-m-d'), $row->start_date?->format('Y-m-d'), $row->end_date?->format('Y-m-d'), $row->employee_id, $row->employee_name, $row->department, $row->request_type, $row->correction_action, $row->correction_time_in, $row->correction_time_out, $row->reason, $row->attachment_path, $row->status, $row->admin_note, $row->reviewed_at?->format('Y-m-d H:i:s'), $reviewerEmployeeIds->get($row->reviewed_by)]));
    }

    private function exportPinResetRequests($handle, ?string $from, ?string $to): void
    {
        $this->csv($handle, $this->templateHeaders('pin_reset_requests'));

        PinResetRequest::query()
            ->when($from, fn ($query) => $query->whereDate('created_at_source', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('created_at_source', '<=', $to))
            ->orderBy('created_at_source')
            ->cursor()
            ->each(fn (PinResetRequest $row) => $this->csv($handle, [
                $row->request_id,
                $row->created_at_source?->format('Y-m-d H:i:s'),
                $row->employee_id,
                $row->employee_name,
                $row->department,
                $row->email,
                $row->reason,
                $row->status,
                $row->admin_note,
                $row->reviewed_at?->format('Y-m-d H:i:s'),
                $row->reviewed_by,
                $row->attachment_name,
                $row->attachment_url,
                $row->attachment_file_id,
                $row->notification_status,
            ]));
    }

    private function exportAdmins($handle): void
    {
        $this->csv($handle, $this->templateHeaders('admins'));

        User::query()
            ->where('role', 'admin')
            ->orderBy('name')
            ->cursor()
            ->each(fn (User $user) => $this->csv($handle, [$user->employee_id, $user->name, $user->active ? 1 : 0]));
    }

    private function exportSettings($handle): void
    {
        $this->csv($handle, ['key', 'value']);

        Setting::query()
            ->orderBy('key')
            ->cursor()
            ->each(fn (Setting $setting) => $this->csv($handle, [$setting->key, $setting->value]));
    }

    private function csv($handle, array $fields): void
    {
        // Titik koma mengikuti regional Excel Indonesia/Mac sehingga setiap
        // field langsung terbaca sebagai kolom saat CSV dibuka.
        fputcsv($handle, $fields, ';');
    }

    private function templateHeaders(string $dataset): array
    {
        return match ($dataset) {
            'employees' => ['employee_id', 'name', 'department', 'branch', 'role', 'active', 'pin'],
            'offices' => ['Kode kantor', 'Nama kantor', 'Alamat', 'Jenis kantor', 'Kode cabang', 'Nama cabang', 'Latitude kantor', 'Longitude kantor', 'Radius (meter)', 'Aktif'],
            'branch_map' => ['employee_id', 'name', 'branch'],
            'attendance' => ['Tanggal absensi', 'Jam tercatat', 'ID pegawai', 'Nama pegawai', 'Departemen', 'Aksi absensi', 'Catatan', 'Latitude', 'Longitude', 'Akurasi (m)', 'Sumber', 'User agent', 'Status absensi', 'ID kantor', 'Kode kantor', 'Nama kantor', 'Jarak (m)', 'Status radius', 'Skor wajah (%)', 'Waktu verifikasi wajah', 'Versi model wajah'],
            'geofence_logs' => ['logged_at', 'employee_id', 'employee_name', 'department', 'branch', 'expected_action', 'latitude', 'longitude', 'accuracy_m', 'office_id', 'office_code', 'office_name', 'distance_m', 'radius_m', 'status', 'source', 'user_agent'],
            'attendance_requests' => ['ID pengajuan', 'Diajukan pada', 'Tanggal absensi', 'Tanggal mulai', 'Tanggal selesai', 'ID pegawai', 'Nama pegawai', 'Departemen', 'Jenis pengajuan', 'Bagian koreksi', 'Jam clock in', 'Jam clock out', 'Alasan', 'Lampiran', 'Status', 'Catatan admin', 'Ditinjau pada', 'Ditinjau oleh'],
            'pin_reset_requests' => ['request_id', 'created_at', 'employee_id', 'employee_name', 'department', 'email', 'reason', 'status', 'admin_note', 'reviewed_at', 'reviewed_by', 'attachment_name', 'attachment_url', 'attachment_file_id', 'notification_status'],
            'admins' => ['admin_id', 'name', 'active', 'pin'],
            'settings' => ['key', 'value'],
        };
    }

    private function templateExamples(string $dataset): array
    {
        return match ($dataset) {
            'employees' => [['EMP-001', 'Contoh Pegawai', 'Keuangan', 'Kantor Pusat', 'employee', 1, '1234']],
            'offices' => [[
                'CONTOH-001', 'Kantor Contoh', 'Alamat contoh', 'Kantor Pusat', 'PUSAT', 'Kantor Pusat',
                '-6.2000000', '106.8166667', 100, 1,
            ]],
            'branch_map' => [['EMP-001', 'Contoh Pegawai', 'Kantor Pusat']],
            'attendance' => [[
                '2026-12-03', '2026-12-03 07:45:00', 'EMP-001', 'Contoh Pegawai',
                'Keuangan', 'CHECK_IN', 'Contoh absensi', '-6.2000000', '106.8166667',
                10, 'WEB', 'Mozilla/5.0', 'ON_TIME', 1, 'CONTOH-001', 'Kantor Contoh', 10,
                'WITHIN_RADIUS', 87.5, '2026-12-03 07:45:03', 'vladmandic-face-api-tiny-1.7.15',
            ]],
            'geofence_logs' => [['2026-12-03 07:45:00', 'EMP-001', 'Contoh Pegawai', 'Keuangan', 'Kantor Pusat', 'CHECK_IN', '-6.2000000', '106.8166667', 10, 1, 'CONTOH-001', 'Kantor Contoh', 10, 100, 'WITHIN_RADIUS', 'WEB', 'Mozilla/5.0']],
            'attendance_requests' => [[
                'REQ-CONTOH-001', '2026-12-03 08:00:00', '2026-12-03', '2026-12-03', '2026-12-03', 'EMP-001',
                'Contoh Pegawai', 'Keuangan', 'IZIN', '', '', '',
                'Contoh alasan pengajuan', 'contoh.pdf', 'PENDING', '', '', '',
            ]],
            'pin_reset_requests' => [['PIN-001', '2026-12-03 08:00:00', 'EMP-001', 'Contoh Pegawai', 'Keuangan', 'pegawai@example.test', 'Lupa PIN', 'PENDING', '', '', '', '', '', '', '']],
            'admins' => [['ADMIN-002', 'Admin Contoh', 1, '1234']],
            'settings' => [['geofence_enabled', 'true']],
        };
    }

    private function fillTemplateSheet(Worksheet $sheet, array $headers, array $rows = []): void
    {
        $sheet->fromArray([$headers, ...$rows], null, 'A1');
        $lastColumn = $sheet->getHighestColumn();
        $lastRow = max(1, $sheet->getHighestRow());

        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:'.$lastColumn.$lastRow);
        $sheet->getDefaultColumnDimension()->setWidth(20);
        $sheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true);
        $sheet->getStyle('A1:'.$lastColumn.$lastRow)->getAlignment()->setVertical('center')->setWrapText(true);
        $sheet->getRowDimension(1)->setRowHeight(30);
    }
}
