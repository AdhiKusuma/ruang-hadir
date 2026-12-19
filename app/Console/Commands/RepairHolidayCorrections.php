<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Models\AttendanceDailyFact;
use App\Models\AttendanceRequest;
use App\Services\AttendanceFactService;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class RepairHolidayCorrections extends Command
{
    protected $signature = 'attendance:repair-holiday-corrections
        {--from= : Tanggal awal YYYY-MM-DD (wajib)}
        {--to= : Tanggal akhir YYYY-MM-DD (wajib)}
        {--employee=* : Batasi ID pegawai; dapat diulang}
        {--apply : Simpan perbaikan setelah membuat cadangan}';

    protected $description = 'Pratinjau/perbaiki absensi otomatis pada hari libur dari koreksi rentang yang sudah disetujui';

    public function handle(AttendanceService $attendance, AttendanceFactService $facts): int
    {
        try {
            $from = $this->dateOption('from');
            $to = $this->dateOption('to');
            if ($from->gt($to) || $from->diffInDays($to) >= 366) {
                throw new RuntimeException('Rentang harus berurutan dan maksimal 366 hari.');
            }
            if ($to->gt(now(config('attendance.timezone'))->startOfDay())) {
                throw new RuntimeException('Tanggal akhir tidak boleh melebihi hari ini.');
            }
            $employees = array_values(array_unique(array_filter($this->option('employee'))));
            $apply = (bool) $this->option('apply');
            $result = DB::transaction(function () use ($from, $to, $employees, $apply, $attendance, $facts): array {
                $requests = AttendanceRequest::query()->where('request_type', 'ATTENDANCE_ERROR')
                    ->where('status', 'APPROVED')
                    ->whereBetween('attendance_date', [$from->toDateString(), $to->toDateString()])
                    ->when($employees !== [], fn ($query) => $query->whereIn('employee_id', $employees))
                    ->orderBy('id')->when($apply, fn ($query) => $query->lockForUpdate())->get();
                $candidates = [];
                $skipped = 0;
                foreach ($requests->groupBy(fn ($row) => $row->employee_id.':'.$row->attendance_date->toDateString()) as $dayRequests) {
                    $first = $dayRequests->first();
                    if ($attendance->scheduleFor($first->attendance_date) !== null) {
                        continue;
                    }
                    $records = Attendance::query()->where('employee_id', $first->employee_id)
                        ->where('attendance_date', $first->attendance_date->toDateString())
                        ->when($apply, fn ($query) => $query->lockForUpdate())->get();
                    if ($records->isEmpty()) {
                        continue;
                    }
                    if (! $this->canRepair($dayRequests, $records)) {
                        $this->warn($first->employee_id.' | '.$first->attendance_date->toDateString().' dilewati: asal catatan tidak dapat dipastikan sebagai absensi otomatis rentang.');
                        $skipped++;
                        continue;
                    }
                    $candidates[] = ['employee_id' => $first->employee_id,
                        'date' => $first->attendance_date->toDateString(),
                        'requests' => $dayRequests, 'attendances' => $records,
                        'facts' => AttendanceDailyFact::where('employee_id', $first->employee_id)
                            ->where('attendance_date', $first->attendance_date->toDateString())->get()];
                    $this->line($first->employee_id.' | '.$first->attendance_date->toDateString().' | '.$records->count().' catatan koreksi');
                }
                if (! $apply || $candidates === []) {
                    return ['days' => count($candidates), 'deleted' => 0, 'skipped' => $skipped, 'backup' => null];
                }

                $backup = 'backups/holiday-corrections-'.now()->format('Ymd-His').'-'.str()->uuid().'.json';
                $payload = json_encode(['created_at' => now()->toIso8601String(),
                    'from' => $from->toDateString(), 'to' => $to->toDateString(), 'employees' => $employees,
                    'days' => $candidates], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if (! Storage::disk('local')->put($backup, $payload)) {
                    throw new RuntimeException('Cadangan gagal disimpan. Tidak ada data yang diperbaiki.');
                }
                $this->info('Cadangan: '.$backup);
                $deleted = 0;
                foreach ($candidates as $candidate) {
                    $deleted += Attendance::whereIn('id', $candidate['attendances']->modelKeys())->delete();
                    foreach ($candidate['requests'] as $request) {
                        $note = '[Perbaikan hari libur '.now()->format('d/m/Y H:i').'] Absensi otomatis dari rentang dibatalkan; riwayat persetujuan dipertahankan.';
                        $request->update(['admin_note' => trim(($request->admin_note ?? '')."\n".$note)]);
                    }
                    // Any failure rolls back every deletion and request annotation.
                    $facts->refreshEmployeeDate($candidate['employee_id'], $candidate['date']);
                }

                return ['days' => count($candidates), 'deleted' => $deleted, 'skipped' => $skipped, 'backup' => $backup];
            });
            $this->info($result['days'].' tanggal kandidat; '.$result['skipped'].' tanggal perlu diperiksa manual.');
            $this->info($apply ? $result['deleted'].' catatan koreksi dihapus; rekap dihitung ulang.' : 'Pratinjau saja. Jalankan kembali dengan --apply untuk menyimpan.');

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
            // Give the operator one explicit validation message below.
        }

        throw new RuntimeException('--'.$key.' wajib diisi dengan tanggal YYYY-MM-DD yang valid.');
    }

    private function canRepair(Collection $requests, Collection $records): bool
    {
        if ($requests->contains(fn ($request) => ! $request->isCorrectionRangeMember())) {
            return false;
        }
        foreach ($records as $record) {
            if ($record->source !== 'attendance-error-approved'
                || ! in_array($record->action, ['CHECK_IN', 'CHECK_OUT'], true)
                || ! $record->created_at || ! $record->updated_at
                || ! $record->created_at->equalTo($record->updated_at)) {
                return false;
            }
            // Corrections can retain GPS/photo metadata from a real attendance.
            foreach (['office_id', 'latitude', 'longitude', 'accuracy_m', 'distance_m', 'geofence_status', 'user_agent', 'face_score', 'face_verified_at', 'face_model_version'] as $field) {
                if ($record->{$field} !== null) {
                    return false;
                }
            }
            $prefix = 'Koreksi '.($record->action === 'CHECK_IN' ? 'clock in' : 'clock out').' disetujui admin: ';
            if (! $requests->contains(fn ($request) => $record->note === $prefix.$request->reason)) {
                return false;
            }
        }

        return true;
    }
}
