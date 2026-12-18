<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Office;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RestoreSimpegManualLocations extends Command
{
    protected $signature = 'simpeg:restore-manual-locations
        {--employee= : ID pegawai yang lokasi khususnya ingin dipulihkan}
        {--apply : Pulihkan lokasi berdasarkan audit sinkronisasi lama}';

    protected $description = 'Pratinjau/pulihkan pilihan beberapa lokasi yang terhapus oleh sinkronisasi SIMPEG versi lama';

    public function handle(): int
    {
        $employeeId = trim((string) $this->option('employee'));
        if ($employeeId === '') {
            $this->error('Isi --employee=ID_PEGAWAI agar pemulihan ditujukan ke akun yang diperiksa.');

            return self::FAILURE;
        }
        $lock = Cache::lock('simpeg-sync-offices', 900);
        if (! $lock->get()) {
            $this->error('Sinkronisasi SIMPEG masih berjalan. Coba lagi setelah selesai.');

            return self::FAILURE;
        }
        try {
            return DB::transaction(function () use ($employeeId): int {
                $employee = User::query()->where('employee_id', $employeeId)->where('role', 'employee')->lockForUpdate()->firstOrFail();
                $audit = AuditLog::query()->where('action', 'simpeg.office.synced')
                    ->where('auditable_type', User::class)->where('auditable_id', $employee->id)->latest('id')->first();
                $metadata = $audit?->metadata ?? [];
                $beforeIds = collect($metadata['before']['office_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();
                if (! $audit || ($metadata['preserves_manual_locations'] ?? false) || $beforeIds->count() < 2) {
                    $this->warn('Tidak ada audit sinkronisasi lama yang menghapus beberapa lokasi khusus akun ini.');

                    return self::SUCCESS;
                }
                $current = $employee->allowedOffices()->get();
                $afterIds = collect($metadata['after']['office_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values();
                if ((int) $employee->office_id !== (int) ($metadata['after']['office_id'] ?? 0)
                    || $current->modelKeys() === []
                    || $current->pluck('id')->sort()->values()->all() !== $afterIds->all()
                    || $employee->updated_at->greaterThan($audit->created_at)) {
                    $this->warn('Penempatan sudah diubah setelah sinkronisasi lama. Pilihan sekarang dipertahankan; periksa melalui menu Pegawai.');

                    return self::SUCCESS;
                }
                $locations = Office::query()->whereIn('id', $beforeIds)->where('active', true)
                    ->whereNotNull('office_code')->where('office_code', '<>', '')
                    ->whereNotNull('latitude')->whereNotNull('longitude')->get();
                foreach ($locations as $office) {
                    $this->line($employeeId.' → '.$office->office_name.' ('.$office->office_code.')');
                }
                $missing = $beforeIds->diff($locations->modelKeys());
                if ($missing->isNotEmpty()) {
                    $this->warn('Lokasi lama yang tidak aktif/tidak valid dilewati: '.implode(', ', $missing->all()));
                }
                $ids = $locations->modelKeys();
                if (! $this->option('apply')) {
                    $this->line('Pratinjau saja. Tambahkan --apply untuk memulihkan pilihan lokasi aktif dari audit #'.$audit->id.'.');

                    return self::SUCCESS;
                }
                $employee->allowedOffices()->syncWithoutDetaching(collect($ids)->mapWithKeys(
                    fn ($id) => [$id => ['simpeg_managed' => false]],
                )->all());
                AuditLog::create([
                    'action' => 'simpeg.locations.restored', 'auditable_type' => User::class, 'auditable_id' => $employee->id,
                    'description' => 'Pilihan lokasi khusus dipulihkan dari audit sinkronisasi SIMPEG lama.',
                    'metadata' => ['source_audit_id' => $audit->id, 'employee_id' => $employeeId, 'office_ids' => $ids],
                ]);
                $this->info('Lokasi khusus dipulihkan. Kantor utama tetap mengikuti SIMPEG.');

                return self::SUCCESS;
            });
        } catch (\Throwable $error) {
            report($error);
            $this->error('Pemulihan gagal; periksa ID pegawai dan log Laravel.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
