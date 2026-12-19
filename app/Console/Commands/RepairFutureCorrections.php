<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Models\AttendanceDailyFact;
use App\Models\AttendanceRequest;
use App\Services\AttendanceFactService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class RepairFutureCorrections extends Command
{
    protected $signature = 'attendance:repair-future-corrections
        {--from= : Tanggal awal mendatang YYYY-MM-DD (wajib)}
        {--to= : Tanggal akhir YYYY-MM-DD (wajib)}
        {--employee=* : Batasi ID pegawai; dapat diulang}
        {--apply : Simpan perbaikan setelah membuat cadangan}';

    protected $description = 'Pratinjau/perbaiki absensi hasil koreksi pada tanggal mendatang tanpa menghapus riwayat pengajuan';

    public function handle(AttendanceFactService $facts): int
    {
        try {
            $from = $this->dateOption('from');
            $to = $this->dateOption('to');
            if ($from->lte(now(config('attendance.timezone'))->startOfDay())) {
                throw new RuntimeException('Tanggal awal harus setelah hari ini (WIB). Hari ini dan tanggal lampau tidak boleh diperbaiki dengan command ini.');
            }
            if ($from->gt($to) || $from->diffInDays($to) >= 366) {
                throw new RuntimeException('Rentang harus berurutan dan maksimal 366 hari.');
            }
            $employees = array_values(array_unique(array_filter($this->option('employee'))));
            $apply = (bool) $this->option('apply');
            $result = DB::transaction(function () use ($from, $to, $employees, $apply, $facts): array {
                $records = Attendance::whereBetween('attendance_date', [$from->toDateString(), $to->toDateString()])
                    ->whereIn('action', ['CHECK_IN', 'CHECK_OUT'])
                    ->when($employees !== [], fn ($query) => $query->whereIn('employee_id', $employees))
                    ->orderBy('id')->when($apply, fn ($query) => $query->lockForUpdate())->get();
                $corrections = $records->where('source', 'attendance-error-approved');
                $preserved = $records->count() - $corrections->count();
                $candidates = [];
                foreach ($corrections->groupBy(fn ($row) => $row->employee_id.':'.$row->attendance_date->toDateString()) as $dayRecords) {
                    $first = $dayRecords->first();
                    $date = $first->attendance_date->toDateString();
                    $requests = AttendanceRequest::where('employee_id', $first->employee_id)
                        ->where('attendance_date', $date)->where('request_type', 'ATTENDANCE_ERROR')
                        ->where('status', 'APPROVED')->when($apply, fn ($query) => $query->lockForUpdate())->get();
                    $candidates[] = ['employee_id' => $first->employee_id, 'date' => $date,
                        'attendances' => $dayRecords->values(), 'requests' => $requests,
                        'facts' => AttendanceDailyFact::where('employee_id', $first->employee_id)->where('attendance_date', $date)->get()];
                    $this->line($first->employee_id.' | '.$date.' | '.$dayRecords->count().' catatan koreksi');
                }
                if (! $apply || $candidates === []) {
                    return ['days' => count($candidates), 'records' => $corrections->count(), 'preserved' => $preserved];
                }

                $backup = 'backups/future-corrections-'.now()->format('Ymd-His').'-'.str()->uuid().'.json';
                $payload = json_encode(['created_at' => now()->toIso8601String(),
                    'from' => $from->toDateString(), 'to' => $to->toDateString(), 'employees' => $employees,
                    'days' => $candidates], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if (! Storage::disk('local')->put($backup, $payload)) {
                    throw new RuntimeException('Cadangan gagal disimpan. Tidak ada data yang diperbaiki.');
                }
                $this->info('Cadangan: '.$backup);
                foreach ($candidates as $candidate) {
                    Attendance::whereIn('id', $candidate['attendances']->modelKeys())->delete();
                    foreach ($candidate['requests'] as $request) {
                        $note = '[Perbaikan tanggal mendatang '.now()->format('d/m/Y H:i').'] Catatan absensi koreksi dibatalkan karena tanggalnya melebihi hari ini; riwayat persetujuan dipertahankan.';
                        $request->update(['admin_note' => trim(($request->admin_note ?? '')."\n".$note)]);
                    }
                    // Roll back all changes if rebuilding any affected fact fails.
                    $facts->refreshEmployeeDate($candidate['employee_id'], $candidate['date']);
                }

                return ['days' => count($candidates), 'records' => $corrections->count(), 'preserved' => $preserved];
            });
            $this->info($result['days'].' tanggal pegawai; '.$result['records'].' catatan koreksi; '.$result['preserved'].' catatan sumber lain dipertahankan.');
            $this->info($apply ? 'Perbaikan tersimpan dan rekap dihitung ulang.' : 'Pratinjau saja. Jalankan kembali dengan --apply untuk menyimpan.');

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }

    private function dateOption(string $key): Carbon
    {
        $value = (string) $this->option($key);
        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value, config('attendance.timezone'));
            if ($date && $date->format('Y-m-d') === $value) {
                return $date;
            }
        } catch (Throwable) {
            // Use one explicit validation message for missing/invalid values.
        }

        throw new RuntimeException('--'.$key.' wajib diisi dengan tanggal YYYY-MM-DD yang valid.');
    }
}
