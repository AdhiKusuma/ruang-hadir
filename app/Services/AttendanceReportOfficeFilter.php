<?php

namespace App\Services;

use App\Models\Office;
use Illuminate\Support\Facades\DB;

class AttendanceReportOfficeFilter
{
    private array $units;
    private array $employees;
    private array $names = [];
    private array $officeCodes = [];

    public function __construct()
    {
        $this->units = array_column(json_decode(file_get_contents(resource_path('data/office-hierarchy.json')), true, 512, JSON_THROW_ON_ERROR), null, 'code');
        $this->employees = $this->loadSimpegEmployeeUnits();
        foreach ($this->units as $code => $unit) {
            $this->names[OfficeResolver::normalize($unit['name'])][] = (string) $code;
        }
        foreach (Office::all() as $office) {
            $this->officeCodes[$office->id] = $this->codeForOffice($office);
        }
    }

    private function codeForOffice(Office $office): ?string
    {
        if ($office->office_code && isset($this->units[$office->office_code])) {
            return $office->office_code;
        }

        return $this->uniqueCode($office->office_name);
    }

    private function uniqueCode(?string $name): ?string
    {
        $codes = $this->names[OfficeResolver::normalize($name)] ?? [];

        return count($codes) === 1 ? $codes[0] : null;
    }

    /** @return array<string, string> */
    private function loadSimpegEmployeeUnits(): array
    {
        if (! config('database.connections.simpeg.database')) {
            return [];
        }

        try {
            return DB::connection('simpeg')
                ->table('tb_jabatan')
                ->select(['id_peg', 'unit_kerja'])
                ->whereIn('status_jab', ['Aktif', 'Atif'])
                ->whereNotNull('id_peg')
                ->whereNotNull('unit_kerja')
                ->get()
                ->groupBy('id_peg')
                ->map(function ($rows): ?string {
                    $codes = $rows->pluck('unit_kerja')
                        ->map(fn ($code) => trim((string) $code))
                        ->filter()
                        ->unique()
                        ->values();

                    return $codes->count() === 1 ? $codes->first() : null;
                })
                ->filter()
                ->all();
        } catch (\Throwable $error) {
            report($error);

            return [];
        }
    }

    public function matches(array $row, ?Office $office): bool
    {
        if (! $office) {
            return false;
        }
        $selected = $this->codeForOffice($office);
        $user = $row['user'];
        $employeeCode = $this->employeeCode($user);

        if ($selected && $employeeCode) {
            return $this->units[$selected]['level'] === 'KC'
                ? $this->units[$selected]['branch_code'] === ($this->units[$employeeCode]['branch_code'] ?? null)
                : $selected === $employeeCode;
        }
        return $user->office_id !== null
            ? (string) $user->office_id === (string) $office->id
            : OfficeResolver::normalize($user->branch) === OfficeResolver::normalize($office->office_name);
    }

    public function matchesType(array $row, string $type): bool
    {
        $code = $this->employeeCode($row['user']);
        if (! $code || ! isset($this->units[$code])) {
            return false;
        }

        return match ($type) {
            'Kantor pusat' => $this->units[$code]['level'] === 'KP',
            'Kantor wilayah' => str_starts_with($code, '000') && ! in_array($this->units[$code]['level'], ['KP', 'KC', 'KK'], true),
            'Kantor cabang' => $this->units[$code]['level'] === 'KC',
            'Kantor kas' => $this->units[$code]['level'] === 'KK',
            default => false,
        };
    }

    private function employeeCode($user): ?string
    {
        // Penempatan eksplisit didahulukan; jika kosong ikuti unit SIMPEG.
        return $user->office_id !== null
            ? ($this->officeCodes[$user->office_id] ?? null)
            : ($this->employees[$user->employee_id] ?? $this->uniqueCode($user->branch));
    }
}
