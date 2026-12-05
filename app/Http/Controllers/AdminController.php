<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Holiday;
use App\Models\LeaveType;
use App\Models\Office;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AdminReportService;
use App\Services\AttendanceFactService;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AdminController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AdminReportService $reports,
        private readonly AttendanceFactService $facts,
    ) {}

    public function dashboard(Request $request): View
    {
        return $this->renderDashboard($request, 'summary');
    }

    public function employees(Request $request): View
    {
        return $this->renderDashboard($request, 'employees');
    }

    public function assignments(Request $request): View
    {
        $search = trim($request->string('search')->toString());
        $officeSearch = trim($request->string('office')->toString());
        $perPage = (int) $request->integer('per_page', 25);
        $perPage = in_array($perPage, [25, 50, 100, 200], true) ? $perPage : 25;

        $employees = User::query()
            ->with('assignedOffice:id,office_name,branch_name')
            ->select(['id', 'employee_id', 'name', 'department', 'branch', 'office_id'])
            ->where('role', 'employee')
            ->where('active', true)
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('employee_id', 'like', '%'.$search.'%')
                    ->orWhere('department', 'like', '%'.$search.'%');
            }))
            ->when($officeSearch !== '', fn ($query) => $query->where(function ($q) use ($officeSearch) {
                $q->where('branch', 'like', '%'.$officeSearch.'%')
                    ->orWhereHas('assignedOffice', fn ($office) => $office->where('office_name', 'like', '%'.$officeSearch.'%')->orWhere('branch_name', 'like', '%'.$officeSearch.'%'));
            }))
            ->orderBy('name')
            ->paginate($perPage, ['*'], 'assignment_page')
            ->withQueryString();

        return view('admin.assignments', [
            'employees' => $employees,
            'employeeSearch' => $search,
            'officeSearch' => $officeSearch,
            'perPage' => $perPage,
            'offices' => Office::query()
                ->where('active', true)
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->orderBy('office_name')
                ->get(['id', 'office_name', 'branch_name']),
        ]);
    }

    public function resetAttendance(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'string', 'max:80'],
            'attendance_date' => ['required', 'date_format:Y-m-d'],
            'action' => ['required', 'in:CHECK_IN,CHECK_OUT,BOTH'],
        ]);
        $employeeId = trim($validated['employee_id']);
        $date = Carbon::createFromFormat('Y-m-d', $validated['attendance_date'], config('attendance.timezone'))->startOfDay();
        $user = User::query()
            ->where('role', 'employee')
            ->where('employee_id', $employeeId)
            ->first();

        if (! $user) {
            return back()->withErrors(['employee_id' => 'Pegawai tidak ditemukan.']);
        }

        $actions = $validated['action'] === 'BOTH'
            ? ['CHECK_IN', 'CHECK_OUT']
            : [$validated['action']];

        $deleted = DB::transaction(function () use ($employeeId, $date, $actions): int {
            $query = Attendance::query()
                ->where('employee_id', $employeeId)
                ->where('attendance_date', $date->toDateString())
                ->whereIn('action', $actions);
            $deleted = $query->count();
            $query->delete();

            $this->facts->refreshEmployeeDate($employeeId, $date);

            return $deleted;
        });

        Cache::forget('admin:sampling-rows:v1');
        logger()->info('Admin reset attendance records', [
            'admin_id' => $request->user()?->id,
            'employee_id' => $employeeId,
            'attendance_date' => $date->toDateString(),
            'actions' => $actions,
            'deleted' => $deleted,
        ]);

        $actionLabel = match ($validated['action']) {
            'CHECK_IN' => 'clock in',
            'CHECK_OUT' => 'clock out',
            default => 'clock in dan clock out',
        };

        return redirect()
            ->route('admin.employees', ['date' => $date->toDateString()])
            ->with('success', $deleted > 0
                ? "Riwayat {$actionLabel} {$user->name} pada {$date->format('d/m/Y')} berhasil direset."
                : "Tidak ada riwayat {$actionLabel} {$user->name} pada {$date->format('d/m/Y')} yang perlu direset.");
    }

    public function assignOffice(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'string', 'max:80'],
            'office_id' => ['nullable', 'integer', 'exists:offices,id'],
            'department' => ['nullable', 'string', 'max:255'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $employeeId = trim($validated['employee_id']);
        $user = User::query()
            ->where('role', 'employee')
            ->where('employee_id', $employeeId)
            ->first();

        if (! $user) {
            return back()->withErrors(['employee_id' => 'Pegawai tidak ditemukan.']);
        }

        $officeId = $validated['office_id'] ?? null;
        $office = $officeId
            ? Office::query()
                ->where('active', true)
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->find((int) $officeId)
            : null;

        if ($officeId && ! $office) {
            return back()->withErrors(['office_id' => 'Kantor aktif tidak ditemukan.']);
        }

        $user->forceFill([
            'office_id' => $office?->id,
            'department' => array_key_exists('department', $validated) && trim((string) $validated['department']) !== ''
                ? trim((string) $validated['department'])
                : $user->department,
            'branch' => $office?->branch_name ?: ($office?->office_name ?: $user->branch),
        ])->save();

        $refreshDate = Carbon::parse($validated['date'] ?? now(), config('attendance.timezone'));
        $this->facts->refreshEmployeeDateSafely($employeeId, $refreshDate);
        Cache::forget('admin:sampling-rows:v1');

        logger()->info('Admin changed employee office assignment', [
            'admin_id' => $request->user()?->id,
            'employee_id' => $employeeId,
            'office_id' => $office?->id,
            'office_name' => $office?->office_name,
        ]);

        $message = $office
            ? "Penempatan {$user->name} diperbarui ke {$office->office_name}."
            : "Penempatan khusus {$user->name} dihapus. Sistem kembali mengikuti cabang pegawai.";

        return redirect()
            ->route('admin.assignments')
            ->with('success', $message);
    }

    public function approvals(Request $request): View
    {
        return $this->renderDashboard($request, 'approvals');
    }

    public function reports(Request $request): View
    {
        return $this->renderDashboard($request, 'reports');
    }

    public function auditLogs(Request $request): View
    {
        $search = trim($request->string('search')->toString());
        $logs = AuditLog::query()
            ->with('user:id,name,employee_id')
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $q->where('description', 'like', '%'.$search.'%')
                    ->orWhere('route_name', 'like', '%'.$search.'%')
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', '%'.$search.'%')->orWhere('employee_id', 'like', '%'.$search.'%'));
            }))
            ->when($request->filled('action'), fn ($query) => $query->where('action', strtolower($request->string('action')->toString())))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('admin.management', [
            'module' => 'audit-logs',
            'logs' => $logs,
            'search' => $search,
            'action' => strtolower($request->string('action')->toString()),
        ]);
    }

    public function users(Request $request): View
    {
        $search = trim($request->string('search')->toString());
        $role = $request->string('role')->toString();
        $role = in_array($role, ['all', 'admin', 'employee'], true) ? $role : 'all';
        $users = User::query()
            ->when($role !== 'all', fn ($query) => $query->where('role', $role))
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')->orWhere('employee_id', 'like', '%'.$search.'%');
            }))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return view('admin.management', [
            'module' => 'users',
            'users' => $users,
            'search' => $search,
            'role' => $role,
        ]);
    }

    public function storeUser(Request $request): RedirectResponse
    {
        $request->merge(['employee_id' => strtoupper(trim($request->string('employee_id')->toString()))]);
        $validated = $request->validate([
            'employee_id' => ['required', 'string', 'max:80', 'unique:users,employee_id'],
            'name' => ['required', 'string', 'max:255'],
            'pin' => ['required', 'string', 'min:4', 'max:128', 'confirmed'],
        ]);
        User::create([
            'employee_id' => strtoupper(trim($validated['employee_id'])),
            'name' => trim($validated['name']),
            'role' => 'admin',
            'password' => Hash::make($validated['pin']),
            'active' => true,
        ]);

        return back()->with('success', 'Akun admin berhasil ditambahkan.');
    }

    public function toggleUser(Request $request, User $user): RedirectResponse
    {
        abort_unless(in_array($user->role, ['admin', 'employee'], true), 404);
        if ($user->is($request->user())) {
            return back()->withErrors(['user' => 'Akun yang sedang digunakan tidak dapat dinonaktifkan.']);
        }
        $user->forceFill(['active' => ! $user->active])->save();

        $label = $user->isAdmin() ? 'admin' : 'pegawai';

        return back()->with('success', $user->active ? "Akun {$label} diaktifkan." : "Akun {$label} dinonaktifkan.");
    }

    public function updateUser(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->isAdmin(), 404);
        $request->merge(['employee_id' => strtoupper(trim($request->string('employee_id')->toString()))]);
        $validated = $request->validate([
            'employee_id' => ['required', 'string', 'max:80', Rule::unique('users', 'employee_id')->ignore($user->id)],
            'name' => ['required', 'string', 'max:255'],
        ]);
        $user->forceFill([
            'employee_id' => strtoupper(trim($validated['employee_id'])),
            'name' => trim($validated['name']),
        ])->save();

        return back()->with('success', 'Data akun admin berhasil diperbarui.');
    }

    public function deleteUser(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->isAdmin(), 404);
        if ($user->is($request->user())) {
            return back()->withErrors(['user' => 'Akun yang sedang digunakan tidak dapat dihapus.']);
        }
        if (User::query()->where('role', 'admin')->count() <= 1) {
            return back()->withErrors(['user' => 'Minimal satu akun admin harus tetap tersedia.']);
        }

        $user->delete();

        return back()->with('success', 'Akun admin berhasil dihapus.');
    }

    public function resetUserPassword(Request $request, User $user): RedirectResponse
    {
        abort_unless(in_array($user->role, ['admin', 'employee'], true), 404);
        $validated = $request->validate(['pin' => ['required', 'string', 'min:4', 'max:128', 'confirmed']]);
        $user->forceFill(['password' => Hash::make($validated['pin'])])->save();

        return back()->with('success', 'PIN akun berhasil diperbarui.');
    }

    public function settings(): View
    {
        $applicationSettings = [
            'token_days' => (int) (Setting::get('token_days') ?: 60),
            'theme_colors' => $this->jsonSetting('theme_colors', ['#202022']),
            'sidebar_colors' => $this->jsonSetting('sidebar_colors', ['#FFFFFF']),
            'login_colors' => $this->jsonSetting('login_colors', ['#F5F5F7', '#FFFFFF', '#EEF4F7']),
            'support_contacts' => $this->jsonSetting('support_contacts', []),
        ];

        return view('admin.management', [
            'module' => 'settings',
            'settings' => [
                'geofence_enabled' => $this->attendance->geofenceEnabled(),
                'default_clock_in' => Setting::get('default_clock_in') ?: config('attendance.default_clock_in'),
                'default_clock_out' => Setting::get('default_clock_out') ?: config('attendance.default_clock_out'),
                'face_match_threshold' => (float) (Setting::get('face_match_threshold') ?: config('attendance.face_match_threshold')),
            ],
            'applicationSettings' => $applicationSettings,
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $contacts = $request->input('support_contacts');
        if (is_array($contacts)) {
            foreach ($contacts as &$contact) {
                if (is_array($contact) && is_string($contact['phone'] ?? null)) {
                    $number = preg_replace('/[\s()+-]/', '', $contact['phone']);
                    $contact['phone'] = str_starts_with($number, '0') ? '62'.substr($number, 1) : $number;
                }
            }
            unset($contact);
            $request->merge(['support_contacts' => $contacts]);
        }

        $validated = $request->validate([
            'geofence_enabled' => ['nullable', 'boolean'],
            'default_clock_in' => ['required', 'date_format:H:i'],
            'default_clock_out' => ['required', 'date_format:H:i'],
            'face_match_threshold' => ['required', 'numeric', 'min:50', 'max:100'],
            'token_days' => ['required', 'integer', 'between:1,3650'],
            'theme_colors' => ['required', 'array', 'list', 'min:1', 'max:3'],
            'theme_colors.*' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'sidebar_colors' => ['required', 'array', 'list', 'min:1', 'max:3'],
            'sidebar_colors.*' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'login_colors' => ['required', 'array', 'list', 'min:1', 'max:3'],
            'login_colors.*' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'support_contacts' => ['nullable', 'array', 'list', 'max:10'],
            'support_contacts.*' => ['required', 'array:name,phone'],
            'support_contacts.*.name' => ['required', 'string', 'max:80'],
            'support_contacts.*.phone' => ['required', 'string', 'regex:/^[1-9][0-9]{7,14}$/D', 'distinct'],
        ], [
            'support_contacts.*.name.required' => 'Isi nama layanan WhatsApp.',
            'support_contacts.*.phone.regex' => 'Masukkan nomor WhatsApp yang valid, misalnya 0812… atau +62812…',
            'support_contacts.*.phone.distinct' => 'Nomor WhatsApp sudah digunakan di daftar ini.',
        ]);
        $previousClockIn  = Setting::get('default_clock_in') ?: config('attendance.default_clock_in');
        $previousClockOut = Setting::get('default_clock_out') ?: config('attendance.default_clock_out');

        DB::transaction(function () use ($request, $validated, $previousClockIn, $previousClockOut): void {
            Setting::updateOrCreate(['key' => 'geofence_enabled'], ['value' => $request->boolean('geofence_enabled') ? 'true' : 'false']);
            Setting::updateOrCreate(['key' => 'default_clock_in'], ['value' => $validated['default_clock_in']]);
            Setting::updateOrCreate(['key' => 'default_clock_out'], ['value' => $validated['default_clock_out']]);
            Setting::updateOrCreate(['key' => 'face_match_threshold'], ['value' => (string) $validated['face_match_threshold']]);
            Setting::updateOrCreate(['key' => 'token_days'], ['value' => (string) $validated['token_days']]);
            foreach (['theme_colors', 'sidebar_colors', 'login_colors', 'support_contacts'] as $key) {
                Setting::updateOrCreate(['key' => $key], ['value' => json_encode($validated[$key] ?? [], JSON_THROW_ON_ERROR)]);
            }

            // Keep the settings fields functional without overwriting custom
            // per-day hours such as Saturday's shorter schedule. Only rows
            // that still followed the previous defaults are updated.
            WorkSchedule::query()
                ->where('clock_in', $previousClockIn)
                ->where('clock_out', $previousClockOut)
                ->update([
                    'clock_in' => $validated['default_clock_in'],
                    'clock_out' => $validated['default_clock_out'],
                ]);
        });

        foreach (range(1, 7) as $weekday) {
            Cache::forget('attendance:schedule:'.$weekday);
        }

        return back()->with('success', 'Pengaturan aplikasi berhasil disimpan.');
    }

    private function jsonSetting(string $key, array $fallback): array
    {
        $value = Setting::get($key);
        if (! is_string($value) || trim($value) === '') {
            return $fallback;
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $fallback;
        }

        return is_array($decoded) ? $decoded : $fallback;
    }

    public function schedules(): View
    {
        $schedules = WorkSchedule::query()->orderBy('weekday')->get()->keyBy('weekday');
        $weekdays = collect(range(1, 7))->map(fn (int $weekday) => [
            'weekday' => $weekday,
            'label' => ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'][$weekday - 1],
            'schedule' => $schedules->get($weekday),
            'fallback' => config('attendance.weekly_schedule.'.$weekday),
        ]);

        return view('admin.management', [
            'module' => 'schedules',
            'weekdays' => $weekdays,
            'holidays' => Holiday::query()->where('active', true)->orderBy('holiday_date')->paginate(15, ['*'], 'holiday_page')->withQueryString(),
        ]);
    }

    public function storeSchedule(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'weekday' => ['required', 'integer', 'between:1,7'],
            'label' => ['required', 'string', 'max:30'],
            'clock_in' => ['nullable', 'date_format:H:i'],
            'clock_out' => ['nullable', 'date_format:H:i'],
            'active' => ['nullable', 'boolean'],
        ]);
        if ($request->boolean('active') && (! $validated['clock_in'] || ! $validated['clock_out'])) {
            return back()
                ->withErrors(['clock_in' => 'Jam masuk dan jam pulang wajib diisi jika jadwal aktif.'])
                ->withInput();
        }

        WorkSchedule::updateOrCreate(['weekday' => $validated['weekday']], [
            'label' => $validated['label'],
            'clock_in' => $validated['clock_in'] ?: null,
            'clock_out' => $validated['clock_out'] ?: null,
            'active' => $request->boolean('active'),
        ]);

        Cache::forget('attendance:schedule:'.$validated['weekday']);
        try {
            $this->facts->refreshDate(Carbon::now(config('attendance.timezone')));
        } catch (Throwable $error) {
            report($error);
        }

        return back()->with('success', 'Jadwal kerja berhasil disimpan.');
    }

    public function storeHoliday(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'holiday_date' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:255'],
        ]);
        $holidayDate = Carbon::createFromFormat('Y-m-d', $validated['holiday_date'], config('attendance.timezone'))->toDateString();
        Holiday::updateOrCreate(['holiday_date' => $holidayDate], ['name' => trim($validated['name']), 'active' => true]);

        return back()->with('success', 'Hari libur berhasil ditambahkan.');
    }

    public function deleteHoliday(Holiday $holiday): RedirectResponse
    {
        $holiday->delete();

        return back()->with('success', 'Hari libur dihapus.');
    }

    public function leaveTypes(): View
    {
        return view('admin.management', [
            'module' => 'leave-types',
            'leaveTypes' => LeaveType::query()->orderBy('name')->paginate(25)->withQueryString(),
        ]);
    }

    public function storeLeaveType(Request $request): RedirectResponse
    {
        $request->merge(['code' => strtoupper(trim($request->string('code')->toString()))]);
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'alpha_dash', 'unique:leave_types,code'],
            'name' => ['required', 'string', 'max:100', 'unique:leave_types,name'],
            'annual_days' => ['nullable', 'integer', 'min:0', 'max:366'],
        ]);
        LeaveType::create(['code' => strtoupper(trim($validated['code'])), 'name' => trim($validated['name']), 'annual_days' => $validated['annual_days'] ?? null, 'active' => true]);

        return back()->with('success', 'Jenis cuti berhasil ditambahkan.');
    }

    public function updateLeaveType(Request $request, LeaveType $leaveType): RedirectResponse
    {
        $request->merge(['code' => strtoupper(trim($request->string('code')->toString()))]);
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'alpha_dash', 'unique:leave_types,code,'.$leaveType->id],
            'name' => ['required', 'string', 'max:100', 'unique:leave_types,name,'.$leaveType->id],
            'annual_days' => ['nullable', 'integer', 'min:0', 'max:366'],
            'active' => ['nullable', 'boolean'],
        ]);
        $leaveType->update(['code' => strtoupper(trim($validated['code'])), 'name' => trim($validated['name']), 'annual_days' => $validated['annual_days'] ?? null, 'active' => $request->boolean('active')]);

        return back()->with('success', 'Jenis cuti berhasil diperbarui.');
    }

    public function documents(): View
    {
        return view('admin.management', [
            'module' => 'documents',
            'documents' => Document::query()->with('office')->latest()->paginate(20, ['*'], 'document_page')->withQueryString(),
            'announcements' => Announcement::query()->with('office')->where('active', true)->latest('published_at')->limit(10)->get(),
            'offices' => Office::query()->where('active', true)->orderBy('office_name')->get(['id', 'office_name']),
        ]);
    }

    public function storeDocument(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'office_id' => ['nullable', 'integer', 'exists:offices,id'],
            'file' => ['required', 'file', 'max:10240'],
        ]);
        $file = $request->file('file');
        Document::create([
            'title' => trim($validated['title']),
            'original_name' => $file->getClientOriginalName(),
            'file_path' => $file->store('admin-documents'),
            'mime_type' => $file->getClientMimeType(),
            'file_size' => $file->getSize(),
            'office_id' => $validated['office_id'] ?? null,
            'uploaded_by' => $request->user()->id,
        ]);

        return back()->with('success', 'Dokumen berhasil diunggah.');
    }

    public function downloadDocument(Document $document)
    {
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        return Storage::disk('local')->download($document->file_path, $document->original_name, ['Content-Type' => $document->mime_type ?: 'application/octet-stream']);
    }

    public function storeAnnouncement(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
            'office_id' => ['nullable', 'integer', 'exists:offices,id'],
        ]);
        $announcement = Announcement::create([
            'title' => trim($validated['title']),
            'body' => trim($validated['body']),
            'office_id' => $validated['office_id'] ?? null,
            'created_by' => $request->user()->id,
            'active' => true,
            'published_at' => now(config('attendance.timezone')),
        ]);

        // Deliver inbox notification to every active employee whose office
        // matches (or when the announcement targets all offices).
        try {
            $employeeQuery = \App\Models\User::query()
                ->where('role', 'employee')
                ->where('active', true);

            if ($announcement->office_id !== null) {
                $employeeQuery->where('office_id', $announcement->office_id);
            }

            $title = $announcement->title;
            $body  = \Illuminate\Support\Str::limit(strip_tags($announcement->body), 200);

            $employeeQuery->select(['id'])->chunkById(200, function ($employees) use ($announcement, $title, $body) {
                foreach ($employees as $employee) {
                    \App\Models\Notification::deliver(
                        userId: $employee->id,
                        kind: 'announcement',
                        sourceId: $announcement->id,
                        title: $title,
                        body: $body,
                    );
                }
            });
        } catch (\Throwable) {
            // Non-critical — never fail the publish because of a notif error.
        }

        return back()->with('success', 'Pengumuman berhasil diterbitkan.');
    }

    public function deleteAnnouncement(Announcement $announcement): RedirectResponse
    {
        $announcement->update(['active' => false]);
        \App\Models\Notification::query()
            ->where('kind', 'announcement')
            ->where('source_id', $announcement->id)
            ->delete();

        return back()->with('success', 'Pengumuman dihapus dari tampilan pegawai.');
    }

    public function specialRequests(Request $request, string $type): View
    {
        abort_unless(in_array($type, ['claims', 'overtime'], true), 404);
        $requestType = $type === 'claims' ? 'KLAIM' : 'LEMBUR';
        $requestTypeAliases = $type === 'claims'
            ? ['KLAIM', 'CLAIM', 'CLAIMS', 'REIMBURSEMENT']
            : ['LEMBUR', 'OVERTIME', 'OVERTIME_REQUEST'];
        $requests = AttendanceRequest::query()
            ->whereIn('request_type', $requestTypeAliases)
            ->when($request->filled('status'), fn ($query) => $query->where('status', strtoupper($request->string('status')->toString())))
            ->latest('submitted_at')
            ->paginate(20)
            ->withQueryString();

        return view('admin.management', [
            'module' => $type,
            'specialRequests' => $requests,
            'requestType' => $requestType,
            'status' => strtoupper($request->string('status')->toString()),
        ]);
    }

    public function claims(Request $request): View
    {
        return $this->specialRequests($request, 'claims');
    }

    public function overtime(Request $request): View
    {
        return $this->specialRequests($request, 'overtime');
    }

    public function attendance(Request $request): View
    {
        $filters = $this->attendanceReportFilters($request);
        $rows = $this->reports->attendanceReportRows($filters['from'], $filters['to']);
        $search = mb_strtolower($filters['search']);

        $filteredRows = $rows
            ->filter(function (array $row) use ($filters, $search): bool {
                $user = $row['user'];
                $matchesSearch = $search === ''
                    || str_contains(mb_strtolower((string) $user->name), $search)
                    || str_contains(mb_strtolower((string) $user->employee_id), $search)
                    || str_contains(mb_strtolower((string) $user->department), $search);
                $matchesOffice = $filters['office_id'] === '' || (string) $row['office_id'] === $filters['office_id'];
                $matchesStatus = $filters['status'] === '' || $this->attendanceStatusMatches($row, $filters['status']);

                return $matchesSearch && $matchesOffice && $matchesStatus;
            })
            ->sort(function (array $left, array $right): int {
                $dateOrder = $right['date']->timestamp <=> $left['date']->timestamp;

                return $dateOrder !== 0
                    ? $dateOrder
                    : strcasecmp((string) $left['user']->name, (string) $right['user']->name);
            })
            ->values();

        $pendingCount = AttendanceRequest::query()->where('status', 'PENDING')->count();
        $summary = [
            'rows' => $filteredRows->count(),
            'checked_in' => $filteredRows->filter(fn (array $row) => $row['check_in'] !== null)->count(),
            'complete' => $filteredRows->where('status', 'complete')->count(),
            'late' => $filteredRows->where('arrival', 'late')->count(),
            'absent' => $filteredRows->where('status', 'absent')->count(),
        ];

        return view('admin.attendance', [
            'rows' => $this->paginateCollection($filteredRows, $filters['per_page'], 'attendance_page'),
            'summary' => $summary,
            'pendingCount' => $pendingCount,
            'filters' => $filters,
            'offices' => Office::query()->where('active', true)->orderBy('office_name')->get(['id', 'office_name', 'branch_name']),
        ]);
    }

    public function attendanceExport(Request $request): StreamedResponse
    {
        $filters = $this->attendanceReportFilters($request);
        $rows = $this->reports->attendanceReportRows($filters['from'], $filters['to'])
            ->filter(function (array $row) use ($filters): bool {
                $search = mb_strtolower($filters['search']);
                $user = $row['user'];

                return ($search === ''
                    || str_contains(mb_strtolower((string) $user->name), $search)
                    || str_contains(mb_strtolower((string) $user->employee_id), $search)
                    || str_contains(mb_strtolower((string) $user->department), $search))
                    && ($filters['office_id'] === '' || (string) $row['office_id'] === $filters['office_id'])
                    && ($filters['status'] === '' || $this->attendanceStatusMatches($row, $filters['status']));
            })
            ->sortByDesc(fn (array $row) => $row['date']->timestamp)
            ->values();

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'wb');
            fputcsv($handle, ['Tanggal', 'ID pegawai', 'Nama', 'Kantor', 'Unit', 'Status', 'Masuk', 'Pulang', 'Keterlambatan', 'Skor wajah'], ';');

            foreach ($rows as $row) {
                fputcsv($handle, [
                    $row['date']->toDateString(),
                    $row['user']->employee_id,
                    $row['user']->name,
                    $row['office_name'],
                    $row['user']->department ?: '',
                    $row['status'],
                    $row['check_in']?->logged_at?->format('H:i:s') ?: '',
                    $row['check_out']?->logged_at?->format('H:i:s') ?: '',
                    $row['late_minutes'] > 0 ? $row['late_minutes'].' menit' : '',
                    $row['face_score'] !== null ? number_format((float) $row['face_score'], 1, '.', '').'%' : '',
                ], ';');
            }

            fclose($handle);
        }, 'ruang-hadir-laporan-kehadiran-'.$filters['from']->toDateString().'-'.$filters['to']->toDateString().'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function renderDashboard(Request $request, string $activeAdminTab): View
    {
        $date = $this->requestDate($request, 'date') ?? Carbon::now(config('attendance.timezone'))->startOfDay();
        $pendingCount = AttendanceRequest::query()->where('status', 'PENDING')->count();

        $baseData = [
            'date' => $date,
            'pendingCount' => $pendingCount,
            'activeAdminTab' => $activeAdminTab,
        ];

        if ($activeAdminTab === 'summary') {
            return view('admin.dashboard', $baseData + $this->summaryData($date));
        }

        if ($activeAdminTab === 'employees') {
            $allAttendanceRows = $this->reports->attendanceRows($date);
            $approvedLeaveQuery = AttendanceRequest::query()
                ->approvedLeave()
                ->where('attendance_date', $date->toDateString());
            $approvedLeaveEmployeeIds = $approvedLeaveQuery
                ->pluck('employee_id')
                ->map(fn ($id) => (string) $id)
                ->all();
            $employeeSearch = mb_strtolower(trim($request->string('employee_search')->toString()));
            $employeeOfficeValue = trim($request->string('employee_office')->toString());
            $employeeOffice = mb_strtolower($employeeOfficeValue);
            $employeeStatus = $request->string('employee_status')->toString();
            $employeeStatus = in_array($employeeStatus, ['ok', 'late', 'leave', 'none', 'off'], true) ? $employeeStatus : '';
            $employeePerPage = (int) $request->integer('employee_per_page', 25);
            $employeePerPage = in_array($employeePerPage, [25, 50, 100, 200], true) ? $employeePerPage : 25;

            $employeeOfficeOptions = $allAttendanceRows
                ->map(fn (array $row) => trim((string) ($row['office_name'] ?? '')))
                ->filter()
                ->unique()
                ->sort()
                ->values();
            $filteredEmployeeRows = $allAttendanceRows
                ->filter(function (array $row) use ($approvedLeaveEmployeeIds, $employeeOffice, $employeeSearch, $employeeStatus): bool {
                    $user = $row['user'];
                    $employeeId = (string) $user->employee_id;
                    $employeeName = mb_strtolower(trim((string) $user->name));
                    $officeName = mb_strtolower(trim((string) ($row['office_name'] ?? '')));
                    $hasApprovedLeave = in_array($employeeId, $approvedLeaveEmployeeIds, true);
                    $status = $hasApprovedLeave
                        ? 'leave'
                        : ($row['status'] === 'off'
                            ? 'off'
                            : ($row['arrival'] === 'late' ? 'late' : ($row['arrival'] === 'none' ? 'none' : 'ok')));

                    $matchesSearch = $employeeSearch === ''
                        || str_contains($employeeName, $employeeSearch)
                        || str_contains(mb_strtolower($employeeId), $employeeSearch);
                    $matchesOffice = $employeeOffice === '' || str_contains($officeName, $employeeOffice);
                    $matchesStatus = $employeeStatus === '' || $status === $employeeStatus;

                    return $matchesSearch && $matchesOffice && $matchesStatus;
                })
                ->values();

            return view('admin.dashboard', $baseData + [
                'employeeRows' => $this->paginateCollection($filteredEmployeeRows, $employeePerPage, 'employee_page'),
                'employeeTotal' => $filteredEmployeeRows->count(),
                'employeeAllTotal' => $allAttendanceRows->count(),
                'employeeUnitCount' => $allAttendanceRows
                    ->map(fn (array $row) => trim((string) ($row['user']->department ?: 'Lainnya')))
                    ->filter()
                    ->unique()
                    ->count(),
                'approvedLeaveEmployeeIds' => $approvedLeaveEmployeeIds,
                'employeeOfficeOptions' => $employeeOfficeOptions,
                'employeeSearch' => $employeeSearch,
                'employeeOfficeValue' => $employeeOfficeValue,
                'employeeOffice' => $employeeOffice,
                'employeeStatus' => $employeeStatus,
                'employeePerPage' => $employeePerPage,
                'schedule' => $this->attendance->scheduleFor($date),
            ]);
        }

        if ($activeAdminTab === 'approvals') {
            return view('admin.dashboard', $baseData + [
                'requests' => $this->pendingRequests($request),
                'approvalType' => strtoupper($request->string('approval_type')->toString()),
                'approvalCounts' => $this->approvalCounts(),
                'approvalLeaveTypes' => LeaveType::query()
                    ->where('active', true)
                    ->whereNotIn('code', ['SAKIT', 'CUTI', 'DINAS_LUAR'])
                    ->orderBy('name')
                    ->get(['code', 'name']),
            ]);
        }

        $samplingRows = $this->reports->samplingRows()
            ->when($request->filled('sampling_search'), function (Collection $rows) use ($request) {
                $search = mb_strtolower(trim($request->string('sampling_search')->toString()));

                return $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['office_name']), $search));
            })
            ->when($request->filled('sampling_status'), function (Collection $rows) use ($request) {
                return $rows->where('status', $request->string('sampling_status')->toString());
            })
            ->values();

        return view('admin.dashboard', $baseData + [
            'samplingRows' => $this->paginateCollection($samplingRows, 10, 'sampling_page'),
        ]);
    }

    private function summaryData(Carbon $date): array
    {
        try {
            $factSummary = $this->facts->summaryForDate($date);
        } catch (Throwable $error) {
            report($error);
            $factSummary = null;
        }
        if ($factSummary !== null) {
            $schedule = $this->attendance->scheduleFor($date);

            return [
                'summary' => [
                    'activeEmployees' => $factSummary['activeEmployees'],
                    'checkedIn' => $factSummary['checkedIn'],
                    'checkedOut' => $factSummary['checkedOut'],
                ],
                'dashboardStats' => [
                    'present' => $factSummary['checkedIn'],
                    'on_time' => max(0, $factSummary['checkedIn'] - $factSummary['late']),
                    'late' => $factSummary['late'],
                    'leave' => $factSummary['leave'],
                    'absent' => $factSummary['absent'],
                    'average_late_minutes' => $factSummary['averageLateMinutes'],
                    'attendance_rate' => $factSummary['activeEmployees'] > 0
                        ? (int) round(($factSummary['checkedIn'] / $factSummary['activeEmployees']) * 100)
                        : 0,
                ],
                'arrivalBuckets' => $factSummary['arrivalBuckets'],
                'unitRows' => $factSummary['unitRows'],
                'activityRows' => Attendance::query()
                    ->with('office')
                    ->where('attendance_date', $date->toDateString())
                    ->where('action', 'CHECK_IN')
                    ->latest('logged_at')
                    ->limit(6)
                    ->get(),
                'approvalPreview' => AttendanceRequest::query()
                    ->where('status', 'PENDING')
                    ->latest('submitted_at')
                    ->limit(3)
                    ->get(),
                'geofenceEnabled' => $this->attendance->geofenceEnabled(),
                'schedule' => $schedule,
            ];
        }

        $allAttendanceRows = $this->reports->attendanceRows($date);
        $activeEmployees = $allAttendanceRows->count();
        $checkedIn = $allAttendanceRows->filter(fn (array $row) => $row['check_in'] !== null)->count();
        $checkedOut = $allAttendanceRows->filter(fn (array $row) => $row['check_out'] !== null)->count();
        $lateToday = $allAttendanceRows->where('arrival', 'late')->count();
        $onTimeToday = max(0, $checkedIn - $lateToday);
        $approvedLeaveEmployeeIds = AttendanceRequest::query()
            ->approvedLeave()
            ->where('attendance_date', $date->toDateString())
            ->pluck('employee_id')
            ->map(fn ($id) => (string) $id)
            ->all();
        $approvedLeave = count($approvedLeaveEmployeeIds);
        $schedule = $this->attendance->scheduleFor($date);
        $cutoff = $schedule
            ? $date->copy()->setTimeFromTimeString($schedule['start'])
            : null;
        $lateMinutes = $allAttendanceRows
            ->filter(fn (array $row) => $row['arrival'] === 'late' && $row['check_in']?->logged_at)
            ->map(fn (array $row) => $cutoff && $row['check_in']->logged_at->greaterThan($cutoff) ? $cutoff->diffInMinutes($row['check_in']->logged_at) : 0);
        $averageLateMinutes = $lateMinutes->isNotEmpty() ? (int) round($lateMinutes->avg()) : 0;

        $arrivalBuckets = collect();
        if ($schedule) {
            [$arrivalHour, $arrivalMinute] = array_map('intval', explode(':', $schedule['start']));
            $arrivalBuckets = collect(range(0, 13))->map(function (int $offset) use ($date, $allAttendanceRows, $arrivalHour, $arrivalMinute) {
                $minutes = $arrivalHour * 60 + $arrivalMinute + ($offset * 10);
                $start = $date->copy()->setTime(intdiv($minutes, 60), $minutes % 60);
                $end = $start->copy()->addMinutes(10);
                $rows = $allAttendanceRows->filter(function (array $row) use ($start, $end) {
                    $loggedAt = $row['check_in']?->logged_at;

                    return $loggedAt && $loggedAt->gte($start) && $loggedAt->lt($end);
                });

                return [
                    'label' => $start->format('H.i'),
                    'on_time' => $rows->whereIn('arrival', ['on_time', 'correction'])->count(),
                    'late' => $rows->where('arrival', 'late')->count(),
                ];
            })->values();
        }

        $unitRows = $allAttendanceRows
            ->groupBy(fn (array $row) => trim((string) ($row['user']->department ?: 'Lainnya')) ?: 'Lainnya')
            ->map(function (Collection $rows, string $unit) {
                $total = $rows->count();
                $checked = $rows->whereNotNull('check_in')->count();
                $late = $rows->where('arrival', 'late')->count();

                return [
                    'name' => $unit,
                    'employee_count' => $total,
                    'percentage' => $total > 0 ? (int) round(($checked / $total) * 100) : 0,
                    'on_time_percentage' => $total > 0 ? (int) round((max(0, $checked - $late) / $total) * 100) : 0,
                    'late_percentage' => $total > 0 ? (int) round(($late / $total) * 100) : 0,
                ];
            })
            ->sortByDesc('employee_count')
            ->take(6)
            ->values();

        return [
            'summary' => compact('activeEmployees', 'checkedIn', 'checkedOut'),
            'dashboardStats' => [
                'present' => $checkedIn,
                'on_time' => $onTimeToday,
                'late' => $lateToday,
                'leave' => $approvedLeave,
                'absent' => $allAttendanceRows
                    ->filter(fn (array $row) => $row['status'] === 'absent' && ! in_array((string) $row['user']->employee_id, $approvedLeaveEmployeeIds, true))
                    ->count(),
                'average_late_minutes' => $averageLateMinutes,
                'attendance_rate' => $activeEmployees > 0 ? (int) round(($checkedIn / $activeEmployees) * 100) : 0,
            ],
            'arrivalBuckets' => $arrivalBuckets,
            'unitRows' => $unitRows,
            'activityRows' => Attendance::query()
                ->with('office')
                ->where('attendance_date', $date->toDateString())
                ->where('action', 'CHECK_IN')
                ->latest('logged_at')
                ->limit(6)
                ->get(),
            'approvalPreview' => AttendanceRequest::query()
                ->where('status', 'PENDING')
                ->latest('submitted_at')
                ->limit(3)
                ->get(),
            'geofenceEnabled' => $this->attendance->geofenceEnabled(),
            'schedule' => $schedule,
        ];
    }

    private function pendingRequests(Request $request): LengthAwarePaginator
    {
        $search = trim($request->string('search')->toString());
        $requestType = strtoupper($request->string('approval_type')->toString() ?: $request->string('type')->toString());
        $attendanceDate = $this->requestDate($request, 'attendance_date');
        $submittedDate = $this->requestDate($request, 'submitted_date');

        $filterableTypes = array_values(array_unique(array_merge(
            ['ATTENDANCE_ERROR', 'OVERNIGHT', 'SAKIT', 'CUTI', 'DINAS_LUAR'],
            AttendanceRequest::leaveRequestTypes(),
        )));

        return AttendanceRequest::query()
            ->where('status', 'PENDING')
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $q->where('employee_name', 'like', '%'.$search.'%')
                    ->orWhere('employee_id', 'like', '%'.$search.'%')
                    ->orWhere('reason', 'like', '%'.$search.'%');
            }))
            ->when($attendanceDate !== null, fn ($query) => $query->where('attendance_date', $attendanceDate->toDateString()))
            ->when($submittedDate !== null, fn ($query) => $query->whereDate('submitted_at', $submittedDate->toDateString()))
            ->when(in_array($requestType, $filterableTypes, true), fn ($query) => $query->where('request_type', $requestType))
            ->latest('submitted_at')
            ->paginate(10)
            ->withQueryString();
    }

    private function attendanceReportFilters(Request $request): array
    {
        $today = Carbon::now(config('attendance.timezone'))->startOfDay();
        $from = $this->requestDate($request, 'from') ?? $today->copy()->subDays(6);
        $to = $this->requestDate($request, 'to') ?? $today->copy();
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) > 30) {
            $from = $to->copy()->subDays(30);
        }

        $perPage = (int) $request->integer('per_page', 25);

        return [
            'from' => $from->startOfDay(),
            'to' => $to->startOfDay(),
            'search' => trim($request->string('search')->toString()),
            'office_id' => trim($request->string('office_id')->toString()),
            'status' => in_array($request->string('status')->toString(), ['present', 'complete', 'late', 'leave', 'absent', 'off'], true)
                ? $request->string('status')->toString()
                : '',
            'per_page' => in_array($perPage, [25, 50, 100, 200], true) ? $perPage : 25,
        ];
    }

    private function requestDate(Request $request, string $key): ?Carbon
    {
        $value = trim($request->string($key)->toString());
        if ($value === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, $value, config('attendance.timezone'));
                if ($date instanceof Carbon && $date->format($format) === $value) {
                    return $date->startOfDay();
                }
            } catch (Throwable) {
                // Invalid filter values should fall back to the default date, not throw a 500.
            }
        }

        return null;
    }

    private function attendanceStatusMatches(array $row, string $status): bool
    {
        return match ($status) {
            'present' => in_array($row['status'], ['present', 'complete'], true),
            'complete' => $row['status'] === 'complete',
            'late' => $row['arrival'] === 'late',
            'leave' => $row['status'] === 'leave',
            'absent' => $row['status'] === 'absent',
            'off' => $row['status'] === 'off',
            default => true,
        };
    }

    private function approvalCounts(): array
    {
        $counts = AttendanceRequest::query()
            ->where('status', 'PENDING')
            ->select('request_type')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('request_type')
            ->pluck('total', 'request_type')
            ->map(fn ($count) => (int) $count);

        return [
            'all' => $counts->sum(),
        ] + $counts->all();
    }

    public function toggleGeofence(Request $request): RedirectResponse
    {
        $this->attendance->setGeofenceEnabled($request->boolean('enabled'));

        return back()->with('success', $request->boolean('enabled') ? 'Radius diaktifkan.' : 'Radius dinonaktifkan. Lokasi tetap direkam.');
    }

    public function export(Request $request): StreamedResponse
    {
        $date = $this->requestDate($request, 'date') ?? Carbon::now(config('attendance.timezone'))->startOfDay();
        $rows = $this->reports->attendanceRows($date);

        return response()->streamDownload(function () use ($rows, $date): void {
            $handle = fopen('php://output', 'wb');
            fputcsv($handle, ['Tanggal', 'ID pegawai', 'Nama', 'Kantor', 'Departemen', 'Status', 'Kedatangan', 'Masuk', 'Pulang'], ';');

            foreach ($rows as $row) {
                $user = $row['user'];
                fputcsv($handle, [
                    $date->toDateString(),
                    $user->employee_id,
                    $user->name,
                    $row['office_name'],
                    $user->department ?: '',
                    $row['status'],
                    $row['arrival'],
                    $row['check_in']?->logged_at?->format('H:i:s') ?: '',
                    $row['check_out']?->logged_at?->format('H:i:s') ?: '',
                ], ';');
            }

            fclose($handle);
        }, 'ruang-hadir-'.$date->toDateString().'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function paginateCollection(Collection $items, int $perPage, string $pageName): LengthAwarePaginator
    {
        $page = LengthAwarePaginator::resolveCurrentPage($pageName);

        return (new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'pageName' => $pageName,
            ],
        ))->withQueryString();
    }
}
