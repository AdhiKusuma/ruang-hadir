@extends('layouts.app', ['title' => 'Dashboard admin · Ruang Hadir'])

@section('content')
@php
    $formatCorrectionTime = static function ($value): string {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('H.i');
        }

        $value = trim((string) $value);
        if ($value === '') {
            return '—';
        }

        foreach (['H:i:s', 'H:i'] as $format) {
            try {
                return \Carbon\Carbon::createFromFormat($format, $value)->format('H.i');
            } catch (\Throwable) {
                // Coba format jam berikutnya.
            }
        }

        return $value;
    };
    $requestLabel = static fn ($type) => match ($type) {
        'ATTENDANCE_ERROR' => 'Koreksi absensi',
        'OVERNIGHT' => 'Lintas hari',
        'SAKIT' => 'Izin sakit',
        'DINAS_LUAR' => 'Dinas',
        'CUTI' => 'Cuti',
        'KLAIM' => 'Penggantian biaya',
        'LEMBUR' => 'Lembur',
        default => ucwords(strtolower(str_replace('_', ' ', (string) $type))),
    };
    $formatLateDuration = static function ($minutes, bool $withSign = true): string {
        $minutes = max(0, (int) round((float) $minutes));
        $prefix = $withSign ? '+' : '';
        if ($minutes < 60) {
            return $prefix . $minutes . ' mnt';
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        return $prefix . $hours . ' jam' . ($remainingMinutes > 0 ? ' ' . $remainingMinutes . ' mnt' : '');
    };
@endphp

<section class="admin-screen" id="admin-shell">
@if(($activeAdminTab ?? 'summary') === 'summary')
<div class="admin-panel {{ ($activeAdminTab ?? 'summary') === 'summary' ? 'is-active' : '' }}" id="summary" data-admin-panel="summary">
    @php
        $now = now(config('attendance.timezone'));
        $displayDate = $date->copy()->locale('id')->translatedFormat('l, d F Y');
        $hour = (int) $now->format('G');
        $greeting = $hour < 11 ? 'Selamat pagi' : ($hour < 15 ? 'Selamat siang' : ($hour < 18 ? 'Selamat sore' : 'Selamat malam'));
        $activeCount = (int) ($summary['activeEmployees'] ?? 0);
        $maxBucket = max(1, (int) $arrivalBuckets->max(fn (array $bucket) => $bucket['on_time'] + $bucket['late']));
        $hasArrivals = $arrivalBuckets->contains(fn (array $bucket) => ($bucket['on_time'] + $bucket['late']) > 0);
    @endphp
    <section class="admin-hero">
        <div>
            <p class="admin-date">{{ $displayDate }} · {{ $greeting }}, Admin</p>
            <h1>Ikhtisar kehadiran</h1>
        </div>
        <div class="admin-hero-actions">
            <span class="admin-live"><i></i> Langsung · {{ $now->format('H.i') }}</span>
            <div class="admin-radius-inline">
                <form method="post" action="{{ route('admin.geofence.toggle') }}" class="admin-radius-toggle-form" data-radius-toggle-form>
                    @csrf
                    <input type="hidden" name="enabled" value="{{ $geofenceEnabled ? 0 : 1 }}">
                    <div class="admin-radius-control">
                        <span class="admin-radius-status {{ $geofenceEnabled ? 'is-on' : 'is-off' }}" data-radius-status>
                            <i></i><span data-radius-status-label>{{ $geofenceEnabled ? 'Radius aktif' : 'Radius nonaktif' }}</span>
                        </span>
                        <button class="admin-radius-action" type="submit" data-radius-action aria-label="{{ $geofenceEnabled ? 'Nonaktifkan radius kantor' : 'Aktifkan radius kantor' }}">
                            <span data-radius-action-label>{{ $geofenceEnabled ? 'Nonaktifkan' : 'Aktifkan radius' }}</span>
                        </button>
                    </div>
                </form>
            </div>
            <a class="admin-export" href="{{ route('admin.export', ['date' => $date->toDateString()]) }}" aria-label="Ekspor laporan kehadiran">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 20h14"/></svg>
                <span>Ekspor laporan</span>
            </a>
        </div>
    </section>

    <section class="admin-summary-card" aria-label="Ringkasan kehadiran hari ini">
        <article class="admin-metric">
            <div class="admin-metric-label"><i class="metric-dot dot-dark"></i> Hadir hari ini</div>
            <div class="admin-metric-value">{{ $dashboardStats['present'] }}<small>/ {{ $activeCount }}</small></div>
            <p>{{ $dashboardStats['attendance_rate'] }}% dari seluruh pegawai</p>
        </article>
        <article class="admin-metric">
            <div class="admin-metric-label"><i class="metric-dot dot-orange"></i> Terlambat</div>
            <div class="admin-metric-value">{{ $dashboardStats['late'] }}</div>
            <p>Rata-rata {{ $formatLateDuration($dashboardStats['average_late_minutes']) }}</p>
        </article>
        <article class="admin-metric">
            <div class="admin-metric-label"><i class="metric-dot dot-blue"></i> Izin &amp; cuti</div>
            <div class="admin-metric-value">{{ $dashboardStats['leave'] }}</div>
            <p>Sudah disetujui</p>
        </article>
        <article class="admin-metric">
            <div class="admin-metric-label"><i class="metric-dot dot-gray"></i> Belum absen</div>
            <div class="admin-metric-value">{{ $dashboardStats['absent'] }}</div>
            <p>{{ $schedule ? 'Belum tercatat sampai sekarang' : 'Hari libur, tidak dihitung' }}</p>
        </article>
    </section>

    <section class="admin-chart-grid">
        <article class="admin-card arrival-card">
            <div class="admin-card-heading"><h2>Arus kedatangan</h2><span>Per 10 menit · jam masuk {{ $schedule['start'] ?? '—' }}</span></div>
            <div class="arrival-chart" aria-label="Grafik arus kedatangan">
                @unless($hasArrivals)
                    <p class="arrival-empty">Belum ada kedatangan pada rentang waktu ini.</p>
                @endunless
                <div class="arrival-bars">
                    @foreach($arrivalBuckets as $index => $bucket)
                        @php
                            $onHeight = $bucket['on_time'] > 0 ? max(8, (int) round(($bucket['on_time'] / $maxBucket) * 170)) : 3;
                            $lateHeight = $bucket['late'] > 0 ? max(8, (int) round(($bucket['late'] / $maxBucket) * 170)) : 3;
                        @endphp
                        <div class="arrival-column" title="{{ $bucket['label'] }} · {{ $bucket['on_time'] + $bucket['late'] }} orang">
                            <div class="arrival-stack"><span class="arrival-bar arrival-on-time" style="height: {{ $onHeight }}px"></span><span class="arrival-bar arrival-late" style="height: {{ $lateHeight }}px"></span></div>
                            @if($index % 3 === 0)<span class="arrival-label {{ $index === 6 ? 'is-focus' : '' }}">{{ $bucket['label'] }}</span>@else<span class="arrival-label is-empty">&nbsp;</span>@endif
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="chart-legend"><span><i class="legend-dot dot-dark"></i> Tepat waktu</span><span><i class="legend-dot dot-orange"></i> Terlambat</span></div>
            @if($activityRows->isEmpty())<p class="arrival-activity-note">Belum ada aktivitas masuk hari ini.</p>@endif
        </article>

        <article class="admin-card unit-card">
            <div class="admin-card-heading"><h2>Kehadiran per jabatan</h2><span>Hari ini · 6 teratas</span></div>
            <div class="unit-list">
                @forelse($unitRows as $unit)
                    <div class="unit-row"><span class="unit-name">{{ $unit['name'] }}<small>{{ $unit['employee_count'] }} pegawai</small></span><div class="unit-progress"><i class="unit-on-time" style="width: {{ $unit['on_time_percentage'] }}%"></i><i class="unit-late" style="width: {{ $unit['late_percentage'] }}%"></i></div><strong>{{ $unit['percentage'] }}%</strong></div>
                @empty
                    <p class="muted">Belum ada data kehadiran.</p>
                @endforelse
            </div>
        </article>
    </section>

    <section class="admin-lower-grid {{ $activityRows->isEmpty() ? 'has-no-activity' : '' }}">
        @if($activityRows->isNotEmpty())
        <article class="admin-card activity-card">
            <div class="admin-card-heading"><h2>Aktivitas langsung</h2><span>Diperbarui {{ $now->format('H.i.s') }}</span></div>
            <div class="activity-list">
                @forelse($activityRows as $activity)
                    @php
                        $activityName = trim((string) $activity->employee_name);
                        $activityInitials = strtoupper(mb_substr(preg_replace('/[^\pL\pN]+/u', '', $activityName), 0, 2));
                        $lateFrom = $schedule ? $date->copy()->setTimeFromTimeString($schedule['start']) : null;
                        $lateBy = $lateFrom && $activity->logged_at && $activity->logged_at->greaterThan($lateFrom) ? $lateFrom->diffInMinutes($activity->logged_at) : 0;
                    @endphp
                    <div class="activity-row"><span class="initial-avatar">{{ $activityInitials ?: '—' }}</span><div class="activity-person"><strong>{{ $activityName }}</strong><span>{{ $activity->department ?: 'Pegawai' }} · {{ $activity->office?->display_name ?: 'Kantor terkait' }}</span></div>@if($lateBy > 0)<em>{{ $formatLateDuration($lateBy) }}</em>@endif<span class="activity-time">{{ $activity->logged_at?->format('H.i') ?: '—' }}</span></div>
                @empty
                    <p class="muted">Belum ada aktivitas masuk hari ini.</p>
                @endforelse
            </div>
        </article>
        @endif

        <article class="admin-card approval-card">
            <div class="admin-card-heading"><h2>Menunggu persetujuan</h2><a href="{{ route('admin.approvals') }}">Lihat semua</a></div>
            <div class="approval-list">
                @forelse($approvalPreview as $item)
                    <div class="approval-row"><span class="initial-avatar">{{ strtoupper(mb_substr(preg_replace('/[^\pL\pN]+/u', '', (string) $item->employee_name), 0, 2)) }}</span><div class="approval-copy"><strong>{{ $item->employee_name }} · {{ $requestLabel($item->request_type) }}</strong><span>{{ $item->attendance_date?->format('d M Y') }} · {{ $item->reason ?: 'Menunggu pemeriksaan admin' }}</span></div><button class="approval-reject" type="button" data-open-reject-request data-reject-url="{{ route('admin.requests.reject', $item) }}" data-request-name="{{ $item->employee_name }}" data-request-type="{{ $requestLabel($item->request_type) }}" data-request-date="{{ $item->attendance_date?->format('d/m/Y') }}" aria-label="Tolak pengajuan">×</button><form method="post" action="{{ route('admin.requests.approve', $item) }}">@csrf<button class="approval-approve" type="submit">Setujui</button></form></div>
                @empty
                    <p class="muted">Tidak ada pengajuan yang menunggu.</p>
                @endforelse
            </div>
        </article>
    </section>

</div>
@endif

@if(($activeAdminTab ?? 'summary') === 'employees')
<section class="admin-panel {{ ($activeAdminTab ?? 'summary') === 'employees' ? 'is-active' : '' }}" id="employees" data-admin-panel="employees" aria-label="Pegawai">
    <div class="admin-hero">
        <div>
            <p class="admin-date">{{ number_format($employeeAllTotal, 0, ',', '.') }} pegawai · {{ $employeeUnitCount }} unit kerja</p>
            <h1>Pegawai</h1>
        </div>
    </div>

    <article class="admin-card admin-directory-card">
        @php
            $employeeStatusLabel = match ($employeeStatus) {
                'ok' => 'Tepat waktu',
                'late' => 'Terlambat',
                'leave' => 'Izin',
                'none' => 'Belum absen',
                'off' => 'Hari libur',
                default => null,
            };
            $employeeAllUrl = route('admin.employees', array_filter([
                'date' => $date->toDateString(),
                'employee_search' => $employeeSearch,
                'employee_office' => $employeeOfficeValue,
                'employee_per_page' => $employeePerPage,
            ], fn ($value) => $value !== null && $value !== ''));
            $employeeFilterUrl = function (string $status) use ($date, $employeeSearch, $employeeOfficeValue, $employeePerPage): string {
                return route('admin.employees', array_filter([
                    'date' => $date->toDateString(),
                    'employee_search' => $employeeSearch,
                    'employee_office' => $employeeOfficeValue,
                    'employee_per_page' => $employeePerPage,
                    'employee_status' => $status,
                ], fn ($value) => $value !== null && $value !== ''));
            };
        @endphp
        <form class="employee-directory-filters" method="get" action="{{ route('admin.employees') }}">
            <input type="hidden" name="date" value="{{ $date->toDateString() }}">
            <div class="employee-directory-main-filters {{ ($scopedDirectory ?? false) && $branchOptions->count() === 1 ? 'is-single-branch' : '' }}">
                <label>Pencarian pegawai<input name="employee_search" type="search" value="{{ $employeeSearch }}" placeholder="Nama, ID, jabatan, atau cabang…" autocomplete="off"></label>
                @if(!($scopedDirectory ?? false) || $branchOptions->count() > 1)
                <label>Cabang<select name="branch" data-searchable aria-label="Cabang"><option value="">Semua cabang</option>@foreach($branchOptions as $branch)<option value="{{ $branch }}" @selected($directoryFilters['branch'] === $branch)>{{ \App\Models\Office::displayName($branch) }}</option>@endforeach</select></label>
                @endif
                <label>Kantor<select name="office_id" data-searchable aria-label="Kantor"><option value="">Semua kantor</option>@foreach($directoryOfficeGroups as $group)<optgroup label="{{ $group['label'] }}">@foreach($group['offices'] as $office)<option value="{{ $office->id }}" @selected($directoryFilters['office_id'] === (string) $office->id)>{{ $office->display_name }}</option>@endforeach</optgroup>@endforeach</select></label>
                <label>Status pegawai<select name="active"><option value="all" @selected($directoryFilters['active'] === 'all')>Semua status</option><option value="1" @selected($directoryFilters['active'] === '1')>Aktif</option><option value="0" @selected($directoryFilters['active'] === '0')>Nonaktif</option></select></label>
            </div>
            <details class="employee-directory-advanced" @if(collect($directoryFilters)->except(['active', 'branch'])->filter()->isNotEmpty() || $employeeStatus !== '') open @endif>
                <summary>Filter lanjutan</summary>
                <div class="employee-directory-extra-filters">
                    <label>Unit / jabatan<select name="department" data-searchable aria-label="Unit atau jabatan"><option value="">Semua jabatan</option>@foreach($departmentOptions as $department)<option value="{{ $department }}" @selected($directoryFilters['department'] === $department)>{{ $department }}</option>@endforeach</select></label>
                    <label>Titik absensi<select name="location_id" data-searchable aria-label="Titik absensi"><option value="">Semua titik</option>@foreach($assignmentOffices as $office)<option value="{{ $office->id }}" @selected($directoryFilters['location_id'] === (string) $office->id)>{{ $office->display_name }}</option>@endforeach</select></label>
                    <label>Pendaftaran wajah<select name="face"><option value="">Semua pendaftaran</option><option value="registered" @selected($directoryFilters['face'] === 'registered')>Sudah terdaftar</option><option value="unregistered" @selected($directoryFilters['face'] === 'unregistered')>Belum terdaftar</option></select></label>
                    <label>Kehadiran hari ini<select name="employee_status"><option value="">Semua kehadiran</option>@foreach(['ok' => 'Tepat waktu', 'late' => 'Terlambat', 'leave' => 'Izin / dinas', 'off' => 'Hari libur', 'none' => 'Belum absen'] as $key => $label)<option value="{{ $key }}" @selected($employeeStatus === $key)>{{ $label }}</option>@endforeach</select></label>
                </div>
            </details>
            <div class="employee-directory-filter-footer">
                <label>Per halaman<select name="employee_per_page">@foreach([25, 50, 100, 200] as $pageSize)<option value="{{ $pageSize }}" @selected($employeePerPage === $pageSize)>{{ $pageSize }} pegawai</option>@endforeach</select></label>
                <div><a class="button button-secondary" href="{{ route('admin.employees') }}">Reset filter</a><button class="admin-filter-button" type="submit">Terapkan</button></div>
            </div>
        </form>
        <p class="admin-directory-count">
            @if($employeeTotal > 0)
                <span>Menampilkan</span><strong>{{ $employeeRows->firstItem() }}–{{ $employeeRows->lastItem() }}</strong><span>dari</span><strong>{{ number_format($employeeTotal, 0, ',', '.') }}</strong><span>pegawai</span>
            @else
                <span>Menampilkan</span><strong>0</strong><span>dari</span><strong>0</strong><span>pegawai</span>
            @endif
        </p>
        @if($employeeStatusLabel)
            <div class="admin-filter-result-note" role="status">
                <span class="admin-filter-result-dot" aria-hidden="true"></span>
                <span>Filter aktif: <strong>{{ $employeeStatusLabel }}</strong> pada {{ $date->format('d/m/Y') }}.</span>
                <a href="{{ $employeeAllUrl }}">Tampilkan semua</a>
            </div>
        @endif
        <div class="admin-directory-table-wrap">
            <table class="admin-directory-table employee-master-table">
                <thead><tr><th>Pegawai / ID</th><th>Penempatan</th><th>Unit / jabatan</th><th>Lokasi diizinkan</th><th>Status</th><th>Tindakan</th></tr></thead>
                <tbody id="admin-employee-body">
                @forelse($employeeRows as $row)
                    @php
                        $user = $row['user'];
                        $employeeId = (string) $user->employee_id;
                        $employeeName = trim((string) $user->name);
                        $nameParts = preg_split('/\s+/', $employeeName, -1, PREG_SPLIT_NO_EMPTY);
                        $initials = collect($nameParts)->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
                        $hasApprovedLeave = in_array($employeeId, $approvedLeaveEmployeeIds, true);
                        $employeeFilter = $hasApprovedLeave
                            ? 'leave'
                            : ($row['status'] === 'off'
                                ? 'off'
                                : ($row['arrival'] === 'late' ? 'late' : ($row['arrival'] === 'none' ? 'none' : 'ok')));
                        $lateFrom = $date->copy()->setTimeFromTimeString($schedule['start'] ?? config('attendance.default_clock_in'));
                        $lateMinutes = $employeeFilter === 'late' && $row['check_in']?->logged_at ? $lateFrom->diffInMinutes($row['check_in']->logged_at) : 0;
                        $faceProfile = $user->faceProfile;
                        $allowedOfficeIds = $employeeLocationIds[$user->id] ?? collect();
                    @endphp
                    <tr data-admin-employee data-name="{{ strtolower($employeeName) }}" data-employee-id="{{ strtolower($employeeId) }}" data-office="{{ strtolower(trim((string) $row['office_name'])) }}" data-status="{{ $employeeFilter }}">
                        <td><div class="admin-person"><span class="admin-avatar" aria-hidden="true">{{ strtoupper($initials ?: '—') }}</span><div><b>{{ $employeeName }}</b><span>{{ $employeeId }}</span></div></div></td>
                        <td>{{ \App\Models\Office::displayName($row['office_name']) }}</td>
                        <td>{{ $user->department ?: 'Belum diisi' }}</td>
                        <td><span class="employee-location-count">{{ $allowedOfficeIds->count() }} lokasi</span><small>{{ $user->allowedOffices->isNotEmpty() ? 'Penempatan khusus' : 'Mengikuti kantor cabang' }}</small></td>
                        <td><span class="admin-directory-status {{ $user->active ? 'admin-directory-status-ok' : 'admin-directory-status-none' }}">{{ $user->active ? 'Aktif' : 'Nonaktif' }}</span><small>{{ $faceProfile ? 'Wajah terdaftar' : 'Wajah belum terdaftar' }}</small></td>
                        <td><div class="admin-employee-actions" data-delete-face-url="{{ route('admin.employees.face.delete', $user) }}">
                            <button class="admin-employee-action-button is-icon" type="button" data-open-employee-assignment data-employee-id="{{ $employeeId }}" data-employee-name="{{ $employeeName }}" data-department="{{ $user->department ?: '' }}" data-office-ids="{{ $allowedOfficeIds->implode(',') }}" data-primary-office-id="{{ $user->office_id }}" aria-label="Atur lokasi {{ $employeeName }}" title="Atur lokasi">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s7-6.2 7-11.5a7 7 0 1 0-14 0C5 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                            </button>
                            <button class="admin-employee-action-button is-icon" type="button" data-open-face-profile data-employee-id="{{ $employeeId }}" data-employee-name="{{ $employeeName }}" data-face-status="{{ $faceProfile ? 'registered' : 'unregistered' }}" data-face-enrolled-at="{{ $faceProfile?->enrolled_at?->format('d/m/Y H.i') ?: '' }}" data-face-last-verified="{{ $faceProfile?->last_verified_at?->format('d/m/Y H.i') ?: '' }}" data-face-score="{{ $faceProfile?->last_match_score !== null ? number_format((float) $faceProfile->last_match_score, 1, '.', '') . '%' : '' }}" data-face-count="{{ (int) ($faceProfile?->verification_count ?? 0) }}" data-face-model="{{ $faceProfile?->model_version ?: '—' }}" aria-label="Lihat data pengenalan wajah {{ $employeeName }}" title="Data pengenalan wajah">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 4H6a2 2 0 0 0-2 2v2m12-4h2a2 2 0 0 1 2 2v2M8 20H6a2 2 0 0 1-2-2v-2m12 4h2a2 2 0 0 0 2-2v-2"/><circle cx="9" cy="10" r="1"/><circle cx="15" cy="10" r="1"/><path d="M8.5 15c1.1 1 2 1.4 3.5 1.4s2.4-.4 3.5-1.4"/></svg>
                            </button>
                            <button class="admin-employee-action-button is-icon is-danger" type="button" data-open-reset-attendance data-employee-id="{{ $employeeId }}" data-employee-name="{{ $employeeName }}" aria-label="Reset absensi {{ $employeeName }}" title="Reset absensi">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3m-9 0 1 13h10l1-13M10 11v5m4-5v5"/></svg>
                            </button>
                        </div></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="admin-directory-empty">
                        @if($employeeStatusLabel)
                            Tidak ada pegawai berstatus <strong>{{ $employeeStatusLabel }}</strong> pada tanggal {{ $date->format('d/m/Y') }}.
                        @else
                            Tidak ada pegawai yang cocok dengan pencarian atau kantor yang dipilih.
                        @endif
                    </td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($employeeRows->hasPages())
            <div class="pagination admin-directory-pagination">{{ $employeeRows->links() }}</div>
        @endif
    </article>
</section>

<dialog class="admin-reset-dialog" id="admin-reset-attendance-dialog" aria-labelledby="admin-reset-attendance-title">
    <form method="post" action="{{ route('admin.employees.reset-attendance') }}" class="admin-reset-form">
        @csrf
        <div class="admin-reset-heading">
            <div><span class="eyebrow">DATA KEHADIRAN</span><h2 id="admin-reset-attendance-title">Reset absensi</h2></div>
            <button class="admin-reset-close" type="button" data-close-reset-attendance aria-label="Tutup">×</button>
        </div>
        <p class="admin-reset-description">Hapus riwayat clock in atau clock out pegawai untuk kebutuhan pengujian. Profil wajah tidak ikut dihapus.</p>
        <div class="admin-reset-employee">
            <span>Pegawai</span>
            <strong id="admin-reset-employee-name">—</strong>
            <small id="admin-reset-employee-id">—</small>
        </div>
        <div class="admin-reset-fields">
            <label>Tanggal absensi<input type="hidden" name="attendance_date" value="{{ $date->toDateString() }}"><span class="ui-date-field"><input class="ui-date-input" type="text" id="admin-reset-attendance-date" value="{{ $date->format('d/m/Y') }}" data-date-display data-date-target="attendance_date" inputmode="numeric" maxlength="10" placeholder="dd/mm/yyyy" autocomplete="off" aria-label="Tanggal absensi" required><button class="ui-date-picker-button" type="button" data-date-open aria-label="Buka kalender tanggal absensi"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="5" width="16" height="15" rx="2"></rect><path d="M8 3v4M16 3v4M4 10h16"></path></svg></button><input class="ui-date-picker-native" type="date" value="{{ $date->toDateString() }}" data-date-picker data-date-target="attendance_date" tabindex="-1" aria-hidden="true"></span></label>
            <label>Data yang dihapus
                <select name="action" required>
                    <option value="BOTH">Clock in dan clock out</option>
                    <option value="CHECK_IN">Clock in saja</option>
                    <option value="CHECK_OUT">Clock out saja</option>
                </select>
            </label>
        </div>
        <input type="hidden" name="employee_id" id="admin-reset-employee-input">
        <div class="admin-reset-warning"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 2.8 20h18.4L12 3Zm0 6v5m0 3h.01"/></svg><span>Data yang dihapus tidak dapat dipulihkan dari halaman ini. Gunakan hanya untuk pengujian.</span></div>
        <div class="admin-reset-actions">
            <button class="admin-reset-cancel" type="button" data-close-reset-attendance>Batal</button>
            <button class="admin-reset-submit" type="submit">Reset absensi</button>
        </div>
    </form>
</dialog>

<dialog class="admin-reset-dialog admin-face-dialog" id="admin-face-profile-dialog" aria-labelledby="admin-face-profile-title">
    <div class="admin-reset-form admin-face-form">
        <div class="admin-reset-heading">
            <div class="admin-face-modal-heading"><span class="admin-face-modal-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8 4H6a2 2 0 0 0-2 2v2m12-4h2a2 2 0 0 1 2 2v2M8 20H6a2 2 0 0 1-2-2v-2m12 4h2a2 2 0 0 0 2-2v-2"/><circle cx="9" cy="10" r="1"/><circle cx="15" cy="10" r="1"/><path d="M8.5 15c1.1 1 2 1.4 3.5 1.4s2.4-.4 3.5-1.4"/></svg></span><div><span class="eyebrow">FACE RECOGNITION</span><h2 id="admin-face-profile-title">Data pengenalan wajah</h2></div></div>
            <button class="admin-reset-close" type="button" data-close-face-profile aria-label="Tutup">×</button>
        </div>
        <div class="admin-reset-employee"><strong id="admin-face-profile-name">—</strong><small id="admin-face-profile-id">—</small></div>
        <section class="admin-face-profile-status" id="admin-face-profile-status" aria-live="polite">
            <span class="admin-face-profile-status-pill" id="admin-face-profile-pill">Belum terdaftar</span>
            <h3 id="admin-face-profile-state-title">Belum ada data wajah</h3>
            <p id="admin-face-profile-state-copy">Pegawai akan mendaftarkan wajah melalui kamera saat pertama masuk ke aplikasi.</p>
        </section>
        <div class="admin-face-profile-metrics">
            <div><span>Terdaftar pada</span><strong id="admin-face-profile-enrolled">—</strong></div>
            <div><span>Verifikasi terakhir</span><strong id="admin-face-profile-last">—</strong></div>
            <div><span>Verifikasi berhasil</span><strong id="admin-face-profile-count">0</strong></div>
            <div><span>Skor terakhir</span><strong id="admin-face-profile-score">—</strong></div>
        </div>
        <div class="admin-face-profile-history"><h3>Riwayat pemeriksaan</h3><p id="admin-face-profile-history-copy">Belum ada aktivitas pendaftaran atau verifikasi wajah.</p></div>
        <div class="admin-reset-actions"><button class="admin-reset-cancel" type="button" data-close-face-profile>Tutup</button><button class="admin-reset-submit" type="button" id="admin-delete-face-toggle" hidden>Hapus wajah</button></div>
        <form id="admin-delete-face-form" method="post" hidden>
            @csrf
            @method('DELETE')
            <div class="admin-face-delete-notice"><strong>Hapus wajah yang terdaftar?</strong><p>Pegawai perlu mendaftarkan wajah kembali sebelum verifikasi absensi. Riwayat absensi tetap tersimpan.</p></div>
            <label><input type="checkbox" name="confirm_delete_face" value="1" required><span>Saya mengonfirmasi penghapusan data wajah pegawai ini.</span></label>
            <div class="admin-reset-actions"><button class="admin-reset-cancel" type="button" id="admin-delete-face-cancel">Batal</button><button class="admin-reset-submit" type="submit">Ya, hapus wajah</button></div>
        </form>
    </div>
</dialog>

<dialog class="admin-reset-dialog admin-assignment-dialog" id="admin-employee-assignment-dialog" aria-labelledby="admin-employee-assignment-title">
    <form method="post" action="{{ route('admin.employees.assign-office') }}" class="admin-reset-form">
        @csrf
        <div class="admin-reset-heading">
            <div><span class="eyebrow">LOKASI PEGAWAI</span><h2 id="admin-employee-assignment-title">Edit lokasi pegawai</h2></div>
            <button class="admin-reset-close" type="button" data-close-employee-assignment aria-label="Tutup">×</button>
        </div>
        <p class="admin-reset-description">Pilih kantor utama yang tampil di dashboard dan lokasi yang boleh dipakai untuk absen. KC induk yang aktif otomatis ikut saat KanKas dipilih. Perubahan berlaku untuk absensi berikutnya.</p>
        <div class="admin-reset-employee"><strong id="admin-employee-assignment-name">—</strong><small id="admin-employee-assignment-id">—</small></div>
        <div class="admin-reset-fields admin-assignment-fields">
            <div class="admin-location-field"><span class="admin-location-field-label">Lokasi yang diizinkan</span>
                <div class="admin-location-picker" data-employee-location-picker>
                    <button class="admin-location-summary" type="button" data-employee-location-toggle aria-expanded="false"><span data-employee-location-summary>Pilih lokasi absensi</span><span aria-hidden="true">⌄</span></button>
                    <div class="admin-location-menu" data-employee-location-menu hidden>
                        <div class="admin-location-search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/></svg><input type="search" data-employee-location-search placeholder="Cari lokasi yang diizinkan..." aria-label="Cari lokasi yang diizinkan" autocomplete="off"></div>
                        <button type="button" class="admin-location-reset" data-employee-location-reset>Ikuti kantor sesuai cabang pegawai</button>
                        <div class="admin-location-options" role="group" aria-label="Daftar lokasi absensi">
                            @foreach(($assignmentOffices ?? collect()) as $office)
                                <label class="admin-location-option" data-employee-location-option data-legacy-office="{{ $office->office_code ? 'false' : 'true' }}" data-label="{{ strtolower($office->office_name . ' ' . ($office->branch_name ?: '')) }}" @if(!$office->office_code) hidden @endif>
                                    <input type="checkbox" name="office_ids[]" value="{{ $office->id }}" data-employee-location-checkbox data-label="{{ $office->office_name }}" data-office-code="{{ $office->office_code }}" data-branch-code="{{ $office->branch_code }}" data-office-type="{{ mb_strtolower((string) $office->office_type) }}">
                                    <span class="admin-location-check" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m5 12 4 4L19 6"/></svg></span>
                                    <span><b>{{ $office->display_name }}</b><small>{{ $office->office_code ? ($office->branch_name ? \App\Models\Office::displayName($office->branch_name) : 'Lokasi kantor aktif') : 'Lokasi lama yang masih dipilih' }}</small></span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
            <label>Kantor utama
                <select name="primary_office_id" data-employee-location-primary aria-label="Kantor utama"><option value="">Pilih kantor utama</option></select>
                <small>Kantor utama tidak membatasi titik absensi lain yang dipilih.</small>
            </label>
            <label>Unit / jabatan
                <select name="department" id="admin-employee-assignment-department" data-searchable aria-label="Unit atau jabatan">
                    <option value="">Pilih unit / jabatan</option>
                    @foreach($departmentOptions as $department)<option value="{{ $department }}">{{ $department }}</option>@endforeach
                </select>
            </label>
        </div>
        <input type="hidden" name="employee_id" id="admin-employee-assignment-input">
        <input type="hidden" name="date" value="{{ $date->toDateString() }}">
        <div class="admin-reset-warning admin-assignment-note"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 2.8 20h18.4L12 3Zm0 6v5m0 3h.01"/></svg><span>Jika semua lokasi dikosongkan, sistem kembali mengikuti kantor sesuai cabang pegawai.</span></div>
        <div class="admin-reset-actions"><button class="admin-reset-cancel" type="button" data-close-employee-assignment>Batal</button><button class="admin-reset-submit admin-assignment-submit" type="submit">Simpan lokasi</button></div>
    </form>
</dialog>

@endif

@if(($activeAdminTab ?? 'summary') === 'approvals')
<section class="admin-panel {{ ($activeAdminTab ?? 'summary') === 'approvals' ? 'is-active' : '' }}" id="approvals" data-admin-panel="approvals" aria-label="Persetujuan">
    <div class="admin-hero">
        <div>
            <p class="admin-date">{{ $pendingCount ? $pendingCount . ' pengajuan menunggu tinjauan Anda' : 'Tidak ada antrean' }}</p>
            <h1>Persetujuan</h1>
        </div>
    </div>

    @php
        $approvalStatusTabs = [
            ['key' => 'PENDING', 'label' => 'Menunggu'],
            ['key' => 'APPROVED', 'label' => 'Disetujui'],
            ['key' => 'REJECTED', 'label' => 'Ditolak'],
            ['key' => 'ALL', 'label' => 'Semua'],
        ];
        $approvalBaseQuery = request()->except(['approval_status', 'approval_selected', 'page']);
        $approvalSelectedItem = $approvalSelected ?? null;
        $approvalSelectedName = trim((string) ($approvalSelectedItem?->employee_name ?? ''));
        $approvalSelectedParts = preg_split('/\s+/', $approvalSelectedName, -1, PREG_SPLIT_NO_EMPTY);
        $approvalSelectedInitials = collect($approvalSelectedParts)->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
        $approvalSelectedOffice = $approvalSelectedItem?->user?->assignedOffice?->display_name
            ?: \App\Models\Office::displayName($approvalSelectedItem?->user?->branch)
            ?: ($approvalSelectedItem?->department ?: 'Kantor belum ditentukan');
        $approvalSelectedFrom = $approvalSelectedItem?->start_date ?? $approvalSelectedItem?->attendance_date;
        $approvalSelectedTo = $approvalSelectedItem?->end_date ?? $approvalSelectedFrom;
        $approvalSelectedStatusLabel = match ($approvalSelectedItem?->status) {
            'APPROVED' => 'Disetujui',
            'REJECTED' => 'Ditolak',
            default => 'Menunggu',
        };
    @endphp

    <article class="admin-card admin-approval-card">
        <form class="approval-filters" method="get" action="{{ route('admin.approvals') }}">
            <div class="approval-filter-grid">
                <label class="approval-filter-search">Cari pengajuan
                    <input type="search" name="approval_search" value="{{ $approvalSearch ?? '' }}" placeholder="Nama, ID pegawai, alasan, atau ID pengajuan" autocomplete="off">
                </label>
                <label>Kantor
                    <select name="approval_office">
                        <option value="">Semua kantor</option>
                        @foreach(($approvalOfficeGroups ?? collect()) as $group)
                            <optgroup label="{{ $group['label'] }}">
                                @foreach($group['offices'] as $office)
                                    <option value="{{ $office->id }}" @selected(($approvalOffice ?? '') === (string) $office->id)>{{ $office->display_name }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
                <label>Jenis pengajuan
                    <select name="approval_type">
                        <option value="">Semua jenis</option>
                        @foreach(($approvalTypeOptions ?? collect()) as $type)
                            <option value="{{ $type['value'] }}" @selected(($approvalType ?? '') === $type['value'])>{{ $type['label'] }}</option>
                        @endforeach
                    </select>
                </label>
                <x-date-range :from="$approvalFrom ?? ''" :to="$approvalTo ?? ''" from-name="approval_from" to-name="approval_to" :clearable="true" />
            </div>
            <input type="hidden" name="approval_status" value="{{ $approvalStatus ?? 'PENDING' }}">
            <div class="approval-filter-footer">
                <span>Filter pengajuan berdasarkan pegawai, kantor, jenis, dan periode.</span>
                <div><a class="button button-secondary" href="{{ route('admin.approvals') }}">Reset filter</a><button class="admin-filter-button" type="submit">Terapkan</button></div>
            </div>
        </form>

        <nav class="approval-status-tabs" aria-label="Status pengajuan" role="tablist">
            @foreach($approvalStatusTabs as $tab)
                @php
                    $tabQuery = array_merge($approvalBaseQuery, ['approval_status' => $tab['key']]);
                    $tabCount = $tab['key'] === 'ALL'
                        ? $approvalStatusCounts->sum()
                        : ($approvalStatusCounts->get($tab['key']) ?? 0);
                @endphp
                <a href="{{ route('admin.approvals', $tabQuery) }}" class="{{ ($approvalStatus ?? 'PENDING') === $tab['key'] ? 'is-active' : '' }}" role="tab" aria-selected="{{ ($approvalStatus ?? 'PENDING') === $tab['key'] ? 'true' : 'false' }}">
                    {{ $tab['label'] }} <span>{{ number_format($tabCount, 0, ',', '.') }}</span>
                </a>
            @endforeach
        </nav>

        <div class="approval-workspace">
            <section class="approval-results" aria-label="Daftar pengajuan">
                <div class="approval-results-heading">
                    <div><span class="eyebrow">DAFTAR PENGAJUAN</span><h2>{{ number_format($approvalGroups->total(), 0, ',', '.') }} pengajuan</h2></div>
                    <div class="approval-results-actions">
                        <span>Terbaru</span>
                        @if(($approvalStatus ?? 'PENDING') === 'PENDING' && $requests->total() > 0)
                            <form method="post" action="{{ route('admin.requests.approve-all') }}" data-approval-bulk-form data-approval-bulk-count="{{ $requests->total() }}">
                                @csrf
                                @foreach(['approval_search', 'approval_office', 'approval_type', 'approval_from', 'approval_to'] as $approvalFilter)
                                    <input type="hidden" name="{{ $approvalFilter }}" value="{{ request($approvalFilter) }}">
                                @endforeach
                                <button class="admin-approval-approve-all" type="submit">Setujui semua</button>
                            </form>
                        @endif
                    </div>
                </div>
                <div class="admin-approval-list">
                    @forelse($approvalGroups as $approvalGroup)
                        @if($approvalGroup->count() > 1)
                            @php
                                $rangeFirst = $approvalGroup->first();
                                $rangeLast = $approvalGroup->last();
                                $rangeSelected = request()->filled('approval_selected') && $approvalGroup->contains('id', $approvalSelectedItem?->id);
                                $rangeStatuses = $approvalGroup->countBy('status');
                                $rangeStatus = $rangeStatuses->count() === 1 ? $rangeFirst->status : 'MIXED';
                            @endphp
                            <details class="admin-approval-range" @if($rangeSelected) open @endif>
                                <summary>
                                    <span class="admin-avatar" aria-hidden="true">{{ mb_substr(trim((string) $rangeFirst->employee_name), 0, 1) }}</span>
                                    <span class="approval-request-copy"><strong>{{ $rangeFirst->employee_name }}</strong><span>{{ $rangeFirst->employee_id }} · {{ $rangeFirst->department ?: 'Pegawai' }}</span><small>{{ $requestLabel($rangeFirst->request_type) }} · {{ $rangeFirst->attendance_date->locale('id')->translatedFormat('d M Y') }} – {{ $rangeLast->attendance_date->locale('id')->translatedFormat('d M Y') }}</small><small>{{ $approvalGroup->count() }} tanggal · Buka rincian per tanggal</small></span>
                                    <span class="approval-status-pill {{ $rangeStatus === 'APPROVED' ? 'is-approved' : ($rangeStatus === 'REJECTED' ? 'is-rejected' : 'is-pending') }}">{{ $rangeStatus === 'MIXED' ? 'Sebagian ditinjau' : ($rangeStatus === 'APPROVED' ? 'Disetujui' : ($rangeStatus === 'REJECTED' ? 'Ditolak' : 'Menunggu')) }}</span>
                                    <svg class="admin-approval-range-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                                </summary>
                                <div class="admin-approval-range-dates">
                        @endif
                        @foreach($approvalGroup as $item)
                        @php
                            $approvalName = trim((string) $item->employee_name);
                            $approvalParts = preg_split('/\s+/', $approvalName, -1, PREG_SPLIT_NO_EMPTY);
                            $approvalInitials = collect($approvalParts)->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
                            $approvalItemType = $requestLabel($item->request_type);
                            $approvalReason = trim((string) ($item->reason ?: 'Tidak ada keterangan'));
                            $approvalItemOffice = $item->user?->assignedOffice?->display_name ?: \App\Models\Office::displayName($item->user?->branch) ?: 'Kantor belum ditentukan';
                            $approvalItemQuery = array_merge(request()->query(), ['approval_selected' => $item->id]);
                            $approvalItemStatusClass = $item->status === 'APPROVED' ? 'is-approved' : ($item->status === 'REJECTED' ? 'is-rejected' : 'is-pending');
                        @endphp
                        <a class="approval-request-row {{ $approvalSelectedItem?->id === $item->id ? 'is-selected' : '' }}" href="{{ route('admin.approvals', $approvalItemQuery) }}">
                            <span class="admin-avatar" aria-hidden="true">{{ strtoupper($approvalInitials ?: '—') }}</span>
                            <span class="approval-request-copy">@if($approvalGroup->count() > 1)<strong>{{ $item->attendance_date?->locale('id')->translatedFormat('D, d M Y') }}</strong><small>{{ ['CHECK_IN' => 'Clock in', 'CHECK_OUT' => 'Clock out', 'BOTH' => 'Clock in & out'][$item->correction_action] ?? $approvalItemType }} · Lihat dan tinjau</small>@else<strong>{{ $approvalName }}</strong><span>{{ $item->employee_id }} · {{ $item->department ?: 'Pegawai' }}</span><small>{{ $approvalItemType }} · {{ $item->attendance_date?->locale('id')->translatedFormat('d M Y') }} · {{ $approvalItemOffice }}</small>@endif</span>
                            <span class="approval-status-pill {{ $approvalItemStatusClass }}">{{ $item->status === 'APPROVED' ? 'Disetujui' : ($item->status === 'REJECTED' ? 'Ditolak' : 'Menunggu') }}</span>
                        </a>
                        @endforeach
                        @if($approvalGroup->count() > 1)
                                </div>
                            </details>
                        @endif
                    @empty
                        <div class="admin-approval-empty"><strong>Tidak ada pengajuan</strong><span>Coba ubah status atau filter pencarian.</span></div>
                    @endforelse
                </div>
                @if($approvalGroups->hasPages())<div class="pagination">{{ $approvalGroups->links() }}</div>@endif
            </section>

            <aside class="approval-detail-panel" aria-label="Detail pengajuan">
                @if($approvalSelectedItem)
                    <div class="approval-detail-heading"><div><span class="eyebrow">DETAIL PENGAJUAN</span><h2>{{ $approvalSelectedItem->request_id }}</h2></div><span class="approval-status-pill {{ $approvalSelectedItem->status === 'APPROVED' ? 'is-approved' : ($approvalSelectedItem->status === 'REJECTED' ? 'is-rejected' : 'is-pending') }}">{{ $approvalSelectedStatusLabel }}</span></div>
                    <div class="approval-detail-person"><span class="admin-avatar" aria-hidden="true">{{ strtoupper($approvalSelectedInitials ?: '—') }}</span><div><strong>{{ $approvalSelectedName }}</strong><span>NIP {{ $approvalSelectedItem->employee_id }} · {{ $approvalSelectedItem->department ?: 'Pegawai' }}</span></div></div>
                    <dl class="approval-detail-facts">
                        <div><dt>Jenis pengajuan</dt><dd>{{ $requestLabel($approvalSelectedItem->request_type) }}</dd></div>
                        <div><dt>Kantor / cabang</dt><dd>{{ $approvalSelectedOffice }}</dd></div>
                        <div><dt>Periode</dt><dd>{{ $approvalSelectedFrom?->locale('id')->translatedFormat('d M Y') }}@if($approvalSelectedTo && $approvalSelectedFrom && ! $approvalSelectedFrom->isSameDay($approvalSelectedTo)) — {{ $approvalSelectedTo->locale('id')->translatedFormat('d M Y') }}@endif</dd></div>
                        <div><dt>Diajukan</dt><dd>{{ $approvalSelectedItem->submitted_at?->locale('id')->translatedFormat('d M Y, H.i') ?: '—' }}</dd></div>
                        @if($approvalSelectedItem->request_type === 'ATTENDANCE_ERROR')
                            <div><dt>Usulan clock in</dt><dd>{{ $formatCorrectionTime($approvalSelectedItem->correction_time_in) }}</dd></div>
                            <div><dt>Usulan clock out</dt><dd>{{ $formatCorrectionTime($approvalSelectedItem->correction_time_out) }}</dd></div>
                        @endif
                    </dl>
                    <div class="approval-detail-section"><h3>Alasan / keterangan</h3><p>{!! nl2br(e($approvalSelectedItem->reason ?: 'Tidak ada keterangan.')) !!}</p></div>
                    @if($approvalSelectedItem->attachment_path)
                        <div class="approval-detail-section approval-detail-attachment"><h3>Lampiran</h3><a href="{{ route('admin.requests.attachment', $approvalSelectedItem) }}">Lihat lampiran</a></div>
                    @endif
                    @if($approvalSelectedItem->admin_note)
                        <div class="approval-detail-section"><h3>Catatan admin</h3><p>{!! nl2br(e($approvalSelectedItem->admin_note)) !!}</p></div>
                    @endif
                    @if($approvalSelectedItem->status === 'PENDING')
                        <div class="approval-detail-actions"><button class="admin-approval-reject" type="button" data-open-reject-request data-reject-url="{{ route('admin.requests.reject', $approvalSelectedItem) }}" data-request-name="{{ $approvalSelectedName }}" data-request-type="{{ $requestLabel($approvalSelectedItem->request_type) }}" data-request-date="{{ $approvalSelectedItem->attendance_date?->format('d/m/Y') }}">Tolak</button><form method="post" action="{{ route('admin.requests.approve', $approvalSelectedItem) }}">@csrf<button class="admin-approval-approve" type="submit">Setujui pengajuan</button></form></div>
                    @else
                        <div class="approval-detail-reviewed"><span>Ditinjau {{ $approvalSelectedItem->reviewed_at?->locale('id')->translatedFormat('d M Y, H.i') ?: '—' }}</span></div>
                    @endif
                    <div class="approval-history"><h3>Riwayat pengajuan</h3><div class="approval-history-item is-complete"><i></i><div><strong>Diajukan</strong><span>{{ $approvalSelectedItem->submitted_at?->locale('id')->translatedFormat('d M Y, H.i') ?: '—' }}</span></div></div>@if($approvalSelectedItem->status !== 'PENDING')<div class="approval-history-item is-complete"><i></i><div><strong>{{ $approvalSelectedStatusLabel }}</strong><span>{{ $approvalSelectedItem->reviewed_at?->locale('id')->translatedFormat('d M Y, H.i') ?: '—' }}</span></div></div>@endif</div>
                @else
                    <div class="approval-detail-empty"><strong>Pilih pengajuan</strong><span>Pilih salah satu baris untuk melihat detail dan mengambil tindakan.</span></div>
                @endif
            </aside>
        </div>
    </article>
</section>
@endif
</section>

<dialog class="admin-reset-dialog admin-reject-dialog" id="admin-reject-dialog" aria-labelledby="admin-reject-title">
    <form method="post" class="admin-reset-form" id="admin-reject-form">
        @csrf
        <div class="admin-reset-heading">
            <div><span class="eyebrow">ALASAN PENOLAKAN</span><h2 id="admin-reject-title">Tolak pengajuan</h2></div>
            <button class="admin-reset-close" type="button" data-close-reject-request aria-label="Tutup">×</button>
        </div>
        <p class="admin-reset-description">Tuliskan alasan penolakan agar pegawai memahami apa yang perlu diperbaiki.</p>
        <div class="admin-reset-employee">
            <span>Pengajuan</span>
            <strong id="admin-reject-request-name">—</strong>
            <small id="admin-reject-request-meta">—</small>
        </div>
        <label class="admin-reject-note-label" for="admin-reject-note">Alasan penolakan
            <textarea id="admin-reject-note" name="admin_note" maxlength="500" required placeholder="Contoh: Dokumen pendukung belum lengkap."></textarea>
        </label>
        <div class="admin-reset-actions">
            <button class="admin-reset-cancel" type="button" data-close-reject-request>Batal</button>
            <button class="admin-reset-submit" type="submit">Tolak pengajuan</button>
        </div>
    </form>
</dialog>

<dialog class="admin-reset-dialog admin-bulk-approval-dialog" id="admin-bulk-approval-dialog" aria-labelledby="admin-bulk-approval-title" aria-describedby="admin-bulk-approval-description">
    <div class="admin-bulk-approval-form">
        <div class="admin-bulk-approval-heading">
            <span class="admin-bulk-approval-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3.5 20 7v5.2c0 4.5-3.1 7.3-8 8.8-4.9-1.5-8-4.3-8-8.8V7l8-3.5Z"/><path d="m8.5 12 2.2 2.2 4.8-4.8"/></svg></span>
            <div><span class="eyebrow">PERSETUJUAN MASSAL</span><h2 id="admin-bulk-approval-title">Setujui semua pengajuan?</h2></div>
            <button class="admin-reset-close" type="button" data-close-bulk-approval aria-label="Tutup">×</button>
        </div>
        <p class="admin-reset-description" id="admin-bulk-approval-description">Anda akan menyetujui <strong id="admin-bulk-approval-count">0</strong> pengajuan yang masih menunggu sesuai filter saat ini.</p>
        <div class="admin-reset-warning"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5m0 3h.01"/></svg><span>Tindakan ini tidak dapat dibatalkan. Pastikan filter dan daftar pengajuan sudah benar.</span></div>
        <div class="admin-reset-actions">
            <button class="admin-reset-cancel" type="button" data-close-bulk-approval>Batal</button>
            <button class="admin-bulk-approval-submit" type="button" data-confirm-bulk-approval>Setujui sekarang</button>
        </div>
    </div>
</dialog>

@if(($activeAdminTab ?? 'summary') === 'approvals')
<script src="{{ asset('date-range.js') }}?v={{ filemtime(public_path('date-range.js')) }}"></script>
@endif
<script>
(() => {
    const radiusToggleForm = document.querySelector('[data-radius-toggle-form]');
    const radiusStatus = radiusToggleForm?.querySelector('[data-radius-status]');
    const radiusStatusLabel = radiusToggleForm?.querySelector('[data-radius-status-label]');
    const radiusAction = radiusToggleForm?.querySelector('[data-radius-action]');
    const radiusActionLabel = radiusToggleForm?.querySelector('[data-radius-action-label]');
    const radiusTargetInput = radiusToggleForm?.querySelector('input[name="enabled"]');
    radiusToggleForm?.addEventListener('submit', (event) => {
        if (!radiusStatus || !radiusAction || !radiusTargetInput || radiusToggleForm.dataset.submitting === '1') return;
        event.preventDefault();
        radiusToggleForm.dataset.submitting = '1';
        const nextEnabled = radiusTargetInput.value === '1';
        radiusStatus.classList.toggle('is-on', nextEnabled);
        radiusStatus.classList.toggle('is-off', !nextEnabled);
        if (radiusStatusLabel) radiusStatusLabel.textContent = nextEnabled ? 'Radius aktif' : 'Radius nonaktif';
        if (radiusActionLabel) radiusActionLabel.textContent = nextEnabled ? 'Nonaktifkan' : 'Aktifkan radius';
        radiusAction.setAttribute('aria-label', nextEnabled ? 'Nonaktifkan radius kantor' : 'Aktifkan radius kantor');
        radiusAction.disabled = true;
        const submit = () => HTMLFormElement.prototype.submit.call(radiusToggleForm);
        if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) submit();
        else window.setTimeout(submit, 220);
    });

    const officeCombobox = document.querySelector('[data-office-combobox]');
    const officeInput = officeCombobox?.querySelector('.admin-directory-office-search');
    const officeMenu = officeCombobox?.querySelector('[data-office-combobox-menu]');
    const officeToggle = officeCombobox?.querySelector('[data-office-combobox-toggle]');
    const officeOptions = officeMenu ? [...officeMenu.querySelectorAll('[data-office-option]')] : [];
    const closeOfficeMenu = () => {
        if (!officeMenu || !officeInput || !officeToggle) return;
        officeMenu.hidden = true;
        officeInput.setAttribute('aria-expanded', 'false');
        officeToggle.setAttribute('aria-expanded', 'false');
    };
    const renderOfficeOptions = () => {
        if (!officeInput || !officeMenu) return 0;
        const query = officeInput.value.trim().toLowerCase();
        let visible = 0;
        officeOptions.forEach((option) => {
            const show = !query || option.dataset.value.toLowerCase().includes(query);
            option.hidden = !show;
            if (show) visible += 1;
        });
        officeMenu.hidden = visible === 0;
        officeInput.setAttribute('aria-expanded', String(visible > 0));
        officeToggle?.setAttribute('aria-expanded', String(visible > 0));
        return visible;
    };
    const openOfficeMenu = () => {
        if (renderOfficeOptions() > 0 && officeMenu) officeMenu.hidden = false;
    };

    officeInput?.addEventListener('focus', openOfficeMenu);
    officeInput?.addEventListener('input', openOfficeMenu);
    officeToggle?.addEventListener('click', () => {
        if (officeMenu?.hidden) openOfficeMenu();
        else closeOfficeMenu();
        officeInput?.focus();
    });
    officeOptions.forEach((option) => option.addEventListener('click', () => {
        if (officeInput) officeInput.value = option.dataset.value || option.textContent.trim();
        closeOfficeMenu();
    }));
    officeInput?.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closeOfficeMenu();
        if (event.key === 'ArrowDown' && officeMenu?.hidden === false) {
            event.preventDefault();
            officeMenu.querySelector('[data-office-option]:not([hidden])')?.focus();
        }
    });
    document.addEventListener('click', (event) => {
        if (officeCombobox && !officeCombobox.contains(event.target)) closeOfficeMenu();
    });

    const resetDialog = document.querySelector('#admin-reset-attendance-dialog');
    const resetEmployeeName = document.querySelector('#admin-reset-employee-name');
    const resetEmployeeId = document.querySelector('#admin-reset-employee-id');
    const resetEmployeeInput = document.querySelector('#admin-reset-employee-input');
    const closeResetDialog = () => resetDialog?.close();

    document.querySelectorAll('[data-open-reset-attendance]').forEach((button) => {
        button.addEventListener('click', () => {
            if (resetEmployeeName) resetEmployeeName.textContent = button.dataset.employeeName || 'Pegawai';
            if (resetEmployeeId) resetEmployeeId.textContent = button.dataset.employeeId || '—';
            if (resetEmployeeInput) resetEmployeeInput.value = button.dataset.employeeId || '';
            resetDialog?.showModal();
        });
    });
    resetDialog?.querySelectorAll('[data-close-reset-attendance]').forEach((button) => button.addEventListener('click', closeResetDialog));
    resetDialog?.addEventListener('click', (event) => { if (event.target === resetDialog) closeResetDialog(); });
    resetDialog?.addEventListener('cancel', (event) => { event.preventDefault(); closeResetDialog(); });

    const faceDialog = document.querySelector('#admin-face-profile-dialog');
    const deleteFaceForm = document.querySelector('#admin-delete-face-form');
    const deleteFaceToggle = document.querySelector('#admin-delete-face-toggle');
    deleteFaceToggle?.addEventListener('click', () => { deleteFaceForm.hidden = false; deleteFaceToggle.hidden = true; faceDialog.classList.add('is-deleting-face'); faceDialog.scrollTop = 0; deleteFaceForm.querySelector('input[type="checkbox"]')?.focus({ preventScroll: true }); });
    document.querySelector('#admin-delete-face-cancel')?.addEventListener('click', () => { deleteFaceForm.hidden = true; deleteFaceForm.reset(); deleteFaceToggle.hidden = false; faceDialog.classList.remove('is-deleting-face'); deleteFaceToggle.focus({ preventScroll: true }); });
    const faceName = document.querySelector('#admin-face-profile-name');
    const faceId = document.querySelector('#admin-face-profile-id');
    const facePill = document.querySelector('#admin-face-profile-pill');
    const faceStateTitle = document.querySelector('#admin-face-profile-state-title');
    const faceStateCopy = document.querySelector('#admin-face-profile-state-copy');
    const faceEnrolled = document.querySelector('#admin-face-profile-enrolled');
    const faceLast = document.querySelector('#admin-face-profile-last');
    const faceCount = document.querySelector('#admin-face-profile-count');
    const faceScore = document.querySelector('#admin-face-profile-score');
    const faceHistory = document.querySelector('#admin-face-profile-history-copy');
    const closeFaceDialog = () => faceDialog?.close();
    document.querySelectorAll('[data-open-face-profile]').forEach((button) => {
        button.addEventListener('click', () => {
            const registered = button.dataset.faceStatus === 'registered';
            faceDialog.classList.remove('is-deleting-face');
            if (deleteFaceForm) { deleteFaceForm.reset(); deleteFaceForm.hidden = true; deleteFaceForm.action = button.closest('[data-delete-face-url]').dataset.deleteFaceUrl; }
            if (deleteFaceToggle) deleteFaceToggle.hidden = !registered;
            if (faceName) faceName.textContent = button.dataset.employeeName || 'Pegawai';
            if (faceId) faceId.textContent = `ID ${button.dataset.employeeId || '—'}`;
            if (facePill) { facePill.textContent = registered ? 'Terdaftar' : 'Belum terdaftar'; facePill.classList.toggle('is-registered', registered); }
            if (faceStateTitle) faceStateTitle.textContent = registered ? 'Data wajah tersedia' : 'Belum ada data wajah';
            if (faceStateCopy) faceStateCopy.textContent = registered ? 'Data referensi tersimpan dan siap dipakai untuk verifikasi absensi.' : 'Pegawai akan mendaftarkan wajah melalui kamera saat pertama masuk ke aplikasi.';
            if (faceEnrolled) faceEnrolled.textContent = button.dataset.faceEnrolledAt || '—';
            if (faceLast) faceLast.textContent = button.dataset.faceLastVerified || 'Belum diverifikasi';
            if (faceCount) faceCount.textContent = button.dataset.faceCount || '0';
            if (faceScore) faceScore.textContent = button.dataset.faceScore || '—';
            if (faceHistory) faceHistory.textContent = registered ? 'Ringkasan pemeriksaan tampil dari data profil wajah dan verifikasi absensi.' : 'Belum ada aktivitas pendaftaran atau verifikasi wajah.';
            faceDialog?.showModal();
        });
    });
    faceDialog?.querySelectorAll('[data-close-face-profile]').forEach((button) => button.addEventListener('click', closeFaceDialog));
    faceDialog?.addEventListener('click', (event) => { if (event.target === faceDialog) closeFaceDialog(); });
    faceDialog?.addEventListener('cancel', (event) => { event.preventDefault(); closeFaceDialog(); });

    const assignmentDialog = document.querySelector('#admin-employee-assignment-dialog');
    const assignmentName = document.querySelector('#admin-employee-assignment-name');
    const assignmentId = document.querySelector('#admin-employee-assignment-id');
    const assignmentInput = document.querySelector('#admin-employee-assignment-input');
    const assignmentDepartment = document.querySelector('#admin-employee-assignment-department');
    const assignmentPicker = document.querySelector('[data-employee-location-picker]');
    const assignmentMenu = assignmentPicker?.querySelector('[data-employee-location-menu]');
    const assignmentToggle = assignmentPicker?.querySelector('[data-employee-location-toggle]');
    const assignmentSummary = assignmentPicker?.querySelector('[data-employee-location-summary]');
    const assignmentSearch = assignmentPicker?.querySelector('[data-employee-location-search]');
    const assignmentOptions = assignmentPicker ? [...assignmentPicker.querySelectorAll('[data-employee-location-option]')] : [];
    const assignmentCheckboxes = assignmentPicker ? [...assignmentPicker.querySelectorAll('[data-employee-location-checkbox]')] : [];
    const assignmentPrimary = document.querySelector('[data-employee-location-primary]');
    const includeEmployeeParentOffices = () => {
        assignmentCheckboxes.forEach((checkbox) => {
            if (!checkbox.checked || checkbox.dataset.officeType !== 'kantor kas' || !checkbox.dataset.officeCode) return;
            const parent = assignmentCheckboxes.find((candidate) => candidate.dataset.officeType === 'kantor cabang' && candidate.dataset.officeCode === checkbox.dataset.branchCode);
            if (parent) parent.checked = true;
        });
    };
    const updateEmployeePrimary = (preferredId = assignmentPrimary?.value || '') => {
        if (!assignmentPrimary) return;
        const selected = assignmentCheckboxes.filter((checkbox) => checkbox.checked);
        const selectedCashOffices = selected.filter((checkbox) => checkbox.dataset.officeType === 'kantor kas');
        assignmentPrimary.replaceChildren(new Option('Pilih kantor utama', ''), ...selected.map((checkbox) => new Option(checkbox.dataset.label, checkbox.value)));
        assignmentPrimary.value = selected.some((checkbox) => checkbox.value === preferredId) ? preferredId : (selected.length === 1 ? selected[0].value : (selectedCashOffices.length === 1 ? selectedCashOffices[0].value : ''));
        assignmentPrimary.disabled = selected.length === 0;
        assignmentPrimary.required = selected.length > 0;
    };
    const closeAssignmentDialog = () => assignmentDialog?.close();
    const closeEmployeeLocationMenu = () => { if (assignmentMenu) assignmentMenu.hidden = true; assignmentToggle?.setAttribute('aria-expanded', 'false'); };
    const updateEmployeeLocationSummary = () => {
        const selected = assignmentCheckboxes.filter((checkbox) => checkbox.checked).map((checkbox) => checkbox.dataset.label);
        if (assignmentSummary) assignmentSummary.textContent = selected.length ? `${selected.length} lokasi dipilih` : 'Ikuti kantor sesuai cabang pegawai';
    };
    const filterEmployeeLocations = () => {
        const query = (assignmentSearch?.value || '').trim().toLowerCase();
        assignmentOptions.forEach((option) => {
            const selected = option.querySelector('[data-employee-location-checkbox]')?.checked;
            option.hidden = (option.dataset.legacyOffice === 'true' && !selected) || (Boolean(query) && !selected && !option.dataset.label.includes(query));
        });
    };
    assignmentToggle?.addEventListener('click', () => { assignmentMenu.hidden = !assignmentMenu.hidden; assignmentToggle.setAttribute('aria-expanded', String(!assignmentMenu.hidden)); if (!assignmentMenu.hidden) assignmentSearch?.focus(); });
    assignmentSearch?.addEventListener('input', filterEmployeeLocations);
    assignmentCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', () => { includeEmployeeParentOffices(); updateEmployeeLocationSummary(); updateEmployeePrimary(); filterEmployeeLocations(); }));
    assignmentPicker?.querySelector('[data-employee-location-reset]')?.addEventListener('click', () => { assignmentCheckboxes.forEach((checkbox) => { checkbox.checked = false; }); updateEmployeeLocationSummary(); updateEmployeePrimary(); filterEmployeeLocations(); });
    assignmentMenu?.addEventListener('click', (event) => event.stopPropagation());
    document.addEventListener('click', (event) => { if (assignmentPicker && !assignmentPicker.contains(event.target)) closeEmployeeLocationMenu(); });
    document.querySelectorAll('[data-open-employee-assignment]').forEach((button) => {
        button.addEventListener('click', () => {
            if (assignmentName) assignmentName.textContent = button.dataset.employeeName || 'Pegawai';
            if (assignmentId) assignmentId.textContent = button.dataset.employeeId || '—';
            if (assignmentInput) assignmentInput.value = button.dataset.employeeId || '';
            if (assignmentDepartment) {
                assignmentDepartment.value = button.dataset.department || '';
                assignmentDepartment.dispatchEvent(new Event('change', { bubbles: true }));
            }
            const selectedIds = new Set((button.dataset.officeIds || '').split(',').filter(Boolean));
            assignmentCheckboxes.forEach((checkbox) => { checkbox.checked = selectedIds.has(checkbox.value); });
            includeEmployeeParentOffices();
            updateEmployeePrimary(button.dataset.primaryOfficeId || '');
            if (assignmentSearch) assignmentSearch.value = '';
            filterEmployeeLocations();
            updateEmployeeLocationSummary();
            closeEmployeeLocationMenu();
            assignmentDialog?.showModal();
        });
    });
    assignmentDialog?.querySelectorAll('[data-close-employee-assignment]').forEach((button) => button.addEventListener('click', closeAssignmentDialog));
    assignmentDialog?.addEventListener('click', (event) => { if (event.target === assignmentDialog) closeAssignmentDialog(); });
    assignmentDialog?.addEventListener('cancel', (event) => { event.preventDefault(); closeAssignmentDialog(); });

    const rejectDialog = document.querySelector('#admin-reject-dialog');
    const rejectForm = document.querySelector('#admin-reject-form');
    const rejectName = document.querySelector('#admin-reject-request-name');
    const rejectMeta = document.querySelector('#admin-reject-request-meta');
    const rejectNote = document.querySelector('#admin-reject-note');
    const closeRejectDialog = () => rejectDialog?.close();

    document.querySelectorAll('[data-open-reject-request]').forEach((button) => {
        button.addEventListener('click', () => {
            if (rejectForm) rejectForm.action = button.dataset.rejectUrl || '';
            if (rejectName) rejectName.textContent = button.dataset.requestName || 'Pegawai';
            if (rejectMeta) rejectMeta.textContent = [button.dataset.requestType, button.dataset.requestDate].filter(Boolean).join(' · ') || '—';
            if (rejectNote) rejectNote.value = '';
            rejectDialog?.showModal();
            window.setTimeout(() => rejectNote?.focus(), 50);
        });
    });
    rejectDialog?.querySelectorAll('[data-close-reject-request]').forEach((button) => button.addEventListener('click', closeRejectDialog));
    rejectDialog?.addEventListener('click', (event) => { if (event.target === rejectDialog) closeRejectDialog(); });
    rejectDialog?.addEventListener('cancel', (event) => { event.preventDefault(); closeRejectDialog(); });

    const bulkApprovalDialog = document.querySelector('#admin-bulk-approval-dialog');
    const bulkApprovalCount = document.querySelector('#admin-bulk-approval-count');
    const closeBulkApprovalDialog = () => bulkApprovalDialog?.close();
    let pendingBulkApprovalForm = null;

    document.querySelectorAll('[data-approval-bulk-form]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (form.dataset.confirmed === 'true') {
                delete form.dataset.confirmed;
                const button = form.querySelector('button[type="submit"]');
                if (button) {
                    button.disabled = true;
                    button.textContent = 'Memproses…';
                }
                return;
            }

            event.preventDefault();
            pendingBulkApprovalForm = form;
            if (bulkApprovalCount) {
                bulkApprovalCount.textContent = Number(form.dataset.approvalBulkCount || 0).toLocaleString('id-ID');
            }
            bulkApprovalDialog?.showModal();
            window.setTimeout(() => bulkApprovalDialog?.querySelector('[data-confirm-bulk-approval]')?.focus(), 50);
        });
    });

    bulkApprovalDialog?.querySelectorAll('[data-close-bulk-approval]').forEach((button) => button.addEventListener('click', () => {
        pendingBulkApprovalForm = null;
        closeBulkApprovalDialog();
    }));
    bulkApprovalDialog?.querySelector('[data-confirm-bulk-approval]')?.addEventListener('click', () => {
        const form = pendingBulkApprovalForm;
        if (!form) return;
        pendingBulkApprovalForm = null;
        form.dataset.confirmed = 'true';
        closeBulkApprovalDialog();
        form.requestSubmit();
    });
    bulkApprovalDialog?.addEventListener('click', (event) => { if (event.target === bulkApprovalDialog) { pendingBulkApprovalForm = null; closeBulkApprovalDialog(); } });
    bulkApprovalDialog?.addEventListener('cancel', (event) => { event.preventDefault(); pendingBulkApprovalForm = null; closeBulkApprovalDialog(); });
})();
</script>
@endsection
