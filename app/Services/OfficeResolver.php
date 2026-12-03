<?php

namespace App\Services;

use App\Models\BranchOfficeAccess;
use App\Models\Office;
use App\Models\User;
use Illuminate\Support\Collection;

class OfficeResolver
{
    public function allowedFor(User $user): Collection
    {
        $offices = Office::query()
            ->where('active', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get();

        if ($user->office_id !== null) {
            return $offices->where('id', (int) $user->office_id)->values();
        }

        $branch = trim((string) $user->branch);
        if ($branch === '') {
            return collect();
        }

        $explicitOfficeIds = BranchOfficeAccess::query()
            ->whereRaw('LOWER(branch_label) = ?', [mb_strtolower($branch)])
            ->pluck('office_id');

        if ($explicitOfficeIds->isNotEmpty()) {
            return $offices->whereIn('id', $explicitOfficeIds)->values();
        }

        $normalizedBranch = self::normalize($branch);

        return $offices->filter(function (Office $office) use ($normalizedBranch, $branch) {
            $normalizedName = self::normalize($office->office_name);
            $normalizedOfficeBranch = self::normalize($office->branch_name);

            if ($normalizedBranch === $normalizedName || $normalizedBranch === $normalizedOfficeBranch) {
                return true;
            }

            // Dua titik Kantor Pusat tetap bisa dipakai oleh pegawai Pusat.
            if (self::normalize($branch) === 'kantor pusat' && strtoupper((string) $office->branch_code) === 'PUSAT') {
                return true;
            }

            return str_contains($normalizedBranch, $normalizedName)
                || str_contains($normalizedName, $normalizedBranch);
        })->values();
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
