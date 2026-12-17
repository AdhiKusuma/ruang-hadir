<?php

namespace App\Console\Commands;

use App\Models\Office;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneUnusedLegacyOffices extends Command
{
    protected $signature = 'offices:prune-unused {--apply : Hapus kantor tanpa kode yang tidak direferensikan}';

    protected $description = 'Tinjau atau hapus kantor tanpa kode yang tidak dipakai pegawai maupun riwayat';

    private const REFERENCE_TABLES = [
        'users',
        'employee_office_accesses',
        'admin_office_accesses',
        'branch_office_accesses',
        'attendances',
        'attendance_daily_facts',
        'geofence_logs',
        'announcements',
        'documents',
    ];

    public function handle(): int
    {
        $legacy = Office::query()
            ->where(fn ($query) => $query->whereNull('office_code')->orWhere('office_code', ''))
            ->orderBy('id')
            ->get();
        $unused = $legacy->reject(fn (Office $office) => $this->isReferenced($office->id));

        $this->info($legacy->count().' kantor tanpa kode: '.$unused->count().' tidak direferensikan, '.($legacy->count() - $unused->count()).' masih dipakai.');
        if (! $this->option('apply')) {
            $this->line('Jalankan dengan --apply untuk menghapus kantor yang tidak direferensikan.');

            return self::SUCCESS;
        }

        $deleted = DB::transaction(function () use ($unused): int {
            $count = 0;
            foreach ($unused as $office) {
                if (! $this->isReferenced($office->id)) {
                    $count += $office->delete() ? 1 : 0;
                }
            }

            return $count;
        });

        $this->info($deleted.' kantor tanpa kode dihapus.');

        return self::SUCCESS;
    }

    private function isReferenced(int $officeId): bool
    {
        foreach (self::REFERENCE_TABLES as $table) {
            if (DB::table($table)->where('office_id', $officeId)->exists()) {
                return true;
            }
        }

        return false;
    }
}
