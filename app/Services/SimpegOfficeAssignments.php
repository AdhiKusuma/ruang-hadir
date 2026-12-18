<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SimpegOfficeAssignments
{
    /** @return array{assignments: array<string, string>, issues: array<string, string>} */
    public function read(?string $employeeId = null): array
    {
        if (! config('database.connections.simpeg.database')) {
            throw new \RuntimeException('Koneksi SIMPEG belum diatur. Isi SIMPEG_DB_DATABASE dan kredensial koneksinya.');
        }

        // This connection is read-only. Numeric primary keys never cross databases.
        $rows = DB::connection('simpeg')->table('tb_jabatan')
            ->select(['id_peg', 'unit_kerja', 'tmt_jabatan'])
            ->whereIn(DB::raw('LOWER(TRIM(status_jab))'), ['aktif', 'atif'])
            ->when($employeeId !== null, fn ($query) => $query->where('id_peg', $employeeId))
            ->whereNotNull('id_peg')
            ->get();
        $today = now(config('attendance.timezone'))->toDateString();
        $assignments = [];
        $issues = [];

        foreach ($rows->groupBy(fn ($row) => trim((string) $row->id_peg)) as $id => $positions) {
            if ((string) $id === '') {
                continue;
            }
            $effective = [];
            foreach ($positions as $position) {
                $date = trim((string) $position->tmt_jabatan);
                if ($date === '' || $date === '0000-00-00') {
                    $date = '0000-00-00';
                } else {
                    try {
                        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);
                        if (! $parsed || $parsed->format('Y-m-d') !== $date) {
                            throw new \RuntimeException('Tanggal tidak valid.');
                        }
                    } catch (\Throwable) {
                        $issues[$id] = 'Tanggal mulai jabatan tidak valid di SIMPEG.';

                        continue;
                    }
                }
                if ($date <= $today) {
                    $effective[] = ['date' => $date, 'code' => trim((string) $position->unit_kerja)];
                }
            }
            if (isset($issues[$id])) {
                continue;
            }
            if ($effective === []) {
                $issues[$id] = 'Jabatan aktif belum berlaku; penempatan saat ini dipertahankan.';

                continue;
            }
            $latest = max(array_column($effective, 'date'));
            $codes = collect($effective)->where('date', $latest)->pluck('code')->unique()->values();
            if ($codes->count() !== 1 || ! preg_match('/^\d{6}$/', $codes->first())) {
                $issues[$id] = 'Kode kantor kosong/tidak valid atau jabatan aktif terbaru memiliki kantor berbeda.';

                continue;
            }
            $assignments[$id] = $codes->first();
        }

        return compact('assignments', 'issues');
    }
}
