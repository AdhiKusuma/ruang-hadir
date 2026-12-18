<?php

namespace App\Services;

use App\Models\BranchOfficeAccess;
use App\Models\Office;
use App\Models\User;
use Illuminate\Support\Collection;

class OfficeResolver
{
    public const SHARED_HEAD_OFFICE_CODES = ['000000', '001000', '000005'];

    public function allowedFor(User $user, ?Collection $offices = null): Collection
    {
        $offices ??= Office::query()->where('active', true)
            ->whereNotNull('latitude')->whereNotNull('longitude')->get();
        $primary = $user->office_id !== null
            ? ($offices->firstWhere('id', $user->office_id) ?? $user->assignedOffice)
            : null;
        $shared = $user->isEmployee()
            ? $this->sharedHeadOfficeLocations($primary, $user->branch, $offices)
            : collect();

        return $this->baseAllowedFor($user, $offices)->concat($shared)->unique('id')->values();
    }

    public function sharedHeadOfficeLocations(?Office $primary, ?string $branch, Collection $offices): Collection
    {
        // Placement determines membership, not a manually added visit location.
        $code = trim((string) $primary?->office_code);
        $eligible = $code !== ''
            ? in_array($code, self::SHARED_HEAD_OFFICE_CODES, true)
            : in_array(self::normalize($primary?->office_name ?: $branch), [
                'kantor pusat', 'kc utama', 'kantor imam bonjol',
            ], true);

        return $eligible ? $offices->filter(fn (Office $office) => $office->active && $office->latitude !== null && $office->longitude !== null
            && in_array((string) $office->office_code, self::SHARED_HEAD_OFFICE_CODES, true)
        )->values() : collect();
    }

    private function baseAllowedFor(User $user, Collection $offices): Collection
    {
        // A per-employee list overrides the default office/branch mapping.
        // Its cash offices also include their active parent branches.
        $explicitEmployeeOfficeIds = $user->relationLoaded('allowedOffices')
            ? $user->allowedOffices->pluck('id')->intersect($offices->pluck('id'))
            : $user->allowedOffices()
                ->where('offices.active', true)
                ->whereNotNull('offices.latitude')
                ->whereNotNull('offices.longitude')
                ->pluck('offices.id');

        if ($explicitEmployeeOfficeIds->isNotEmpty()) {
            return $this->withCashOfficeParents($offices->whereIn('id', $explicitEmployeeOfficeIds), $offices, true);
        }

        if ($user->office_id !== null) {
            return $this->withCashOfficeParents($offices->where('id', (int) $user->office_id), $offices);
        }

        $branch = trim((string) $user->branch);
        if ($branch === '') {
            return collect();
        }

        $explicitOfficeIds = BranchOfficeAccess::query()
            ->whereRaw('LOWER(branch_label) = ?', [mb_strtolower($branch)])
            ->pluck('office_id');

        if ($explicitOfficeIds->isNotEmpty()) {
            return $this->withCashOfficeParents($offices->whereIn('id', $explicitOfficeIds), $offices);
        }

        $normalizedBranch = self::normalize($branch);
        // Older employee imports use "Kota Salatiga" while the coded master
        // lists the same branch as "Kc. Salatiga".
        if ($normalizedBranch === 'kc kota salatiga') {
            $normalizedBranch = 'kc salatiga';
        }

        // Uncoded legacy points remain in the database for historical rows,
        // but new attendance must use active offices from the coded master.
        $offices = $offices->filter(fn (Office $office) => trim((string) $office->office_code) !== '')
            ->groupBy('office_code')
            ->map(function (Collection $duplicates, string $code): Office {
                $parentCode = preg_match('/^\d{6}$/', $code) ? substr($code, 0, 3).'000' : null;

                return $duplicates->first(fn (Office $office) => mb_strtolower((string) $office->office_type) === 'kantor kas'
                    && $office->branch_code === $parentCode
                ) ?? $duplicates->first();
            })
            ->values();

        if (str_starts_with($normalizedBranch, 'kankas ')) {
            $compactBranch = str_replace(' ', '', $normalizedBranch);
            $exactCashOffices = $offices->filter(fn (Office $office) => mb_strtolower((string) $office->office_type) === 'kantor kas'
                && str_replace(' ', '', self::normalize($office->office_name)) === $compactBranch
            )->values();
            if ($exactCashOffices->isNotEmpty()) {
                return $this->withCashOfficeParents($exactCashOffices, $offices);
            }
        }

        $matched = $offices->filter(function (Office $office) use ($normalizedBranch, $branch) {
            $normalizedName = self::normalize($office->office_name);
            $normalizedOfficeBranch = self::normalize($office->branch_name);

            if ($normalizedBranch === $normalizedName || $normalizedBranch === $normalizedOfficeBranch) {
                return true;
            }

            // Dua titik Kantor Pusat tetap bisa dipakai oleh pegawai Pusat.
            if (self::normalize($branch) === 'kantor pusat' && (
                strtoupper((string) $office->branch_code) === 'PUSAT'
                || in_array((string) $office->office_code, ['000000', '000005'], true)
            )) {
                return true;
            }

            return str_contains($normalizedBranch, $normalizedName)
                || str_contains($normalizedName, $normalizedBranch);
        })->values();

        if ($matched->isNotEmpty()) {
            return $this->withCashOfficeParents($matched, $offices);
        }

        // "Gondang Rejo" and "Gondangrejo" (and similar legacy spacing)
        // refer to the same named cash office in the master directory.
        $compactBranch = str_replace(' ', '', $normalizedBranch);

        $matched = $offices->filter(fn (Office $office) => str_replace(' ', '', self::normalize($office->office_name)) === $compactBranch
            || str_replace(' ', '', self::normalize($office->branch_name)) === $compactBranch
        )->values();

        return $this->withCashOfficeParents($matched, $offices);
    }

