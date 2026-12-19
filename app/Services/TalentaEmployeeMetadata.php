<?php

namespace App\Services;

use App\Models\Office;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TalentaEmployeeMetadata
{
    public function read(Collection $users): array
    {
        if (! config('database.connections.simpeg.database') || $users->isEmpty()) {
            return [];
        }
        try {
            $jobs = DB::connection('simpeg')->table('tb_jabatan')
                ->whereIn('id_peg', $users->pluck('employee_id')->all())
                ->whereIn(DB::raw('LOWER(TRIM(status_jab))'), ['aktif', 'atif'])
                ->where(fn ($q) => $q->whereNull('tmt_jabatan')->orWhere('tmt_jabatan', '<=', now(config('attendance.timezone'))->toDateString()))
                ->orderByDesc('tmt_jabatan')->get(['id_peg', 'jabatan', 'kode_jabatan', 'unit_kerja', 'tmt_jabatan'])->groupBy('id_peg');
            $masters = DB::connection('simpeg')->table('tb_master_jabatan')->get(['kode_jabatan', 'nama_jabatan', 'nama_unit_kerja', 'level', 'lingkup']);
            $offices = Office::whereIn('id', $users->pluck('office_id')->filter()->all())->get()->keyBy('id');
            $result = [];
            foreach ($users as $user) {
                $positions = $jobs->get($user->employee_id, collect());
                $position = $positions->first();
                if (! $position) {
                    continue;
                }
                $latestPositions = $positions->where('tmt_jabatan', $position->tmt_jabatan)
                    ->unique(fn ($row) => json_encode([$row->unit_kerja, $row->jabatan, $row->kode_jabatan]));
                if ($latestPositions->count() !== 1) {
                    continue;
                }
                $office = $offices->get($user->office_id);
                if ($office?->office_code && trim((string) $position->unit_kerja) !== $office->office_code) {
                    continue;
                }
                $type = mb_strtolower((string) $office?->office_type);
                $scope = in_array($type, ['kantor cabang', 'kantor kas']) ? 'KC' : ($type === 'kantor wilayah' ? 'KANWIL' : 'KP');
                $matches = $masters->filter(fn ($m) => mb_strtolower(trim((string) $m->nama_jabatan)) === mb_strtolower(trim((string) $position->jabatan)) && strtoupper(trim((string) $m->lingkup)) === $scope);
                if ($matches->count() !== 1) {
                    continue;
                }
                $master = $matches->first();
                $result[$user->employee_id] = array_filter(['unit' => $master->nama_unit_kerja, 'level' => $master->level, 'job' => $position->jabatan], fn ($v) => trim((string) $v) !== '');
            }

            return $result;
        } catch (\Throwable $error) {
            report($error);

            return [];
        }
    }
}
