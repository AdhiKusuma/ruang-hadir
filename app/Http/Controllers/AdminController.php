<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Holiday;
use App\Models\LeaveType;
use App\Models\Notification;
use App\Models\Office;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AdminReportService;
use App\Services\AdminScopeService;
use App\Services\AttendanceFactService;
use App\Services\AttendanceService;
use App\Services\OfficeResolver;
use App\Services\OfficeDirectory;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AdminController extends Controller
{
    private ?\App\Services\AttendanceReportOfficeFilter $attendanceOfficeFilter = null;
    private array $approvalOfficeEmployeeIds = [];

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AdminReportService $reports,
        private readonly AttendanceFactService $facts,
        private readonly AdminScopeService $adminScope,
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

        $employeeQuery = User::query()
            ->with([
                'assignedOffice:id,office_name,branch_name',
                'allowedOffices:id,office_name,branch_name',
            ])
            ->select(['id', 'employee_id', 'name', 'department', 'branch', 'office_id'])
            ->where('role', 'employee')
            ->where('active', true);
        $this->adminScope->scopeEmployeeQuery($employeeQuery, $request->user());
        $employees = $employeeQuery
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
                ->when($request->user()->isScopedAdmin(), fn ($query) => $query->whereIn('id', $this->adminScope->officeIds($request->user())->all()))
                ->orderBy('office_name')
                ->get(['id', 'office_code', 'office_name', 'branch_name']),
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
        $this->authorizeManagedUser($request, $user);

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
            'primary_office_id' => ['nullable', 'integer', 'exists:offices,id'],
            'office_ids' => ['nullable', 'array'],
            'office_ids.*' => ['integer', 'distinct', 'exists:offices,id'],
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

        $this->authorizeManagedUser($request, $user);

        $submittedOfficeIds = collect($validated['office_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values();
        if ($submittedOfficeIds->isEmpty() && ! empty($validated['office_id'])) {
            $submittedOfficeIds = collect([(int) $validated['office_id']]);
        }

        if ($request->user()->isScopedAdmin()
            && $submittedOfficeIds->diff($this->adminScope->officeIds($request->user()))->isNotEmpty()) {
            return back()->withErrors(['office_ids' => 'Lokasi tujuan berada di luar cakupan admin Anda.']);
        }

        $offices = Office::query()
            ->where('active', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereIn('id', $submittedOfficeIds)
            ->get(['id', 'office_name', 'branch_name']);

        if ($submittedOfficeIds->isNotEmpty() && $offices->count() !== $submittedOfficeIds->unique()->count()) {
            return back()->withErrors(['office_ids' => 'Satu atau beberapa lokasi absensi tidak aktif atau tidak ditemukan.']);
        }

        $primaryOfficeId = (int) ($validated['primary_office_id'] ?? 0);
        if ($primaryOfficeId && ! $submittedOfficeIds->contains($primaryOfficeId)) {
            return back()->withErrors(['primary_office_id' => 'Kantor utama harus termasuk lokasi absensi yang dipilih.']);
        }
        $primaryOffice = $offices->firstWhere('id', $primaryOfficeId);
        if (! $primaryOffice && $offices->isNotEmpty()) {
            $primaryOffice = $offices->firstWhere('id', $user->office_id);
        }
        if (! $primaryOffice && $offices->count() === 1) {
            $primaryOffice = $offices->first();
        }
        if (! $primaryOffice && $offices->count() > 1) {
            return back()->withErrors(['primary_office_id' => 'Pilih satu kantor utama dari lokasi yang diizinkan.']);
        }
        DB::transaction(function () use ($user, $offices, $validated, $primaryOffice): void {
            $user->forceFill([
                'office_id' => $primaryOffice?->id,
                'department' => array_key_exists('department', $validated) && trim((string) $validated['department']) !== ''
                    ? trim((string) $validated['department'])
                    : $user->department,
                'branch' => $primaryOffice?->branch_name ?: ($primaryOffice?->office_name ?: $user->branch),
            ])->save();
            $user->allowedOffices()->sync($offices->mapWithKeys(
                fn ($office) => [$office->id => ['simpeg_managed' => false]],
            )->all());
        });

        $refreshDate = Carbon::parse($validated['date'] ?? now(), config('attendance.timezone'));
        $this->facts->refreshEmployeeDateSafely($employeeId, $refreshDate);
        logger()->info('Admin changed employee office assignment', [
            'admin_id' => $request->user()?->id,
            'employee_id' => $employeeId,
            'office_ids' => $offices->pluck('id')->values()->all(),
            'office_names' => $offices->pluck('office_name')->values()->all(),
        ]);

        $message = $offices->isNotEmpty()
            ? "Penempatan {$user->name} diperbarui ke {$offices->count()} lokasi absensi."
            : "Penempatan khusus {$user->name} dihapus. Sistem kembali mengikuti cabang pegawai.";

        if ($request->routeIs('admin.employees.assign-office')) {
            return back()->with('success', $message);
        }

        return redirect()
            ->route('admin.assignments')
            ->with('success', $message);
    }

    public function approvals(Request $request): View
    {
        return $this->renderDashboard($request, 'approvals');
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
        $face = $request->string('face')->toString();
        $face = in_array($face, ['all', 'registered', 'unregistered'], true) ? $face : 'all';
        $userQuery = User::query()
            ->when($role !== 'all', fn ($query) => $query->where('role', $role))
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')->orWhere('employee_id', 'like', '%'.$search.'%');
            }));
        if ($role !== 'admin') {
            $this->adminScope->scopeEmployeeQuery($userQuery, $request->user());
        }
        $faceQuery = clone $userQuery;
        if ($role === 'all') {
            $faceQuery->where('role', 'employee');
        }
        $faceCounts = [
            'registered' => (clone $faceQuery)->whereHas('faceProfile')->count(),
            'unregistered' => (clone $faceQuery)->whereDoesntHave('faceProfile')->count(),
        ];
        $users = (clone $userQuery)
            ->with([
                'faceProfile:id,user_id,enrolled_at,last_verified_at,verification_count,last_match_score',
                'adminOffices:id,office_name,office_code,office_type',
            ])
            ->when($face === 'registered', fn ($query) => $query->whereHas('faceProfile'))
            ->when($face === 'unregistered', fn ($query) => $query->whereDoesntHave('faceProfile'))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return view('admin.management', [
            'module' => 'users',
            'users' => $users,
            'search' => $search,
            'role' => $role,
            'face' => $face,
            'faceCounts' => $faceCounts,
            'adminScopeOffices' => app(\App\Services\OfficeDirectory::class)->offices()
                ->filter(fn (Office $office) => $office->active)
                ->sortBy('office_name')
                ->values(),
        ]);
    }

    public function storeUser(Request $request): RedirectResponse
    {
        $request->mergeIfMissing(['role' => 'admin']);
        $request->merge(['employee_id' => strtoupper(trim($request->string('employee_id')->toString()))]);
        $validated = $request->validate([
            'employee_id' => ['required', 'string', 'max:80', 'unique:users,employee_id'],
            'role' => ['required', Rule::in(['employee', 'admin'])],
            'name' => ['required', 'string', 'max:255'],
            'pin' => ['required', 'string', 'min:4', 'max:128', 'confirmed'],
            'admin_scope' => ['nullable', Rule::in(['ALL', 'ASSIGNED'])],
            'admin_office_ids' => ['required_if:admin_scope,ASSIGNED', 'array', 'min:1'],
            'admin_office_ids.*' => ['integer', 'distinct', 'exists:offices,id'],
        ]);
        $user = User::create([
            'employee_id' => strtoupper(trim($validated['employee_id'])),
            'name' => trim($validated['name']),
            'role' => $validated['role'],
            'password' => Hash::make($validated['pin']),
            'active' => true,
            'admin_scope' => $validated['role'] === 'admin' ? (($validated['admin_scope'] ?? null) ?: 'ALL') : 'ALL',
        ]);
        $this->syncAdminScope($user, $validated);

        return back()->with('success', 'Akun '.($validated['role'] === 'admin' ? 'admin' : 'pegawai').' berhasil ditambahkan.');
    }

    public function toggleUser(Request $request, User $user): RedirectResponse
    {
        abort_unless(in_array($user->role, ['admin', 'employee'], true), 404);
        $this->authorizeManagedUser($request, $user);
        if ($user->is($request->user())) {
            return back()->withErrors(['user' => 'Akun yang sedang digunakan tidak dapat dinonaktifkan.']);
        }
        $user->forceFill(['active' => ! $user->active])->save();
        if ($user->isEmployee()) {
            $this->facts->refreshEmployeeDateSafely($user->employee_id, Carbon::now(config('attendance.timezone')));
        }

        $label = $user->isAdmin() ? 'admin' : 'pegawai';

        return back()->with('success', $user->active ? "Akun {$label} diaktifkan." : "Akun {$label} dinonaktifkan.");
    }

    public function updateUser(Request $request, User $user): RedirectResponse
    {
        abort_unless(in_array($user->role, ['admin', 'employee'], true), 404);
        $this->authorizeManagedUser($request, $user);
        $request->merge(['employee_id' => strtoupper(trim($request->string('employee_id')->toString()))]);
        $validated = $request->validate([
            'employee_id' => ['required', 'string', 'max:80', Rule::unique('users', 'employee_id')->ignore($user->id)],
            'name' => ['required', 'string', 'max:255'],
            'admin_scope' => ['nullable', Rule::in(['ALL', 'ASSIGNED'])],
            'admin_office_ids' => ['required_if:admin_scope,ASSIGNED', 'array', 'min:1'],
            'admin_office_ids.*' => ['integer', 'distinct', 'exists:offices,id'],
        ]);
        $user->forceFill([
            'employee_id' => strtoupper(trim($validated['employee_id'])),
            'name' => trim($validated['name']),
        ])->save();
        $this->syncAdminScope($user, $validated);

        $label = $user->isAdmin() ? 'admin' : 'pegawai';

        return back()->with('success', "Data akun {$label} berhasil diperbarui.");
    }

    public function deleteFace(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->role === 'employee', 404);
        $this->authorizeManagedUser($request, $user);
        $request->validate(['confirm_delete_face' => ['required', 'accepted']]);
        $profile = $user->faceProfile;
        if (! $profile) {
            return back()->with('success', 'Data wajah pegawai sudah tidak terdaftar.');
        }
        $photoPath = $profile->reference_photo_path;
        $profile->delete();
        if (is_string($photoPath) && $photoPath !== '') {
            Storage::disk('local')->delete($photoPath);
        }

        return back()->with('success', "Data wajah {$user->name} dihapus. Pegawai perlu mendaftarkan wajah kembali.");
    }

    public function deleteUser(Request $request, User $user): RedirectResponse
    {
        abort_unless(in_array($user->role, ['admin', 'employee'], true), 404);
        $this->authorizeManagedUser($request, $user);
        if ($user->is($request->user())) {
            return back()->withErrors(['user' => 'Akun yang sedang digunakan tidak dapat dihapus.']);
        }
        if ($user->isAdmin() && User::query()->where('role', 'admin')->count() <= 1) {
            return back()->withErrors(['user' => 'Minimal satu akun admin harus tetap tersedia.']);
        }

        $facePhotoPath = $user->faceProfile()->value('reference_photo_path');
        $user->delete();
        if (is_string($facePhotoPath) && $facePhotoPath !== '') {
            Storage::disk('local')->delete($facePhotoPath);
        }

        return back()->with('success', 'Akun '.($user->isAdmin() ? 'admin' : 'pegawai').' berhasil dihapus.');
    }

    public function resetUserPassword(Request $request, User $user): RedirectResponse
    {
        abort_unless(in_array($user->role, ['admin', 'employee'], true), 404);
        $this->authorizeManagedUser($request, $user);
        $validated = $request->validate(['pin' => ['required', 'string', 'min:4', 'max:128', 'confirmed']]);
        $user->forceFill(['password' => Hash::make($validated['pin'])])->save();

        return back()->with(
            'success',
            "PIN diperbarui untuk {$user->name} ({$user->employee_id}).",
        );
    }

    public function settings(): View
    {
        $applicationSettings = [
            'login_confirmation_enabled' => Setting::get('login_confirmation_enabled', 'true') !== 'false',
            'token_days' => (int) (Setting::get('token_days') ?: 60),
            'support_contacts' => $this->jsonSetting('support_contacts', []),
        ];

        return view('admin.management', [
            'module' => 'settings',
            'settings' => [
                'attendance_confirmation_enabled' => Setting::get('attendance_confirmation_enabled', 'true') !== 'false',
                'geofence_enabled' => $this->attendance->geofenceEnabled(),
                'face_recognition_enabled' => Setting::get('face_recognition_enabled', 'true') !== 'false',
                'face_match_threshold' => (float) (Setting::get('face_match_threshold') ?: config('attendance.face_match_threshold')),
            ],
            'applicationSettings' => $applicationSettings,
        ]);
    }

    private function syncAdminScope(User $user, array $validated): void
    {
        if (! $user->isAdmin()) {
            $user->adminOffices()->detach();

            return;
        }

        if (! array_key_exists('admin_scope', $validated)) {
            return;
        }

        $scope = strtoupper((string) ($validated['admin_scope'] ?? 'ALL'));
        $user->forceFill(['admin_scope' => $scope === 'ASSIGNED' ? 'ASSIGNED' : 'ALL'])->save();
        $user->adminOffices()->sync($scope === 'ASSIGNED' ? collect($validated['admin_office_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all() : []);
    }

    private function authorizeManagedUser(Request $request, User $user): void
    {
        $admin = $request->user();
        if ($user->isAdmin() && ! $admin->hasGlobalAdminAccess()) {
            abort(403, 'Admin terbatas tidak dapat mengelola akun admin.');
        }
        if ($user->isEmployee() && ! $this->adminScope->allowsEmployee($admin, $user)) {
            abort(403, 'Pegawai berada di luar cakupan admin Anda.');
        }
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
            'face_recognition_enabled' => ['nullable', 'boolean'],
            'face_match_threshold' => ['required', 'numeric', 'min:50', 'max:100'],
            'token_days' => ['required', 'integer', 'between:1,3650'],
            'login_confirmation_enabled' => ['nullable', 'boolean'],
            'attendance_confirmation_enabled' => ['nullable', 'boolean'],
            'support_contacts' => ['nullable', 'array', 'list', 'max:10'],
            'support_contacts.*' => ['required', 'array:name,phone'],
            'support_contacts.*.name' => ['required', 'string', 'max:80'],
            'support_contacts.*.phone' => ['required', 'string', 'regex:/^[1-9][0-9]{7,14}$/D', 'distinct'],
        ], [
            'support_contacts.*.name.required' => 'Isi nama layanan WhatsApp.',
            'support_contacts.*.phone.regex' => 'Masukkan nomor WhatsApp yang valid, misalnya 0812… atau +62812…',
            'support_contacts.*.phone.distinct' => 'Nomor WhatsApp sudah digunakan di daftar ini.',
        ]);
        DB::transaction(function () use ($request, $validated): void {
            if ($request->has('attendance_confirmation_enabled')) {
                Setting::updateOrCreate(['key' => 'attendance_confirmation_enabled'], ['value' => $request->boolean('attendance_confirmation_enabled') ? 'true' : 'false']);
            }
            if ($request->has('login_confirmation_enabled')) {
                Setting::updateOrCreate(['key' => 'login_confirmation_enabled'], ['value' => $request->boolean('login_confirmation_enabled') ? 'true' : 'false']);
            }
            Setting::updateOrCreate(['key' => 'geofence_enabled'], ['value' => $request->boolean('geofence_enabled') ? 'true' : 'false']);
            Setting::updateOrCreate(['key' => 'face_recognition_enabled'], ['value' => $request->boolean('face_recognition_enabled') ? 'true' : 'false']);
            Setting::updateOrCreate(['key' => 'face_match_threshold'], ['value' => (string) $validated['face_match_threshold']]);
            Setting::updateOrCreate(['key' => 'token_days'], ['value' => (string) $validated['token_days']]);
            Setting::updateOrCreate(['key' => 'support_contacts'], ['value' => json_encode($validated['support_contacts'] ?? [], JSON_THROW_ON_ERROR)]);
        });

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

    public function storeSchedule(Request $request): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'weekday' => ['required', 'integer', 'between:1,7'],
            'label' => ['required', 'string', 'max:30'],
            'clock_in' => ['nullable', 'date_format:H:i'],
            'clock_out' => ['nullable', 'date_format:H:i'],
            'active' => ['nullable', 'boolean'],
        ]);
        if ($request->boolean('active') && (! $validated['clock_in'] || ! $validated['clock_out'])) {
            if ($request->expectsJson()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['clock_in' => 'Jam masuk dan jam pulang wajib diisi jika jadwal aktif.']);
            }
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
            $this->facts->refreshDate(Carbon::now(config('attendance.timezone')), true);
        } catch (Throwable $error) {
            report($error);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Tersimpan']);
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
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:leave_types,name'],
            'annual_days' => ['nullable', 'integer', 'min:0', 'max:366'],
        ]);
        LeaveType::create(['code' => 'CT_'.strtoupper((string) Str::ulid()), 'name' => trim($validated['name']), 'annual_days' => $validated['annual_days'] ?? null, 'active' => true]);
        Cache::forget('leave_types:active');

        return back()->with('success', 'Jenis cuti berhasil ditambahkan.');
    }

    public function updateLeaveType(Request $request, LeaveType $leaveType): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:leave_types,name,'.$leaveType->id],
            'annual_days' => ['nullable', 'integer', 'min:0', 'max:366'],
            'active' => ['nullable', 'boolean'],
        ]);
        $leaveType->update(['name' => trim($validated['name']), 'annual_days' => $validated['annual_days'] ?? null]);
        Cache::forget('leave_types:active');

        return back()->with('success', 'Jenis cuti berhasil diperbarui.');
    }

    public function toggleLeaveType(Request $request, LeaveType $leaveType): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate(['active' => ['required', 'boolean']]);
        $leaveType->update(['active' => $validated['active']]);
        Cache::forget('leave_types:active');

        return response()->json(['active' => $leaveType->active, 'message' => 'Status jenis cuti tersimpan.']);
    }

    public function deleteLeaveType(LeaveType $leaveType): RedirectResponse
    {
        if (AttendanceRequest::query()->where('request_type', $leaveType->code)->exists()) {
            return back()->withErrors(['leave_type' => 'Jenis cuti sudah digunakan dalam pengajuan. Nonaktifkan agar riwayat tetap tersimpan.']);
        }
        $leaveType->delete();
        Cache::forget('leave_types:active');

        return back()->with('success', 'Jenis cuti berhasil dihapus.');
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
            $employeeQuery = User::query()
                ->where('role', 'employee')
                ->where('active', true);

            if ($announcement->office_id !== null) {
                $employeeQuery->where('office_id', $announcement->office_id);
            }

            $title = $announcement->title;
            $body = Str::limit(strip_tags($announcement->body), 200);

            $employeeQuery->select(['id'])->chunkById(200, function ($employees) use ($announcement, $title, $body) {
                foreach ($employees as $employee) {
                    Notification::deliver(
                        userId: $employee->id,
                        kind: 'announcement',
                        sourceId: $announcement->id,
                        title: $title,
                        body: $body,
                    );
                }
            });
        } catch (Throwable) {
            // Non-critical — never fail the publish because of a notif error.
        }

        return back()->with('success', 'Pengumuman berhasil diterbitkan.');
    }

    public function updateAnnouncement(Request $request, Announcement $announcement): RedirectResponse
    {
        abort_unless($announcement->active, 404);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
            'office_id' => ['nullable', 'integer', 'exists:offices,id'],
        ]);
        DB::transaction(function () use ($announcement, $validated): void {
            $announcement->update([
                'title' => trim($validated['title']), 'body' => trim($validated['body']),
                'office_id' => $validated['office_id'] ?? null,
            ]);
            $recipients = User::query()->where('role', 'employee')->where('active', true)
                ->when($announcement->office_id !== null, fn ($query) => $query->where('office_id', $announcement->office_id));
            Notification::where('kind', 'announcement')->where('source_id', $announcement->id)
                ->whereNotIn('user_id', (clone $recipients)->select('id'))->delete();
            $recipients->select('id')->chunkById(200, function ($employees) use ($announcement): void {
                foreach ($employees as $employee) {
                    Notification::deliver($employee->id, 'announcement', $announcement->id,
                        $announcement->title, Str::limit(strip_tags($announcement->body), 200));
                }
            });
        });

        return back()->with('success', 'Pengumuman diperbarui dan notifikasi pegawai disesuaikan.');
    }

    public function deleteAnnouncement(Announcement $announcement): RedirectResponse
    {
        $announcement->update(['active' => false]);
        Notification::query()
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
        $requestsQuery = AttendanceRequest::query()
            ->whereIn('request_type', $requestTypeAliases)
            ->when($request->filled('status'), fn ($query) => $query->where('status', strtoupper($request->string('status')->toString())))
            ->latest('submitted_at');
        $requests = $this->adminScope->scopeRequestQuery($requestsQuery, $request->user())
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
        $limit = (string) config('attendance.report_memory_limit', '512M');
        $currentLimit = ini_parse_quantity(ini_get('memory_limit'));
        if ($currentLimit > 0 && $currentLimit < ini_parse_quantity($limit)) {
            ini_set('memory_limit', $limit);
        }
        $reportView = $request->string('report_view')->toString() === 'talenta' ? 'talenta' : 'daily';
        $filters = $this->attendanceReportFilters($request);
        $rows = $this->adminScope->filterRows(
            $this->reports->attendanceReportRows($filters['from'], $filters['to']),
            $request->user(),
        );
        $search = mb_strtolower($filters['search']);

        $selectedOffice = $filters['office_id'] !== '' ? Office::find($filters['office_id']) : null;
        $selectedBranch = $filters['branch_office_id'] !== '' ? Office::find($filters['branch_office_id']) : null;

        $filteredRows = $rows
            ->filter(function (array $row) use ($filters, $search, $selectedOffice, $selectedBranch, $reportView): bool {
                $user = $row['user'];
                $matchesSearch = $search === ''
                    || str_contains(mb_strtolower((string) $user->name), $search)
                    || str_contains(mb_strtolower((string) $user->employee_id), $search)
                    || str_contains(mb_strtolower((string) $user->department), $search);
                $matchesOffice = $filters['office_id'] === '' || $this->attendanceOfficeMatches($row, $selectedOffice);
                $matchesBranch = $filters['branch_office_id'] === '' || $this->attendanceOfficeMatches($row, $selectedBranch);
                $matchesType = $filters['office_type'] === '' || $this->attendanceOfficeTypeMatches($row, $filters['office_type']);
                $matchesStatus = $reportView === 'talenta' || $filters['status'] === '' || $this->attendanceStatusMatches($row, $filters['status']);

                return $matchesSearch && $matchesOffice && $matchesBranch && $matchesType && $matchesStatus;
            })
            ->sort(function (array $left, array $right): int {
                $dateOrder = $right['date']->timestamp <=> $left['date']->timestamp;

                return $dateOrder !== 0
                    ? $dateOrder
                    : strcasecmp((string) $left['user']->name, (string) $right['user']->name);
            })
            ->values();

        $pendingCount = $this->adminScope
            ->scopeRequestQuery(AttendanceRequest::query()->where('status', 'PENDING'), $request->user())
            ->count();
        $summary = [
            'rows' => $filteredRows->count(),
            'checked_in' => $filteredRows->filter(fn (array $row) => $this->attendanceStatusMatches($row, 'present'))->count(),
            'complete' => $filteredRows->filter(fn (array $row) => $this->attendanceStatusMatches($row, 'complete'))->count(),
            'late' => $filteredRows->filter(fn (array $row) => $this->attendanceStatusMatches($row, 'late'))->count(),
            'absent' => $filteredRows->filter(fn (array $row) => $this->attendanceStatusMatches($row, 'absent'))->count(),
        ];

        $officeGroups = app(OfficeDirectory::class)->reportGroups();
        if ($request->user()->isScopedAdmin()) {
            $allowedOfficeIds = $this->adminScope->officeIds($request->user());
            $officeGroups = $officeGroups->map(function (array $group) use ($allowedOfficeIds): array {
                $group['offices'] = $group['offices']->whereIn('id', $allowedOfficeIds)->values();

                return $group;
            })->filter(fn (array $group) => $group['offices']->isNotEmpty())->values();
        }

        $talentaReport = $reportView === 'talenta' ? app(\App\Services\TalentaAttendanceReport::class)->build($filteredRows, $filters) : null;
        return view('admin.attendance', [
            'rows' => $this->paginateCollection($filteredRows, $filters['per_page'], 'attendance_page'),
            'reportView' => $reportView,
            'talentaReport' => $talentaReport,
            'talentaEmployees' => $talentaReport ? $this->paginateCollection($talentaReport['employees'], $filters['per_page'], 'talenta_page') : null,
            'summary' => $summary,
            'pendingCount' => $pendingCount,
            'filters' => $filters,
            'officeGroups' => $officeGroups,
            'scopedReport' => $request->user()->isScopedAdmin(),
            'officeTypeOptions' => collect(['Kantor pusat', 'Kantor wilayah', 'Kantor cabang', 'Kantor kas'])
                ->filter(fn (string $type) => $officeGroups->contains(fn (array $group) => $group['offices']->contains(fn (Office $office) => mb_strtolower((string) $office->office_type) === mb_strtolower($type))))
                ->values(),
            'branchOffices' => $officeGroups->filter(fn (array $group) => $group['branch_id'] !== '')
                ->map(fn (array $group) => $group['offices']->first(fn (Office $office) => mb_strtolower((string) $office->office_type) === 'kantor cabang'))
                ->filter()->values(),
        ]);
    }

    public function attendanceExport(Request $request): StreamedResponse
    {
        $limit = (string) config('attendance.export_memory_limit', '256M');
        $currentLimit = ini_parse_quantity(ini_get('memory_limit'));
        if ($currentLimit > 0 && $currentLimit < ini_parse_quantity($limit)) {
            ini_set('memory_limit', $limit);
        }
        set_time_limit((int) config('attendance.export_timeout', 180));
        $isTalenta = $request->string('format')->toString() === 'talenta';
        $filters = $this->attendanceReportFilters($request);
        $selectedOffice = $filters['office_id'] !== '' ? Office::find($filters['office_id']) : null;
        $selectedBranch = $filters['branch_office_id'] !== '' ? Office::find($filters['branch_office_id']) : null;
        $rows = $this->adminScope->filterRows(
            $this->reports->attendanceReportRows($filters['from'], $filters['to']),
            $request->user(),
        )
            ->filter(function (array $row) use ($filters, $selectedOffice, $selectedBranch, $isTalenta): bool {
                $search = mb_strtolower($filters['search']);
                $user = $row['user'];

                return ($search === ''
                    || str_contains(mb_strtolower((string) $user->name), $search)
                    || str_contains(mb_strtolower((string) $user->employee_id), $search)
                    || str_contains(mb_strtolower((string) $user->department), $search))
                    && ($filters['office_id'] === '' || $this->attendanceOfficeMatches($row, $selectedOffice))
                    && ($filters['branch_office_id'] === '' || $this->attendanceOfficeMatches($row, $selectedBranch))
                    && ($filters['office_type'] === '' || $this->attendanceOfficeTypeMatches($row, $filters['office_type']))
                    && ($isTalenta || $filters['status'] === '' || $this->attendanceStatusMatches($row, $filters['status']));
            });

        // Default exports focus on working/attendance rows. A deliberate
        // status=off filter can still export Sundays and configured holidays.
        if (! $isTalenta && $filters['status'] === '') {
            $rows = $rows->reject(fn (array $row): bool => $row['status'] === 'off');
        }

        $rows = $rows
            ->sortByDesc(fn (array $row) => $row['date']->timestamp)
            ->values();

        $talentaReport = $isTalenta ? app(\App\Services\TalentaAttendanceReport::class)->build($rows, $filters) : null;
        if ($isTalenta) {
            // Release daily models before building the wide workbook.
            $rows = collect();
        }

        return response()->streamDownload(function () use ($rows, $filters, $isTalenta, $talentaReport): void {
            $book = null;
            try {
                $book = $isTalenta
                    ? app(\App\Services\TalentaAttendanceExport::class)->build($talentaReport, $filters)
                    : app(\App\Services\AttendanceExportService::class)->build($rows, $filters);
                $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book);
                $writer->setPreCalculateFormulas(false);
                $writer->save('php://output');
            } finally {
                $book?->disconnectWorksheets();
            }
        }, ($isTalenta ? 'ruang-hadir-rekap-breakdown-' : 'ruang-hadir-laporan-kehadiran-').$filters['from']->toDateString().'-'.$filters['to']->toDateString().'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function renderDashboard(Request $request, string $activeAdminTab): View
    {
        $date = $this->requestDate($request, 'date') ?? Carbon::now(config('attendance.timezone'))->startOfDay();
        $pendingCount = $this->adminScope
            ->scopeRequestQuery(AttendanceRequest::query()->where('status', 'PENDING'), $request->user())
            ->count();

        $baseData = [
            'date' => $date,
            'pendingCount' => $pendingCount,
            'activeAdminTab' => $activeAdminTab,
        ];

        if ($activeAdminTab === 'summary') {
            return view('admin.dashboard', $baseData + $this->summaryData($date, $request->user()));
        }

        if ($activeAdminTab === 'employees') {
            $allAttendanceRows = $this->adminScope->filterRows(
                $this->reports->attendanceRows($date, true),
                $request->user(),
            );
            $directoryFilters = [
                'branch' => trim($request->string('branch')->toString()),
                'department' => trim($request->string('department')->toString()),
                'office_id' => trim($request->string('office_id')->toString()),
                'location_id' => trim($request->string('location_id')->toString()),
                'active' => in_array($request->input('active', '1'), ['all', '0', '1'], true) ? $request->input('active', '1') : '1',
                'face' => in_array($request->input('face'), ['registered', 'unregistered'], true) ? $request->input('face') : '',
            ];
            $assignmentOffices = Office::query()->where('active', true)
                ->whereNotNull('latitude')->whereNotNull('longitude')->orderBy('office_name')->get();
            $directoryOffices = Office::query()->orderBy('office_name')->get(['id', 'office_code', 'branch_code', 'office_type', 'office_name', 'branch_name', 'active']);
            if ($request->user()->isScopedAdmin()) {
                $allowedOfficeIds = $this->adminScope->officeIds($request->user());
                $directoryOffices = app(OfficeDirectory::class)->offices()
                    ->filter(fn (Office $office) => $office->active && $allowedOfficeIds->contains($office->id))->values();
                $assignmentOffices = $assignmentOffices->whereIn('id', $allowedOfficeIds)->values();
            }
            $directoryOfficeGroups = app(OfficeDirectory::class)->reportGroups()
                ->map(function (array $group) use ($directoryOffices): array {
                    $group['offices'] = $group['offices']->whereIn('id', $directoryOffices->pluck('id'))->values();

                    return $group;
                })->filter(fn (array $group) => $group['offices']->isNotEmpty())->values();
            $selectedDirectoryOffice = $directoryOffices->firstWhere('id', $directoryFilters['office_id']);
            $selectedDirectoryBranch = $directoryOffices->first(fn (Office $office) =>
                mb_strtolower((string) $office->office_type) === 'kantor cabang'
                && OfficeResolver::normalize($office->office_name) === OfficeResolver::normalize($directoryFilters['branch'])
            );
            $resolvedLocations = [];
            $employeeLocationIds = [];
            $resolver = app(OfficeResolver::class);
            foreach ($allAttendanceRows as $row) {
                $user = $row['user'];
                $key = json_encode([$user->branch, $user->office_id, $user->allowedOffices->pluck('id')->sort()->values()->all()]);
                $resolvedLocations[$key] ??= $resolver->allowedFor($user, $assignmentOffices)->pluck('id');
                $employeeLocationIds[$user->id] = $resolvedLocations[$key];
            }
            $approvedLeaveQuery = AttendanceRequest::query()
                ->approvedLeave()
                ->when($request->user()->isScopedAdmin(), fn ($query) => $this->adminScope->scopeRequestQuery($query, $request->user()))
                ->when(!$this->attendance->scheduleFor($date), fn ($query) => $query->whereRaw('1 = 0'))
                ->overlapping($date->toDateString(), $date->toDateString());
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
                ->filter(function (array $row) use ($approvedLeaveEmployeeIds, $employeeOffice, $employeeSearch, $employeeStatus, $directoryFilters, $employeeLocationIds, $selectedDirectoryOffice, $selectedDirectoryBranch): bool {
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
                        || str_contains(mb_strtolower($employeeId), $employeeSearch)
                        || str_contains(mb_strtolower((string) $user->department), $employeeSearch)
                        || str_contains($officeName, $employeeSearch)
                        || str_contains(mb_strtolower((string) $user->branch), $employeeSearch);
                    $matchesOffice = $employeeOffice === '' || str_contains($officeName, $employeeOffice);
                    $matchesStatus = $employeeStatus === '' || $status === $employeeStatus;

                    $locations = $employeeLocationIds[$user->id] ?? collect();
                    return $matchesSearch && $matchesOffice && $matchesStatus
                        && ($directoryFilters['branch'] === '' || ($selectedDirectoryBranch
                            ? $this->attendanceOfficeMatches($row, $selectedDirectoryBranch)
                            : $user->branch === $directoryFilters['branch']))
                        && ($directoryFilters['department'] === '' || $user->department === $directoryFilters['department'])
                        && ($directoryFilters['active'] === 'all' || (bool) $user->active === ($directoryFilters['active'] === '1'))
                        && ($directoryFilters['face'] === '' || (bool) $user->faceProfile === ($directoryFilters['face'] === 'registered'))
                        && ($directoryFilters['office_id'] === '' || $this->attendanceOfficeMatches($row, $selectedDirectoryOffice))
                        && ($directoryFilters['location_id'] === '' || $locations->contains((int) $directoryFilters['location_id']));
                })
                ->values();

            $employeeRows = $this->paginateCollection($filteredEmployeeRows, $employeePerPage, 'employee_page');

            return view('admin.dashboard', $baseData + [
                'employeeRows' => $employeeRows,
                'directoryFilters' => $directoryFilters,
                'directoryOffices' => $directoryOffices,
                'directoryOfficeGroups' => $directoryOfficeGroups,
                'scopedDirectory' => $request->user()->isScopedAdmin(),
                'branchOptions' => $directoryOfficeGroups
                    ->filter(fn (array $group) => $group['branch_id'] !== '')
                    ->map(fn (array $group) => $group['offices']->first(fn (Office $office) => mb_strtolower((string) $office->office_type) === 'kantor cabang')?->office_name)
                    ->filter()->sort()->values(),
                'employeeLocationIds' => $employeeLocationIds,
                'departmentOptions' => $allAttendanceRows->pluck('user.department')->filter()->unique()->sort()->values(),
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
                'assignmentOffices' => $assignmentOffices,
            ]);
        }

        if ($activeAdminTab === 'approvals') {
            $approvalAllowedOfficeIds = $request->user()->isScopedAdmin()
                ? $this->adminScope->officeIds($request->user())
                : null;
            $approvalOfficeGroups = app(OfficeDirectory::class)->reportGroups()
                ->map(function (array $group) use ($approvalAllowedOfficeIds): array {
                    $group['offices'] = $group['offices']->filter(fn (Office $office) =>
                        $approvalAllowedOfficeIds === null || $approvalAllowedOfficeIds->contains($office->id)
                    )->values();

                    return $group;
                })->filter(fn (array $group) => $group['offices']->isNotEmpty())->values();
            $approvalGroups = $this->groupedApprovalRequests($request);
            $approvalRequests = new LengthAwarePaginator(
                $approvalGroups->getCollection()->flatten(1), $this->approvalQuery($request)->count(),
                10, $approvalGroups->currentPage(), ['path' => $request->url(), 'query' => $request->query()],
            );
            $approvalSelectedId = (int) $request->integer('approval_selected');
            $approvalSelected = $approvalSelectedId > 0
                ? $this->approvalQuery($request)->whereKey($approvalSelectedId)->first()
                : null;

            $approvalSelected ??= $approvalRequests->first();
            $approvalStatusCounts = $this->approvalQuery($request, false)
                ->select('status')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status')
                ->map(fn ($count) => (int) $count);

            return view('admin.dashboard', $baseData + [
                'requests' => $approvalRequests,
                'approvalGroups' => $approvalGroups,
                'approvalSelected' => $approvalSelected,
                'approvalStatus' => $this->approvalStatus($request),
                'approvalSearch' => trim($request->string('approval_search')->toString()),
                'approvalOffice' => trim($request->string('approval_office')->toString()),
                'approvalType' => strtoupper($request->string('approval_type')->toString()),
                'approvalFrom' => trim($request->string('approval_from')->toString()),
                'approvalTo' => trim($request->string('approval_to')->toString()),
                'approvalStatusCounts' => $approvalStatusCounts,
                'approvalOfficeGroups' => $approvalOfficeGroups,
                'approvalTypeOptions' => $this->approvalTypeOptions(),
            ]);
        }

        abort(404);
    }

    private function summaryData(Carbon $date, ?User $admin = null): array
    {
        try {
            $factSummary = $this->facts->summaryForDate($date);
        } catch (Throwable $error) {
            report($error);
            $factSummary = null;
        }
        if ($factSummary !== null && (! $admin || $this->adminScope->isGlobal($admin))) {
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

        $allAttendanceRows = $this->adminScope->filterRows(
            $this->reports->attendanceRows($date),
            $admin ?: auth()->user(),
        );
        $activeEmployees = $allAttendanceRows->count();
        $checkedIn = $allAttendanceRows->filter(fn (array $row) => $row['check_in'] !== null)->count();
        $checkedOut = $allAttendanceRows->filter(fn (array $row) => $row['check_out'] !== null)->count();
        $lateToday = $allAttendanceRows->where('arrival', 'late')->count();
        $onTimeToday = max(0, $checkedIn - $lateToday);
        $approvedLeaveEmployeeIds = AttendanceRequest::query()
            ->approvedLeave()
            ->when($admin?->isScopedAdmin(), fn ($query) => $this->adminScope->scopeRequestQuery($query, $admin))
            ->when(!$this->attendance->scheduleFor($date), fn ($query) => $query->whereRaw('1 = 0'))
            ->overlapping($date->toDateString(), $date->toDateString())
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
                ->when($admin?->isScopedAdmin(), fn ($query) => $query->whereIn('office_id', $this->adminScope->officeIds($admin)->all()))
                ->latest('logged_at')
                ->limit(6)
                ->get(),
            'approvalPreview' => AttendanceRequest::query()
                ->where('status', 'PENDING')
                ->when($admin?->isScopedAdmin(), fn ($query) => $this->adminScope->scopeRequestQuery($query, $admin))
                ->latest('submitted_at')
                ->limit(3)
                ->get(),
            'geofenceEnabled' => $this->attendance->geofenceEnabled(),
            'schedule' => $schedule,
        ];
    }

    private function groupedApprovalRequests(Request $request): LengthAwarePaginator
    {
        // Scope and filter before grouping: members outside admin scope never enter the display.
        $rows = $this->approvalQuery($request)->latest('submitted_at')->get();
        $groups = app(\App\Services\EmployeeRequestGroups::class)->group($rows);
        $page = max(1, LengthAwarePaginator::resolveCurrentPage());

        return new LengthAwarePaginator(
            $groups->forPage($page, 10)->values(), $groups->count(), 10, $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );
    }

    private function approvalQuery(Request $request, bool $includeStatus = true): Builder
    {
        $search = trim($request->string('approval_search')->toString());
        $requestType = strtoupper($request->string('approval_type')->toString());
        $officeId = trim($request->string('approval_office')->toString());
        $from = $this->requestDate($request, 'approval_from');
        $to = $this->requestDate($request, 'approval_to');
        $filterableTypes = $this->approvalTypeOptions()->pluck('value')->all();
        $matchingEmployeeIds = null;
        if ($officeId !== '') {
            $matchingEmployeeIds = $this->approvalOfficeEmployeeIds[$officeId] ?? null;
            if ($matchingEmployeeIds === null) {
                $selectedApprovalOffice = ctype_digit($officeId) ? Office::find((int) $officeId) : null;
                $matchingEmployeeIds = [];
                if ($selectedApprovalOffice) {
                    $officeFilter = app(\App\Services\AttendanceReportOfficeFilter::class);
                    $matchingEmployeeIds = $this->adminScope
                        ->scopeEmployeeQuery(User::query()->where('role', 'employee'), $request->user())
                        ->get(['id', 'employee_id', 'branch', 'office_id'])
                        ->filter(fn (User $user) => $officeFilter->matches(['user' => $user], $selectedApprovalOffice))
                        ->pluck('employee_id')->all();
                }
                $this->approvalOfficeEmployeeIds[$officeId] = $matchingEmployeeIds;
            }
        }

        if ($from !== null && $to !== null && $from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        $query = AttendanceRequest::query()
            ->with(['user.assignedOffice'])
            ->when($includeStatus && $this->approvalStatus($request) !== 'ALL', fn ($query) => $query->where('status', $this->approvalStatus($request)))
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $q->where('employee_name', 'like', '%'.$search.'%')
                    ->orWhere('employee_id', 'like', '%'.$search.'%')
                    ->orWhere('department', 'like', '%'.$search.'%')
                    ->orWhere('request_id', 'like', '%'.$search.'%')
                    ->orWhere('reason', 'like', '%'.$search.'%');
            }))
            ->when($officeId !== '', fn ($query) => $query->whereIn('employee_id', $matchingEmployeeIds ?? []))
            ->when(in_array($requestType, $filterableTypes, true), fn ($query) => $query->where('request_type', $requestType))
            ->when($from !== null, fn ($query) => $query->whereDate('attendance_date', '>=', $from->toDateString()))
            ->when($to !== null, fn ($query) => $query->whereDate('attendance_date', '<=', $to->toDateString()));

        return $this->adminScope->scopeRequestQuery($query, request()->user());
    }

    private function approvalStatus(Request $request): string
    {
        $status = strtoupper(trim($request->string('approval_status')->toString() ?: 'PENDING'));

        return in_array($status, ['ALL', 'PENDING', 'APPROVED', 'REJECTED'], true) ? $status : 'PENDING';
    }

    private function approvalTypeOptions(): Collection
    {
        $options = collect([
            ['value' => 'ATTENDANCE_ERROR', 'label' => 'Koreksi absensi'],
            ['value' => 'OVERNIGHT', 'label' => 'Lintas hari'],
            ['value' => 'SAKIT', 'label' => 'Izin sakit'],
            ['value' => 'CUTI', 'label' => 'Cuti'],
            ['value' => 'DINAS_LUAR', 'label' => 'Dinas luar'],
            ['value' => 'KLAIM', 'label' => 'Penggantian biaya'],
            ['value' => 'LEMBUR', 'label' => 'Lembur'],
        ]);

        return $options
            ->merge(LeaveType::query()->where('active', true)->get(['code', 'name'])->map(fn ($type) => [
                'value' => strtoupper((string) $type->code),
                'label' => (string) $type->name,
            ]))
            ->unique('value')
            ->values();
    }

    private function attendanceReportFilters(Request $request): array
    {
        $today = Carbon::now(config('attendance.timezone'))->startOfDay();
        $talenta = $request->string('report_view')->toString() === 'talenta' || $request->string('format')->toString() === 'talenta';
        $defaultTo = $talenta ? ($today->day > 20 ? $today->copy()->addMonthNoOverflow()->day(20) : $today->copy()->day(20)) : $today->copy();
        $defaultFrom = $talenta ? $defaultTo->copy()->subMonthNoOverflow()->day(21) : $today->copy()->subDays(6);
        $from = $this->requestDate($request, 'from') ?? $defaultFrom;
        $to = $this->requestDate($request, 'to') ?? $defaultTo;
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
            'branch_office_id' => trim($request->string('branch_office_id')->toString()),
            'office_type' => in_array($request->string('office_type')->toString(), ['Kantor pusat', 'Kantor wilayah', 'Kantor cabang', 'Kantor kas'], true)
                ? $request->string('office_type')->toString()
                : '',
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

    private function attendanceOfficeMatches(array $row, ?Office $office): bool
    {
        $this->attendanceOfficeFilter ??= app(\App\Services\AttendanceReportOfficeFilter::class);

        return $this->attendanceOfficeFilter->matches($row, $office);
    }

    private function attendanceOfficeTypeMatches(array $row, string $type): bool
    {
        $this->attendanceOfficeFilter ??= app(\App\Services\AttendanceReportOfficeFilter::class);

        return $this->attendanceOfficeFilter->matchesType($row, $type);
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