    private function withCashOfficeParents(Collection $locations, Collection $offices, bool $explicit = false): Collection
    {
        $cashOffices = $locations
            ->filter(fn (Office $office) => mb_strtolower((string) $office->office_type) === 'kantor kas'
                && trim((string) $office->office_code) !== '');

        $parents = $cashOffices
            ->map(fn (Office $office) => $offices->first(fn (Office $candidate) => $candidate->active
                && $candidate->latitude !== null
                && $candidate->longitude !== null
                && mb_strtolower((string) $candidate->office_type) === 'kantor cabang'
                && trim((string) $candidate->office_code) !== ''
                && $candidate->office_code === $office->branch_code
            ))
            ->filter()
            ->unique('id');

        // Some old branch labels match cash offices in several parent branches.
        // Do not grant access to multiple parent branches when the placement is ambiguous.
        if (! $explicit && $parents->count() > 1) {
            return $locations->values();
        }

        return $locations->concat($parents)->unique('id')->values();
    }

    public function nearest(User $user, float $latitude, float $longitude): ?array
    {
        $allowed = $this->allowedFor($user);
        if ($allowed->isEmpty()) {
            return null;
        }

        return $allowed
            ->map(function (Office $office) use ($latitude, $longitude) {
                return [
                    'office' => $office,
                    'distance_m' => $this->distanceMeters(
                        $latitude,
                        $longitude,
                        (float) $office->latitude,
                        (float) $office->longitude,
                    ),
                ];
            })
            ->sortBy('distance_m')
            ->first();
    }

    public static function normalize(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value));
        $value = preg_replace('/\bkantor\s+cabang\b/u', 'kc', $value);
        $value = preg_replace('/\bkantor\s+kas\b/u', 'kankas', $value);
        $value = preg_replace('/\s+/u', ' ', $value);
        $value = preg_replace('/[^\pL\pN]+/u', ' ', $value);

        return trim($value);
    }

    public static function distanceMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371000;
        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);
        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lonDelta / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
