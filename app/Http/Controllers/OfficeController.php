<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
use App\Models\Office;
use App\Services\OfficeDirectory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OfficeController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim($request->string('search')->toString());
        $editingOffice = $request->filled('edit')
            ? Office::query()->findOrFail($request->integer('edit'))
            : null;
        $type = trim($request->string('type')->toString());
        $branch = trim($request->string('branch')->toString());
        $directoryOffices = app(OfficeDirectory::class)->offices();
        $codes = $directoryOffices->pluck('office_code')->all();
        $matches = static fn (Office $office): bool =>
            ($search === '' || str_contains(mb_strtolower($office->office_name.' '.$office->office_code.' '.$office->branch_name), mb_strtolower($search)))
            && ($type === '' || mb_strtolower((string) $office->office_type) === mb_strtolower($type));
        $groups = $directoryOffices
            ->filter(fn (Office $office) => ! $office->branch_code || ! in_array($office->branch_code, $codes, true) || $office->branch_code === $office->office_code)
            ->map(function (Office $parent) use ($directoryOffices, $matches, $search, $type, $branch): ?array {
                if ($branch !== '' && $branch !== $parent->office_code) {
                    return null;
                }
                $children = $directoryOffices->filter(fn (Office $office) => $office->branch_code && $office->branch_code === $parent->office_code && $office->id !== $parent->id);
                $parentMatches = $matches($parent);
                $visibleChildren = $children->filter(fn (Office $office) =>
                    ($search !== '' && str_contains(mb_strtolower($parent->office_name.' '.$parent->office_code), mb_strtolower($search)) && ($type === '' || mb_strtolower((string) $office->office_type) === mb_strtolower($type)))
                    || $matches($office)
                );
                if (! $parentMatches && $visibleChildren->isEmpty()) {
                    return null;
                }

                return ['parent' => $parent, 'children' => $visibleChildren->values(), 'total_children' => $children->count()];
            })
            ->filter()
            ->values();

        return view('admin.offices', [
            'offices' => $directoryOffices,
            'officeGroups' => $groups,
            'editingOffice' => $editingOffice,
            'officeTypes' => collect(['Kantor pusat', 'Kantor wilayah', 'Kantor cabang', 'Kantor kas'])
                ->merge($directoryOffices->pluck('office_type'))->filter()->unique()->values(),
            'parentBranches' => $directoryOffices->filter(fn (Office $office) => mb_strtolower((string) $office->office_type) === 'kantor cabang')->values(),
            'directoryType' => $type,
            'directoryBranch' => $branch,
            'pendingCount' => AttendanceRequest::query()->where('status', 'PENDING')->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Office::create($this->validatedData($request));

        return to_route('admin.offices')->with('success', 'Kantor berhasil ditambahkan.');
    }

    public function update(Request $request, Office $office): RedirectResponse
    {
        $office->update($this->validatedData($request, $office));

        return to_route('admin.offices')->with('success', 'Pengaturan kantor berhasil diperbarui.');
    }

    private function validatedData(Request $request, ?Office $office = null): array
    {
        $data = $request->validate([
            'office_name' => ['required', 'string', 'max:255'],
            'office_code' => $office ? ['nullable'] : ['required', 'regex:/^\d{6}$/', \Illuminate\Validation\Rule::unique('offices', 'office_code')],
            'branch_code' => ['nullable', 'string', 'max:40'],
            'office_type' => ['nullable', 'string', 'max:40'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_m' => ['required', 'integer', 'min:10', 'max:10000'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $data['active'] = $request->boolean('active');
        $parentCode = trim((string) ($data['branch_code'] ?? ''));
        if ($parentCode !== '') {
            $parent = Office::query()->where('office_code', $parentCode)->whereRaw('LOWER(office_type) = ?', ['kantor cabang'])->first();
            if (! $parent || ($office && $parent->id === $office->id)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['branch_code' => 'Cabang induk tidak valid.']);
            }
            $data['branch_code'] = $parent->office_code;
            $data['branch_name'] = $parent->office_name;
        } else {
            $data['branch_code'] = null;
            $data['branch_name'] = null;
        }
        if ($office) {
            $data['office_code'] = $office->office_code;
        }

        return $data;
    }
}
