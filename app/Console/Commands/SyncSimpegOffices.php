<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Office;
use App\Models\User;
use App\Services\AttendanceFactService;
use App\Services\OfficeResolver;
use App\Services\SimpegOfficeAssignments;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SyncSimpegOffices extends Command
{
    protected $signature = 'simpeg:sync-offices
        {--apply : Simpan perubahan penempatan dari SIMPEG}
        {--employee= : Batasi pemeriksaan pada satu ID pegawai}';

    protected $description = 'Pratinjau atau sinkronkan kantor pegawai dari jabatan aktif SIMPEG yang sudah berlaku';

    public function handle(SimpegOfficeAssignments $source, AttendanceFactService $facts): int
    {
        $lock = Cache::lock('simpeg-sync-offices', 900);
        if (! $lock->get()) {
            $this->error('Sinkronisasi SIMPEG lain masih berjalan.');

            return self::FAILURE;
        }
        try {
            return $this->synchronize($source, $facts);
        } catch (\Throwable $error) {
            report($error);
            $this->error('Sinkronisasi gagal. Periksa koneksi/struktur SIMPEG dan log Laravel.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function synchronize(SimpegOfficeAssignments $source, AttendanceFactService $facts): int
    {
        $employeeId = trim((string) $this->option('employee')) ?: null;
        // Read the entire source before opening any local write transaction.
        $snapshot = $source->read($employeeId);
        $offices = Office::query()->whereNotNull('office_code')->get()->groupBy('office_code');
        $employees = User::query()->where('role', 'employee')
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->with(['assignedOffice', 'allowedOffices'])->get();
        $changes = [];
        $skipped = 0;
        foreach ($employees as $employee) {
            $id = $employee->employee_id;
            if (isset($snapshot['issues'][$id])) {
                $this->warn($id.': '.$snapshot['issues'][$id]);
                $skipped++;

                continue;
            }
            $code = $snapshot['assignments'][$id] ?? null;
            if ($code === null) {
                $this->warn($id.': Tidak ada jabatan aktif SIMPEG yang dapat dipakai.');
                $skipped++;

                continue;
            }
            $office = $this->usableOffice($offices, $code);
            if (! $office) {
                $this->warn($id.': Kantor '.$code.' tidak ditemukan, ganda, nonaktif, atau belum memiliki koordinat.');
                $skipped++;

                continue;
            }
            $parent = null;
            if (mb_strtolower(trim((string) $office->office_type)) === 'kantor kas') {
                $parent = $this->usableOffice($offices, (string) $office->branch_code);
                if (! $parent || mb_strtolower(trim((string) $parent->office_type)) !== 'kantor cabang') {
                    $this->warn($id.': Cabang induk kantor '.$code.' belum valid/aktif.');
                    $skipped++;

                    continue;
                }
            }
            $branch = $office->branch_name ?: $office->office_name;
            // SIMPEG owns only automatically granted locations, not admin choices.
            $moving = (int) $employee->office_id !== (int) $office->id;
            $sharedIds = app(OfficeResolver::class)->sharedHeadOfficeLocations($office, $branch, $offices->flatten())->pluck('id');
            $manualIds = $employee->allowedOffices
                ->filter(fn (Office $location) => ! $location->pivot->simpeg_managed)
                ->modelKeys();
            $locationIds = $moving
                ? collect($manualIds)->merge([$office->id, $parent?->id])->merge($sharedIds)->filter()->unique()->values()->all()
                : collect($employee->allowedOffices->modelKeys())->merge($sharedIds)->unique()->values()->all();
            $locationsChanged = collect($locationIds)->sort()->values()->all() !== $employee->allowedOffices->pluck('id')->sort()->values()->all();
            if (! $moving && ! $locationsChanged && $employee->branch === $branch) {
                continue;
            }
            $changes[] = compact('employee', 'office', 'branch', 'locationIds', 'moving', 'manualIds', 'locationsChanged');
            $old = $employee->assignedOffice?->office_name ?: ($employee->branch ?: 'Belum ditetapkan');
            $this->line($id.' · '.$employee->name.': '.$old.' → '.$office->office_name.' ('.$code.')'
                .(($moving || $locationsChanged) ? ' · '.count($locationIds).' lokasi izin (pilihan admin dipertahankan)' : ''));
        }
        $this->info(count($changes).' perubahan; '.$skipped.' pegawai perlu diperiksa/dilewati.');
        if (! $this->option('apply')) {
            $this->line('Pratinjau saja. Jalankan dengan --apply untuk menyimpan. Saat mutasi, hanya lokasi otomatis SIMPEG yang diganti; pilihan admin dipertahankan.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes): void {
            foreach ($changes as $change) {
                ['employee' => $before, 'office' => $office, 'branch' => $branch, 'locationIds' => $locationIds, 'moving' => $moving, 'manualIds' => $manualIds, 'locationsChanged' => $locationsChanged] = $change;
                $employee = User::query()->lockForUpdate()->findOrFail($before->id);
                $oldIds = $before->allowedOffices->modelKeys();
                if ($employee->role !== 'employee' || $employee->office_id !== $before->office_id
                    || $employee->branch !== $before->branch
                    || $employee->allowedOffices()->pluck('offices.id')->sort()->values()->all() !== collect($oldIds)->sort()->values()->all()) {
                    throw new \RuntimeException('Penempatan berubah selama sinkronisasi; ulangi pratinjau.');
                }
                $employee->forceFill(['office_id' => $office->id, 'branch' => $branch])->save();
                if ($moving || $locationsChanged) {
                    $employee->allowedOffices()->sync(collect($locationIds)->mapWithKeys(
                        fn ($id) => [$id => ['simpeg_managed' => ! in_array($id, $manualIds, true)]],
                    )->all());
                }
                AuditLog::create([
                    'action' => 'simpeg.office.synced',
                    'auditable_type' => User::class,
                    'auditable_id' => $employee->id,
                    'description' => 'Penempatan pegawai disinkronkan dari SIMPEG.',
                    'metadata' => [
                        'employee_id' => $employee->employee_id,
                        'office_code' => $office->office_code,
                        'preserves_manual_locations' => true,
                        'before' => ['office_id' => $before->office_id, 'branch' => $before->branch, 'office_ids' => $oldIds],
                        'after' => ['office_id' => $office->id, 'branch' => $branch, 'office_ids' => $locationIds],
                    ],
                ]);
            }
        });
        foreach ($changes as $change) {
            $facts->refreshEmployeeDateSafely($change['employee']->employee_id, now(config('attendance.timezone')));
        }
        $this->info('Penempatan tersimpan. Riwayat absensi dan pengajuan tidak diubah.');

        return self::SUCCESS;
    }

    private function usableOffice(Collection $offices, string $code): ?Office
    {
        $matches = $offices->get($code, collect());
        if ($matches->count() !== 1) {
            return null;
        }
        $office = $matches->first();

        return $office->active && $office->latitude !== null && $office->longitude !== null ? $office : null;
    }
}
