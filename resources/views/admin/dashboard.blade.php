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
    @endphp
    <section class="admin-hero">
        <div>
            <p class="admin-date">{{ $displayDate }} · {{ $greeting }}, Admin</p>
            <h1>Ikhtisar kehadiran</h1>
        </div>
        <div class="admin-hero-actions">
            <span class="admin-live"><i></i> Langsung · {{ $now->format('H.i') }}</span>
            <div class="admin-radius-inline">
                <span class="admin-radius-state"><i class="{{ $geofenceEnabled ? 'is-on' : '' }}"></i> Radius {{ $geofenceEnabled ? 'aktif' : 'nonaktif' }}</span>
                <form method="post" action="{{ route('admin.geofence.toggle') }}">
                    @csrf
                    <input type="hidden" name="enabled" value="{{ $geofenceEnabled ? 0 : 1 }}">
                    <button class="admin-tool-button" type="submit">{{ $geofenceEnabled ? 'Nonaktifkan' : 'Aktifkan radius' }}</button>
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
            <p>Rata-rata +{{ $dashboardStats['average_late_minutes'] }} menit</p>
        </article>
        <article class="admin-metric">
            <div class="admin-metric-label"><i class="metric-dot dot-blue"></i> Izin &amp; cuti</div>
            <div class="admin-metric-value">{{ $dashboardStats['leave'] }}</div>
            <p>Sudah disetujui</p>
        </article>
        <article class="admin-metric">
            <div class="admin-metric-label"><i class="metric-dot dot-gray"></i> Belum absen</div>
            <div class="admin-metric-value">{{ $dashboardStats['absent'] }}</div>
            <p>Ditandai alpa pukul 10.00</p>
        </article>
    </section>

    <section class="admin-chart-grid">
        <article class="admin-card arrival-card">
            <div class="admin-card-heading"><h2>Arus kedatangan</h2><span>Per 10 menit · jam masuk {{ $schedule['start'] ?? config('attendance.default_clock_in') }}</span></div>
            <div class="arrival-chart" aria-label="Grafik arus kedatangan">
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
        </article>

        <article class="admin-card unit-card">
            <div class="admin-card-heading"><h2>Kehadiran per unit</h2><span>Hari ini</span></div>
            <div class="unit-list">
                @forelse($unitRows as $unit)
                    <div class="unit-row"><span class="unit-name">{{ $unit['name'] }}</span><div class="unit-progress"><i class="unit-on-time" style="width: {{ $unit['on_time_percentage'] }}%"></i><i class="unit-late" style="width: {{ $unit['late_percentage'] }}%"></i></div><strong>{{ $unit['percentage'] }}%</strong></div>
                @empty
                    <p class="muted">Belum ada data kehadiran.</p>
                @endforelse
            </div>
        </article>
    </section>

    <section class="admin-lower-grid">
        <article class="admin-card activity-card">
            <div class="admin-card-heading"><h2>Aktivitas langsung</h2><span>Diperbarui {{ $now->format('H.i.s') }}</span></div>
            <div class="activity-list">
                @forelse($activityRows as $activity)
                    @php
                        $activityName = trim((string) $activity->employee_name);
                        $activityInitials = strtoupper(mb_substr(preg_replace('/[^\pL\pN]+/u', '', $activityName), 0, 2));
                        $lateFrom = $date->copy()->setTime(8, 0);
                        $lateBy = $activity->logged_at && $activity->logged_at->greaterThan($lateFrom) ? $lateFrom->diffInMinutes($activity->logged_at) : 0;
                    @endphp
                    <div class="activity-row"><span class="initial-avatar">{{ $activityInitials ?: '—' }}</span><div class="activity-person"><strong>{{ $activityName }}</strong><span>{{ $activity->department ?: 'Pegawai' }} · {{ $activity->office?->office_name ?: 'Kantor terkait' }}</span></div>@if($lateBy > 0)<em>+{{ $lateBy }} mnt</em>@endif<span class="activity-time">{{ $activity->logged_at?->format('H.i') ?: '—' }}</span></div>
                @empty
                    <p class="muted">Belum ada aktivitas masuk hari ini.</p>
                @endforelse
            </div>
        </article>

        <article class="admin-card approval-card">
            <div class="admin-card-heading"><h2>Menunggu persetujuan</h2><a href="{{ route('admin.approvals') }}">Lihat semua</a></div>
            <div class="approval-list">
                @forelse($approvalPreview as $item)
                    <div class="approval-row"><span class="initial-avatar">{{ strtoupper(mb_substr(preg_replace('/[^\pL\pN]+/u', '', (string) $item->employee_name), 0, 2)) }}</span><div class="approval-copy"><strong>{{ $item->employee_name }} · {{ $requestLabel($item->request_type) }}</strong><span>{{ $item->attendance_date?->format('d M Y') }} · {{ $item->reason ?: 'Menunggu pemeriksaan admin' }}</span></div><form method="post" action="{{ route('admin.requests.reject', $item) }}">@csrf<input type="hidden" name="admin_note" value="Ditolak dari ringkasan admin"><button class="approval-reject" type="submit" aria-label="Tolak pengajuan">×</button></form><form method="post" action="{{ route('admin.requests.approve', $item) }}">@csrf<button class="approval-approve" type="submit">Setujui</button></form></div>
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
            <p class="admin-date">{{ $employeeRows->count() }} pegawai · {{ $employeeUnitCount }} unit kerja</p>
            <h1>Pegawai</h1>
        </div>
    </div>

    <article class="admin-card admin-directory-card">
        <div class="admin-directory-toolbar">
            <input class="admin-directory-search" id="admin-employee-search" type="search" placeholder="Cari nama atau NIP" aria-label="Cari pegawai" autocomplete="off">
            <div class="admin-directory-filter" id="admin-employee-filter" role="group" aria-label="Filter status pegawai">
                <button type="button" data-filter="all" aria-pressed="true">Semua</button>
                <button type="button" data-filter="ok" aria-pressed="false">Tepat</button>
                <button type="button" data-filter="late" aria-pressed="false">Terlambat</button>
                <button type="button" data-filter="leave" aria-pressed="false">Izin</button>
                <button type="button" data-filter="none" aria-pressed="false">Belum</button>
            </div>
        </div>
        <p class="admin-directory-count" id="admin-employee-count">{{ $employeeRows->count() }} pegawai ditampilkan</p>
        <div class="admin-directory-table-wrap">
            <table class="admin-directory-table">
                <thead><tr><th>Pegawai</th><th>Masuk</th><th>Status</th><th>Unit</th><th>Lokasi</th></tr></thead>
                <tbody id="admin-employee-body">
                @forelse($employeeRows as $row)
                    @php
                        $user = $row['user'];
                        $employeeId = (string) $user->employee_id;
                        $employeeName = trim((string) $user->name);
                        $nameParts = preg_split('/\s+/', $employeeName, -1, PREG_SPLIT_NO_EMPTY);
                        $initials = collect($nameParts)->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
                        $hasApprovedLeave = in_array($employeeId, $approvedLeaveEmployeeIds, true);
                        $employeeFilter = $hasApprovedLeave ? 'leave' : ($row['arrival'] === 'late' ? 'late' : ($row['arrival'] === 'none' ? 'none' : 'ok'));
                        $lateFrom = $date->copy()->setTimeFromTimeString($schedule['start'] ?? config('attendance.default_clock_in'));
                        $lateMinutes = $employeeFilter === 'late' && $row['check_in']?->logged_at ? $lateFrom->diffInMinutes($row['check_in']->logged_at) : 0;
                    @endphp
                    <tr data-admin-employee data-name="{{ strtolower($employeeName) }}" data-employee-id="{{ strtolower($employeeId) }}" data-status="{{ $employeeFilter }}">
                        <td><div class="admin-person"><span class="admin-avatar" aria-hidden="true">{{ strtoupper($initials ?: '—') }}</span><div><b>{{ $employeeName }}</b><span>{{ $employeeId }}</span></div></div></td>
                        <td class="{{ $row['check_in'] ? '' : 'muted' }}">{{ $row['check_in']?->logged_at?->format('H.i') ?: '—' }}</td>
                        <td>
                            @if($employeeFilter === 'leave')
                                <span class="admin-directory-status admin-directory-status-leave">Izin</span>
                            @elseif($employeeFilter === 'late')
                                <span class="admin-directory-status admin-directory-status-late">+{{ $lateMinutes }} mnt</span>
                            @elseif($employeeFilter === 'none')
                                <span class="admin-directory-status admin-directory-status-none">Belum absen</span>
                            @else
                                <span class="admin-directory-status admin-directory-status-ok">Tepat waktu</span>
                            @endif
                        </td>
                        <td class="muted">{{ $user->department ?: '—' }}</td>
                        <td class="muted">{{ $row['office_name'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="admin-directory-empty">Tidak ada pegawai yang cocok.</td></tr>
                @endforelse
                </tbody>
            </table>
            <p class="admin-directory-empty" id="admin-employee-empty" hidden>Tidak ada pegawai yang cocok.</p>
        </div>
    </article>
</section>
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
                <div class="admin-approval-copy"><b>{{ $approvalName }} · {{ $approvalType }}</b><span>{{ $item->attendance_date?->locale('id')->translatedFormat('d M Y') }} · {{ $approvalReason }}</span></div>
                <div class="admin-approval-actions">
                    <form method="post" action="{{ route('admin.requests.reject', $item) }}">@csrf<input type="hidden" name="admin_note" value="Ditolak dari halaman persetujuan"><button class="admin-approval-reject" type="submit" aria-label="Tolak {{ $approvalType }} {{ $approvalName }}">×</button></form>
                    <form method="post" action="{{ route('admin.requests.approve', $item) }}">@csrf<button class="admin-approval-approve" type="submit">Setujui</button></form>
                </div>
            </div>
        @empty
            <p class="admin-approval-empty">Semua pengajuan sudah ditinjau.</p>
        @endforelse
        </div>
    </article>
    @if($requests->hasPages())<div class="pagination">{{ $requests->links() }}</div>@endif
</section>
@endif
</section>

<script>
(() => {
    const search = document.querySelector('#admin-employee-search');
    const filter = document.querySelector('#admin-employee-filter');
    const count = document.querySelector('#admin-employee-count');
    const empty = document.querySelector('#admin-employee-empty');
    const rows = [...document.querySelectorAll('[data-admin-employee]')];
    let activeFilter = 'all';

    const renderEmployees = () => {
        const query = search?.value.trim().toLowerCase() || '';
        let visible = 0;
        rows.forEach((row) => {
            const matchesQuery = !query || `${row.dataset.name} ${row.dataset.employeeId}`.includes(query);
            const matchesFilter = activeFilter === 'all' || row.dataset.status === activeFilter;
            const show = matchesQuery && matchesFilter;
            row.hidden = !show;
            if (show) visible += 1;
        });
        if (count) count.textContent = `${visible} pegawai ditampilkan`;
        if (empty) empty.hidden = visible > 0;
    };

    search?.addEventListener('input', renderEmployees);
    filter?.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-filter]');
        if (!button) return;
        activeFilter = button.dataset.filter;
        filter.querySelectorAll('button').forEach((item) => item.setAttribute('aria-pressed', String(item === button)));
        renderEmployees();
    });
})();
</script>
@endsection
