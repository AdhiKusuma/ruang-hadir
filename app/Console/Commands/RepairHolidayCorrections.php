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
        {--include-skipped : Sertakan koreksi hari libur yang sebelumnya dilewati, termasuk koreksi satu tanggal/bermetadata lama}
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
            $includeSkipped = (bool) $this->option('include-skipped');
            if ($includeSkipped) {
                $this->warn('Mode perluasan: koreksi disetujui pada hari libur disertakan meskipun bukan rentang atau memiliki metadata lama. Sumber selain attendance-error-approved dan kehadiran Satpam pada hari Minggu maupun hari libur lain tetap dipertahankan.');
            }
            $result = DB::transaction(function () use ($from, $to, $employees, $apply, $includeSkipped, $attendance, $facts): array {
                $requests = AttendanceRequest::query()->with('user:id,employee_id,department,role')->where('request_type', 'ATTENDANCE_ERROR')
                    ->where('status', 'APPROVED')
                    ->whereBetween('attendance_date', [$from->toDateString(), $to->toDateString()])
                    ->when($employees !== [], fn ($query) => $query->whereIn('employee_id', $employees))
                    ->orderBy('id')->when($apply, fn ($query) => $query->lockForUpdate())->get();
                $candidates = [];
                $skipped = 0;
                foreach ($requests->groupBy(fn ($row) => $row->employee_id.':'.$row->attendance_date->toDateString()) as $dayRequests) {
                    $first = $dayRequests->first();
                    if ($attendance->allowsRangeCorrectionOn($first->user, $first->attendance_date)) {
                        continue;
                    }
                    $records = Attendance::query()->where('employee_id', $first->employee_id)
                        ->where('attendance_date', $first->attendance_date->toDateString())
                        ->when($apply, fn ($query) => $query->lockForUpdate())->get();
                    if ($records->isEmpty()) {
                        continue;
                    }
                    $exclusionReason = $this->repairExclusionReason($dayRequests, $records);
                    $selected = $records;
                    if ($exclusionReason !== null && $includeSkipped) {
                        $selected = $records->filter(fn ($record) => $record->source === 'attendance-error-approved'
                            && in_array($record->action, ['CHECK_IN', 'CHECK_OUT'], true))->values();
                    }
                    if (($exclusionReason !== null && ! $includeSkipped) || $selected->isEmpty()) {
                        $this->warn($first->employee_id.' | '.$first->attendance_date->toDateString().' dilewati: '.($exclusionReason ?? 'tidak ada catatan koreksi yang sesuai').'.');
                        $skipped++;
                        continue;
                    }
                    $candidates[] = ['employee_id' => $first->employee_id,
                        'date' => $first->attendance_date->toDateString(),
                        'requests' => $dayRequests, 'attendances' => $selected,
                        'preserved_attendances' => $records->whereNotIn('id', $selected->modelKeys())->values(),
                        'expanded_selection_reason' => $includeSkipped ? $exclusionReason : null,
                        'facts' => AttendanceDailyFact::where('employee_id', $first->employee_id)
                            ->where('attendance_date', $first->attendance_date->toDateString())->get()];
                    $this->line($first->employee_id.' | '.$first->attendance_date->toDateString().' | '.$selected->count().' catatan koreksi'
                        .($includeSkipped && $exclusionReason !== null ? ' | disertakan: '.$exclusionReason : ''));
                }
                if (! $apply || $candidates === []) {
                    return ['days' => count($candidates), 'deleted' => 0, 'skipped' => $skipped, 'backup' => null];
                }

                $backup = 'backups/holiday-corrections-'.now()->format('Ymd-His').'-'.str()->uuid().'.json';
                $payload = json_encode(['created_at' => now()->toIso8601String(),
                    'from' => $from->toDateString(), 'to' => $to->toDateString(), 'employees' => $employees,
                    'include_skipped' => $includeSkipped,
                    'days' => $candidates], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if (! Storage::disk('local')->put($backup, $payload)) {
                    throw new RuntimeException('Cadangan gagal disimpan. Tidak ada data yang diperbaiki.');
                }
                $this->info('Cadangan: '.$backup);
                $deleted = 0;
                foreach ($candidates as $candidate) {
                    $deleted += Attendance::whereIn('id', $candidate['attendances']->modelKeys())->delete();
                    foreach ($candidate['requests'] as $request) {
                        $note = '[Perbaikan hari libur '.now()->format('d/m/Y H:i').'] Catatan absensi koreksi pada hari libur dibatalkan; riwayat persetujuan dipertahankan.';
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

    private function repairExclusionReason(Collection $requests, Collection $records): ?string
    {
        if ($requests->contains(fn ($request) => ! $request->isCorrectionRangeMember())) {
            return 'pengajuan tidak teridentifikasi sebagai rentang tanggal';
        }
        foreach ($records as $record) {
            if ($record->source !== 'attendance-error-approved') {
                return 'ada catatan dari sumber selain koreksi disetujui';
            }
            if (! in_array($record->action, ['CHECK_IN', 'CHECK_OUT'], true)) {
                return 'jenis catatan bukan clock in/out';
            }
            if (! $record->created_at || ! $record->updated_at
                || ! $record->created_at->equalTo($record->updated_at)) {
                return 'waktu pembuatan/perubahan berbeda atau tidak tersedia';
            }
            // Corrections can retain GPS/photo metadata from a real attendance.
            foreach (['office_id', 'latitude', 'longitude', 'accuracy_m', 'distance_m', 'geofence_status', 'user_agent', 'face_score', 'face_verified_at', 'face_model_version'] as $field) {
                if ($record->{$field} !== null) {
                    return 'catatan menyimpan metadata '.$field;
                }
            }
            $prefix = 'Koreksi '.($record->action === 'CHECK_IN' ? 'clock in' : 'clock out').' disetujui admin: ';
            if (! $requests->contains(fn ($request) => $record->note === $prefix.$request->reason)) {
                return 'keterangan catatan tidak sama dengan alasan pengajuan';
            }
        }

        return null;
    }
}
