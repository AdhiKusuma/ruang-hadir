@extends('layouts.app', ['title' => 'Dashboard admin · Ruang Hadir'])

@section('content')
@php
    $requestLabel = static fn ($type) => match ($type) {
        'ATTENDANCE_ERROR' => 'Koreksi absensi',
        'OVERNIGHT' => 'Lintas hari',
        'SAKIT' => 'Izin sakit',
        'DINAS_LUAR' => 'Dinas',
        'CUTI' => 'Cuti',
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
                    <div class="activity-row"><span class="initial-avatar">{{ $activityInitials ?: '—' }}</span><div class="activity-person"><strong>{{ $activityName }}</strong><span>{{ $activity->department ?: 'Pegawai' }} · {{ $activity->office?->office_name ?: 'Kantor terkait' }}</span></div>@if($lateBy > 0)<em>{{ $formatLateDuration($lateBy) }}</em>@endif<span class="activity-time">{{ $activity->logged_at?->format('H.i') ?: '—' }}</span></div>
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

@if(($activeAdminTab ?? 'summary') === 'reports')
<section class="admin-panel is-active" id="reports" data-admin-panel="reports" aria-label="Monitoring kantor">
    <div class="admin-hero">
        <div>
            <p class="admin-date">{{ $samplingRows->total() }} kantor dipantau</p>
            <h1>Monitoring kantor</h1>
        </div>
        <div class="admin-hero-actions">
            <a class="admin-export" href="{{ route('admin.offices') }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v18M3 12h18"/></svg>
                <span>Kelola kantor</span>
            </a>
        </div>
    </div>

    <article class="admin-card admin-monitor-card">
        <div class="admin-card-heading">
            <div><span class="eyebrow">KOREKSI KOORDINAT</span><h2>Monitoring titik kantor</h2></div>
            <span>{{ $samplingRows->total() }} lokasi</span>
        </div>
        <p class="admin-card-description">Bandingkan koordinat resmi dengan sampel lokasi absensi sebelum memperbarui titik kantor.</p>
        <form class="admin-monitor-filters" method="get">
            <input name="sampling_search" value="{{ request('sampling_search') }}" placeholder="Cari nama kantor..." aria-label="Cari nama kantor">
            <select name="sampling_status" aria-label="Filter status"><option value="">Semua status</option><option value="Kandidat koordinat" @selected(request('sampling_status') === 'Kandidat koordinat')>Kandidat koordinat</option><option value="Perlu verifikasi" @selected(request('sampling_status') === 'Perlu verifikasi')>Perlu verifikasi</option><option value="Data belum cukup" @selected(request('sampling_status') === 'Data belum cukup')>Data belum cukup</option><option value="Sesuai" @selected(request('sampling_status') === 'Sesuai')>Sesuai</option></select>
            <button class="admin-filter-button" type="submit">Terapkan</button>
        </form>
        <div class="admin-monitor-list">
        @forelse($samplingRows as $row)
            <div class="admin-monitor-row">
                <span class="admin-monitor-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg></span>
                <div class="admin-monitor-copy">
                    <strong>{{ $row['office_name'] }}</strong>
                    <span>Resmi: {{ $row['official_latitude'] !== null ? number_format((float) $row['official_latitude'], 6, '.', '') . ', ' . number_format((float) $row['official_longitude'], 6, '.', '') : 'belum diisi' }}</span>
                </div>
                <div class="admin-monitor-stats">
                    <span>Selisih <b>{{ $row['difference_m'] !== null ? number_format($row['difference_m'], 0, ',', '.') . ' m' : '—' }}</b></span>
                    <span>Sampel <b>{{ $row['sample_count'] }} / {{ $row['employee_count'] }}</b></span>
                </div>
                <span class="status {{ $row['status'] === 'Kandidat koordinat' ? 'status-approved' : ($row['status'] === 'Sesuai' ? 'status-info' : 'status-pending') }}">{{ $row['status'] }}</span>
                @if($row['recommended_latitude'] !== null && $row['recommended_longitude'] !== null)
                    <a class="admin-monitor-link" href="https://www.google.com/maps?q={{ $row['recommended_latitude'] }},{{ $row['recommended_longitude'] }}" target="_blank" rel="noopener">Peta ↗</a>
                @endif
            </div>
        @empty
            <div class="admin-monitor-empty">Belum ada koordinat yang bisa dimonitor.</div>
        @endforelse
        </div>
        @if($samplingRows->hasPages())<div class="pagination">{{ $samplingRows->links() }}</div>@endif
    </article>

</section>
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
        <form class="admin-directory-toolbar admin-employee-toolbar" method="get" action="{{ route('admin.employees') }}">
            <div class="admin-directory-toolbar-main">
                <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                <input class="admin-directory-search" name="employee_search" type="search" value="{{ $employeeSearch }}" placeholder="Cari nama atau NIP" aria-label="Cari pegawai" autocomplete="off">
                <div class="admin-office-combobox" data-office-combobox>
                    <input class="admin-directory-office-search" name="employee_office" type="search" value="{{ $employeeOfficeValue }}" placeholder="Cari kantor atau cabang" aria-label="Cari kantor atau cabang" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="admin-employee-office-options">
                    <button class="admin-office-combobox-toggle" type="button" data-office-combobox-toggle aria-label="Buka daftar kantor" aria-expanded="false">⌄</button>
                    <div class="admin-office-options" id="admin-employee-office-options" data-office-combobox-menu role="listbox" hidden>
                    @foreach($employeeOfficeOptions as $officeName)
                            <button type="button" class="admin-office-option" data-office-option data-value="{{ $officeName }}" role="option">{{ $officeName }}</button>
                    @endforeach
                    </div>
                </div>
            </div>
            <div class="admin-directory-toolbar-side">
                <div class="admin-directory-filter" role="group" aria-label="Filter status pegawai">
                    <a href="{{ $employeeAllUrl }}" aria-current="{{ $employeeStatus === '' ? 'page' : 'false' }}">Semua</a>
                    <a href="{{ $employeeFilterUrl('ok') }}" aria-current="{{ $employeeStatus === 'ok' ? 'page' : 'false' }}">Tepat</a>
                    <a href="{{ $employeeFilterUrl('late') }}" aria-current="{{ $employeeStatus === 'late' ? 'page' : 'false' }}">Terlambat</a>
                    <a href="{{ $employeeFilterUrl('leave') }}" aria-current="{{ $employeeStatus === 'leave' ? 'page' : 'false' }}">Izin</a>
                    <a href="{{ $employeeFilterUrl('off') }}" aria-current="{{ $employeeStatus === 'off' ? 'page' : 'false' }}">Libur</a>
                    <a href="{{ $employeeFilterUrl('none') }}" aria-current="{{ $employeeStatus === 'none' ? 'page' : 'false' }}">Belum</a>
                </div>
                <div class="admin-directory-toolbar-actions">
                    <label class="admin-page-size"><span>Per halaman</span>
                        <select name="employee_per_page" aria-label="Jumlah pegawai per halaman">
                            @foreach([25, 50, 100, 200] as $pageSize)
                                <option value="{{ $pageSize }}" @selected($employeePerPage === $pageSize)>{{ $pageSize }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="admin-filter-button" type="submit">Terapkan</button>
                </div>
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
            <table class="admin-directory-table">
                <thead><tr><th>Pegawai</th><th>Masuk</th><th>Pulang</th><th>Status</th><th>Unit</th><th>Lokasi</th><th>Aksi</th></tr></thead>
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
                    @endphp
                    <tr data-admin-employee data-name="{{ strtolower($employeeName) }}" data-employee-id="{{ strtolower($employeeId) }}" data-office="{{ strtolower(trim((string) $row['office_name'])) }}" data-status="{{ $employeeFilter }}">
                        <td><div class="admin-person"><span class="admin-avatar" aria-hidden="true">{{ strtoupper($initials ?: '—') }}</span><div><b>{{ $employeeName }}</b><span>{{ $employeeId }}</span></div></div></td>
                        <td class="{{ $row['check_in'] ? '' : 'muted' }}">{{ $row['check_in']?->logged_at?->format('H.i') ?: '—' }}</td>
                        <td class="{{ $row['check_out'] ? '' : 'muted' }}">{{ $row['check_out']?->logged_at?->format('H.i') ?: '—' }}</td>
                        <td>
                            @if($employeeFilter === 'leave')
                                <span class="admin-directory-status admin-directory-status-leave">Izin</span>
                            @elseif($employeeFilter === 'late')
                                <span class="admin-directory-status admin-directory-status-late">{{ $formatLateDuration($lateMinutes) }}</span>
                            @elseif($employeeFilter === 'off')
                                <span class="admin-directory-status admin-directory-status-info">Hari libur</span>
                            @elseif($employeeFilter === 'none')
                                <span class="admin-directory-status admin-directory-status-none">Belum absen</span>
                            @else
                                <span class="admin-directory-status admin-directory-status-ok">Tepat waktu</span>
                            @endif
                        </td>
                        <td class="muted">{{ $user->department ?: '—' }}</td>
                        <td class="muted">{{ $row['office_name'] }}</td>
                        <td><div class="admin-employee-actions">
                            <button class="admin-employee-action-button is-danger" type="button" data-open-reset-attendance data-employee-id="{{ $employeeId }}" data-employee-name="{{ $employeeName }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3m-9 0 1 13h10l1-13M10 11v5m4-5v5"/></svg>
                                <span>Reset</span>
                            </button>
                        </div></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="admin-directory-empty">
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

@endif

@if(($activeAdminTab ?? 'summary') === 'approvals')
<section class="admin-panel {{ ($activeAdminTab ?? 'summary') === 'approvals' ? 'is-active' : '' }}" id="approvals" data-admin-panel="approvals" aria-label="Persetujuan">
    <div class="admin-hero">
        <div>
            <p class="admin-date">{{ $pendingCount ? $pendingCount . ' pengajuan menunggu tinjauan Anda' : 'Tidak ada antrean' }}</p>
            <h1>Persetujuan</h1>
        </div>
    </div>

    <article class="admin-card admin-approval-card">
        @php
            $approvalTabs = [
                ['key' => '', 'label' => 'Semua', 'count' => $approvalCounts['all'] ?? $pendingCount],
                ['key' => 'ATTENDANCE_ERROR', 'label' => 'Koreksi absensi', 'count' => $approvalCounts['ATTENDANCE_ERROR'] ?? 0],
                ['key' => 'OVERNIGHT', 'label' => 'Lintas hari', 'count' => $approvalCounts['OVERNIGHT'] ?? 0],
                ['key' => 'SAKIT', 'label' => 'Izin', 'count' => $approvalCounts['SAKIT'] ?? 0],
                ['key' => 'CUTI', 'label' => 'Cuti', 'count' => $approvalCounts['CUTI'] ?? 0],
                ['key' => 'DINAS_LUAR', 'label' => 'Dinas', 'count' => $approvalCounts['DINAS_LUAR'] ?? 0],
            ];
            foreach (($approvalLeaveTypes ?? collect()) as $leaveType) {
                $approvalTabs[] = [
                    'key' => $leaveType->code,
                    'label' => $leaveType->name,
                    'count' => $approvalCounts[$leaveType->code] ?? 0,
                ];
            }
        @endphp
        <div class="admin-approval-toolbar">
            <div class="admin-directory-filter admin-approval-filter" role="tablist" aria-label="Kategori pengajuan">
                @foreach($approvalTabs as $tab)
                    <a class="{{ ($approvalType ?? '') === $tab['key'] ? 'is-active' : '' }}" href="{{ $tab['key'] ? route('admin.approvals', ['approval_type' => $tab['key']]) : route('admin.approvals') }}" role="tab" aria-selected="{{ ($approvalType ?? '') === $tab['key'] ? 'true' : 'false' }}">
                        {{ $tab['label'] }}
                        @if($tab['count'] > 0)<span class="approval-tab-count">{{ $tab['count'] }}</span>@endif
                    </a>
                @endforeach
            </div>
        </div>
        <div class="admin-approval-list">
        @forelse($requests as $item)
            @php
                $approvalName = trim((string) $item->employee_name);
                $approvalParts = preg_split('/\s+/', $approvalName, -1, PREG_SPLIT_NO_EMPTY);
                $approvalInitials = collect($approvalParts)->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
                $approvalType = $requestLabel($item->request_type);
                $approvalReason = trim((string) ($item->reason ?: 'Menunggu pemeriksaan admin'));
            @endphp
            <div class="admin-approval-row">
                <span class="admin-avatar" aria-hidden="true">{{ strtoupper($approvalInitials ?: '—') }}</span>
                <div class="admin-approval-copy"><b>{{ $approvalName }} · {{ $approvalType }}</b><span>{{ $item->attendance_date?->locale('id')->translatedFormat('d M Y') }} · {{ $approvalReason }}</span>@if($item->attachment_path)<a class="admin-approval-attachment" href="{{ route('admin.requests.attachment', $item) }}">Lihat lampiran</a>@endif</div>
                <div class="admin-approval-actions">
                    <button class="admin-approval-reject" type="button" data-open-reject-request data-reject-url="{{ route('admin.requests.reject', $item) }}" data-request-name="{{ $approvalName }}" data-request-type="{{ $approvalType }}" data-request-date="{{ $item->attendance_date?->format('d/m/Y') }}" aria-label="Tolak {{ $approvalType }} {{ $approvalName }}">×</button>
                    <form method="post" action="{{ route('admin.requests.approve', $item) }}">@csrf<button class="admin-approval-approve" type="submit">Setujui</button></form>
                </div>
            </div>
        @empty
            <p class="admin-approval-empty">Semua pengajuan sudah ditinjau.</p>
        @endforelse
        </div>
        @if($requests->hasPages())<div class="pagination">{{ $requests->links() }}</div>@endif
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
})();
</script>
@endsection
