<?php

namespace App\Services;

use App\Models\Office;
use Illuminate\Support\Collection;

class OfficeDirectory
{
    /** @return Collection<int, Office> */
    public function offices(): Collection
    {
        $master = collect(json_decode(file_get_contents(resource_path('data/office-master-2026-12.json')), true, 512, JSON_THROW_ON_ERROR))->keyBy('code');

        return Office::query()
            ->whereNotNull('office_code')
            ->orderBy('office_code')
            ->orderBy('office_name')
            ->get()
            ->groupBy('office_code')
            ->map(function (Collection $candidates, string $code) use ($master): Office {
                $expectedParent = $master->get($code)['parent_code'] ?? null;

                return $candidates->first(fn (Office $office) => $office->branch_code === $expectedParent)
                    ?? $candidates->first();
            })
            ->values();
    }

    /** @return Collection<int, array{label: string, branch_id: string, offices: Collection}> */
    public function reportGroups(): Collection
    {
        $offices = $this->offices()->filter(fn (Office $office) => $office->active)->values();
        $typeIs = static fn (Office $office, string $type): bool => mb_strtolower((string) $office->office_type) === mb_strtolower($type);
        $branches = $offices->filter(fn (Office $office) => $typeIs($office, 'Kantor cabang'))->values();
        $groups = collect();

        foreach (['Kantor pusat', 'Kantor wilayah'] as $type) {
            $members = $offices->filter(fn (Office $office) => $typeIs($office, $type))->values();
            if ($members->isNotEmpty()) {
                $groups->push(['label' => $type, 'branch_id' => '', 'offices' => $members]);
            }
        }

        foreach ($branches as $branch) {
            $members = collect([$branch])->concat($offices->filter(fn (Office $office) =>
                $typeIs($office, 'Kantor kas') && $office->branch_code === $branch->office_code
            ));
            $groups->push(['label' => $branch->display_name, 'branch_id' => (string) $branch->id, 'offices' => $members->values()]);
        }

        $listedIds = $groups->flatMap(fn (array $group) => $group['offices']->pluck('id'))->all();
        $other = $offices->whereNotIn('id', $listedIds)->values();
        if ($other->isNotEmpty()) {
            $groups->push(['label' => 'Kantor lainnya', 'branch_id' => '', 'offices' => $other]);
        }

        return $groups;
    }
}
