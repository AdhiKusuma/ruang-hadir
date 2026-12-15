<?php

namespace App\Services;

use App\Models\Office;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Central server-side access rules for administrator data.
 *
 * An ALL admin keeps the existing behaviour. A SCOPED admin is assigned one
 * or more offices; assigning a branch office also includes its cash offices.
 */
class AdminScopeService
{
    private ?Collection $offices = null;
    private array $officeIdCache = [];
    private array $officeNameCache = [];

    public function isGlobal(?User $admin): bool
    {
        return ! $admin?->isScopedAdmin();
    }

    public function officeIds(User $admin): Collection
    {
        if ($this->isGlobal($admin)) {
            return Office::query()->where('active', true)->pluck('id');
        }
        if (isset($this->officeIdCache[$admin->id])) {
            return $this->officeIdCache[$admin->id];
        }

        $selected = $admin->relationLoaded('adminOffices')
            ? $admin->adminOffices
            : $admin->adminOffices()->where('offices.active', true)->get();
        $selectedIds = $selected->pluck('id')->map(fn ($id) => (int) $id);
        if ($selectedIds->isEmpty()) {
            return $this->officeIdCache[$admin->id] = collect();
        }

        $branchCodes = $selected
            ->filter(fn (Office $office) => mb_strtolower((string) $office->office_type) === 'kantor cabang')
            ->pluck('office_code')
            ->filter()
            ->values();

        return $this->officeIdCache[$admin->id] = Office::query()
            ->where('active', true)
            ->where(function ($query) use ($selectedIds, $branchCodes) {
                $query->whereIn('id', $selectedIds->all());
                if ($branchCodes->isNotEmpty()) {
                    $query->orWhereIn('branch_code', $branchCodes->all());
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values();
    }

    public function scopeEmployeeQuery(Builder $query, User $admin): Builder
    {
        if ($this->isGlobal($admin)) {
            return $query;
        }

        $officeIds = $this->officeIds($admin);
        if ($officeIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        $officeNames = $this->scopedOfficeNames($officeIds);

        return $query->where(function ($employeeQuery) use ($officeIds, $officeNames) {
            $employeeQuery
                ->whereIn('office_id', $officeIds->all())
                ->orWhereHas('allowedOffices', fn ($officeQuery) => $officeQuery->whereIn('offices.id', $officeIds->all()));

            if ($officeNames->isNotEmpty()) {
                $employeeQuery->orWhereIn('branch', $officeNames->all());
            }
        });
    }

    public function scopeRequestQuery(Builder $query, User $admin): Builder
    {
        if ($this->isGlobal($admin)) {
            return $query;
        }

        return $query->whereHas('user', fn (Builder $userQuery) => $this->scopeEmployeeQuery($userQuery, $admin));
    }

    public function allowsEmployee(User $admin, ?User $employee): bool
    {
        if ($this->isGlobal($admin)) {
            return true;
        }
        if (! $employee) {
            return false;
        }

        $officeIds = $this->officeIds($admin);
        $employee->loadMissing(['allowedOffices:id', 'assignedOffice:id,office_name,branch_name']);
        if ($employee->office_id !== null && $officeIds->contains((int) $employee->office_id)) {
            return true;
        }
        if ($employee->allowedOffices->pluck('id')->intersect($officeIds)->isNotEmpty()) {
            return true;
        }

        return $this->scopedOfficeNames($officeIds)->contains((string) $employee->branch);
    }

    public function filterRows(Collection $rows, User $admin): Collection
    {
        if ($this->isGlobal($admin)) {
            return $rows;
        }

        $officeIds = $this->officeIds($admin);
        $officeNames = $this->scopedOfficeNames($officeIds);

        return $rows->filter(function (array $row) use ($officeIds, $officeNames): bool {
            $user = $row['user'];
            if ($user->office_id !== null && $officeIds->contains((int) $user->office_id)) {
                return true;
            }
            if ($user->relationLoaded('allowedOffices') && $user->allowedOffices->pluck('id')->intersect($officeIds)->isNotEmpty()) {
                return true;
            }

            return $officeNames->contains((string) $user->branch);
        })->values();
    }

    private function scopedOfficeNames(Collection $officeIds): Collection
    {
        $key = $officeIds->sort()->implode(',');
        if (isset($this->officeNameCache[$key])) {
            return $this->officeNameCache[$key];
        }
        $offices = $this->allOffices();
        $selected = $offices->whereIn('id', $officeIds);
        $codedNames = $offices->whereNotNull('office_code')
            ->groupBy(fn (Office $office) => OfficeResolver::normalize($office->office_name));

        return $this->officeNameCache[$key] = $selected->flatMap(function (Office $office) use ($codedNames) {
            $type = mb_strtolower((string) $office->office_type);
            $name = trim($office->office_name);
            if ($type === 'kantor cabang' && preg_match('/^kc\.?\s+(.+)$/iu', $name, $matches)) {
                return [$name, 'KC '.$matches[1], 'Kantor Cabang '.$matches[1]];
            }
            if ($type === 'kantor kas' && $codedNames->get(OfficeResolver::normalize($name), collect())->count() === 1) {
                $suffix = preg_replace('/^(?:kankas|kantor\s+kas)\s*/iu', '', $name);

                return [$name, 'KanKas '.$suffix, 'Kantor Kas '.$suffix];
            }

            return [];
        })
            ->filter()
            ->unique()
            ->values();
    }

    private function allOffices(): Collection
    {
        return $this->offices ??= Office::query()
            ->where('active', true)
            ->get(['id', 'office_code', 'branch_code', 'office_type', 'office_name', 'branch_name']);
    }
}
