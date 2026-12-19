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
                    ->unique(fn ($row) => json_encode([$this->officeCode((string) $row->unit_kerja), $this->normalize($row->jabatan), $this->jobCode($row->kode_jabatan)]));
                if ($latestPositions->count() !== 1) {
                    continue;
                }
                $office = $offices->get($user->office_id);
                if (! $office || ! $office->office_code
                    || $this->officeCode((string) $position->unit_kerja) !== $this->officeCode($office->office_code)) {
                    continue;
                }
                $result[$user->employee_id] = array_filter(['job' => trim((string) $position->jabatan)], fn ($value) => $value !== '');
                $type = mb_strtolower((string) $office?->office_type);
                $scope = in_array($type, ['kantor cabang', 'kantor kas']) ? 'KC' : ($type === 'kantor wilayah' ? 'KANWIL' : 'KP');
                $matches = $masters->filter(fn ($m) => $this->normalize($m->nama_jabatan) === $this->normalize($position->jabatan) && strtoupper(trim((string) $m->lingkup)) === $scope);
                if ($matches->count() > 1) {
                    // Use a job code only within candidates matching both name and scope.
                    // Old SIMPEG codes can refer to a different role after master revisions.
                    $byCode = $matches->filter(fn ($m) => $this->jobCode($m->kode_jabatan) === $this->jobCode($position->kode_jabatan));
                    if ($byCode->count() === 1) $matches = $byCode;
                }
                // Duplicate masters may still agree on unit or level. Resolve each
                // field independently, leaving conflicting values unavailable.
                foreach (['unit' => 'nama_unit_kerja', 'level' => 'level'] as $field => $column) {
                    $values = $matches->pluck($column)->map(fn ($value) => trim((string) $value))
                        ->filter(fn ($value) => $value !== '')->unique(fn ($value) => $this->normalize($value));
                    if ($values->count() === 1) $result[$user->employee_id][$field] = $values->first();
                }
                $fallback = config('simpeg.report_unit_fallbacks.'.$user->employee_id);
                if ($matches->isEmpty()
                    && is_array($fallback)
                    && $this->officeCode((string) ($fallback['office_code'] ?? '')) === $this->officeCode($office->office_code)
                    && $this->normalize($fallback['job'] ?? '') === $this->normalize($position->jabatan)) {
                    foreach (['unit', 'level'] as $field) {
                        if (! isset($result[$user->employee_id][$field]) && trim((string) ($fallback[$field] ?? '')) !== '') {
                            $result[$user->employee_id][$field] = trim($fallback[$field]);
                        }
                    }
                }
            }

            return $result;
        } catch (\Throwable $error) {
            report($error);

            return [];
        }
    }

    private function normalize(?string $value): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $value)));
    }

    private function officeCode(string $code): string
    {
        $code = trim($code);

        return preg_match('/^\d{3}$/', $code) ? $code.'000' : $code;
    }

    private function jobCode(string|int|null $code): string
    {
        $code = trim((string) $code);

        return ctype_digit($code) ? (string) (int) $code : $code;
    }
}
