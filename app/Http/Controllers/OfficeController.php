<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
use App\Models\Office;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class OfficeController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim($request->string('search')->toString());
        $editingOffice = $request->filled('edit')
            ? Office::query()->findOrFail($request->integer('edit'))
            : null;

        return view('admin.offices', [
            'offices' => Office::query()
                ->when($search !== '', function ($query) use ($search) {
                    $query->where(function ($inner) use ($search) {
                        $inner->where('office_name', 'like', '%' . $search . '%')
                            ->orWhere('branch_name', 'like', '%' . $search . '%')
                            ->orWhere('branch_code', 'like', '%' . $search . '%');
                    });
                })
                ->orderBy('office_name')
                ->paginate(12)
                ->withQueryString(),
            'editingOffice' => $editingOffice,
            'pendingCount' => AttendanceRequest::query()->where('status', 'PENDING')->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Office::create($this->validatedData($request));
        Cache::forget('admin:sampling-rows:v1');

        return to_route('admin.offices')->with('success', 'Kantor berhasil ditambahkan.');
    }

    public function update(Request $request, Office $office): RedirectResponse
    {
        $office->update($this->validatedData($request));
        Cache::forget('admin:sampling-rows:v1');

        return to_route('admin.offices')->with('success', 'Pengaturan kantor berhasil diperbarui.');
    }

    private function validatedData(Request $request): array
    {
        $data = $request->validate([
            'office_name' => ['required', 'string', 'max:255'],
            'branch_code' => ['nullable', 'string', 'max:40'],
            'branch_name' => ['nullable', 'string', 'max:255'],
            'office_type' => ['nullable', 'string', 'max:40'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_m' => ['required', 'integer', 'min:10', 'max:10000'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $data['active'] = $request->boolean('active');

        return $data;
    }
}
