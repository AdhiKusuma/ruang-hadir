<?php

namespace App\Http\Controllers;

use App\Models\ImportBatch;
use App\Services\SpreadsheetImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ImportController extends Controller
{
    public function create(): View
    {
        return view('imports.create', [
            'batches' => ImportBatch::query()->latest('id')->limit(10)->get(),
        ]);
    }

    public function store(Request $request, SpreadsheetImportService $importer): RedirectResponse
    {
        $validated = $request->validate([
            'dataset' => ['required', 'in:employees,offices,branch_map,attendance,geofence_logs,attendance_requests,pin_reset_requests,admins,settings'],
            'sheet_name' => ['nullable', 'string', 'max:100'],
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:51200'],
        ]);

        $batch = $importer->import(
            $request->file('file')->getRealPath(),
            $request->file('file')->getClientOriginalName(),
            $validated['dataset'],
            $request->user(),
            $validated['sheet_name'] ?? null,
        );

        return back()->with('import_batch', $batch);
    }
}
