@extends('layouts.app', ['title' => 'Dashboard admin · Ruang Hadir'])

@section('content')
@php
    $now = now(config('attendance.timezone'));
    $displayDate = $date->copy()->locale('id')->translatedFormat('l, d F Y');
    $hour = (int) $now->format('G');
    $greeting = $hour < 11 ? 'Selamat pagi' : ($hour < 15 ? 'Selamat siang' : ($hour < 18 ? 'Selamat sore' : 'Selamat malam'));
    $activeCount = (int) ($summary['activeEmployees'] ?? 0);
    $maxBucket = max(1, (int) $arrivalBuckets->max(fn (array $bucket) => $bucket['on_time'] + $bucket['late']));
    $requestLabel = static fn ($type) => match ($type) {
        'ATTENDANCE_ERROR' => 'Koreksi absensi',
        'OVERNIGHT' => 'Lintas hari',
        'SAKIT' => 'Izin sakit',
        'DINAS_LUAR' => 'Dinas',
        'CUTI' => 'Cuti',
        default => ucwords(strtolower(str_replace('_', ' ', (string) $type))),
    };
@endphp

<section class="admin-screen" id="summary">
    <section class="admin-hero">
        <div>
            <p class="admin-date">{{ $displayDate }} · {{ $greeting }}, Admin</p>
            <h1>Ikhtisar kehadiran</h1>
        </div>
        <div class="admin-hero-actions">
            <span class="admin-live"><i></i> Langsung · {{ $now->format('H.i') }}</span>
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
            <div class="admin-card-heading"><h2>Menunggu persetujuan</h2><a href="#requests">Lihat semua</a></div>
            <div class="approval-list">
                @forelse($approvalPreview as $item)
                    <div class="approval-row"><span class="initial-avatar">{{ strtoupper(mb_substr(preg_replace('/[^\pL\pN]+/u', '', (string) $item->employee_name), 0, 2)) }}</span><div class="approval-copy"><strong>{{ $item->employee_name }} · {{ $requestLabel($item->request_type) }}</strong><span>{{ $item->attendance_date?->format('d M Y') }} · {{ $item->reason ?: 'Menunggu pemeriksaan admin' }}</span></div><form method="post" action="{{ route('admin.requests.reject', $item) }}">@csrf<input type="hidden" name="admin_note" value="Ditolak dari ringkasan admin"><button class="approval-reject" type="submit" aria-label="Tolak pengajuan">×</button></form><form method="post" action="{{ route('admin.requests.approve', $item) }}">@csrf<button class="approval-approve" type="submit">Setujui</button></form></div>
                @empty
                    <p class="muted">Tidak ada pengajuan yang menunggu.</p>
                @endforelse
            </div>
        </article>
    </section>

    <section class="admin-tools">
        <form class="admin-date-form" method="get"><label for="admin-date">Tanggal laporan</label><input id="admin-date" type="date" name="date" value="{{ $date->toDateString() }}"><button class="admin-tool-button" type="submit">Muat ulang</button></form>
        <div class="admin-tool-actions"><span class="admin-radius-state"><i class="{{ $geofenceEnabled ? 'is-on' : '' }}"></i> Radius {{ $geofenceEnabled ? 'aktif' : 'nonaktif' }}</span><form method="post" action="{{ route('admin.geofence.toggle') }}">@csrf<input type="hidden" name="enabled" value="{{ $geofenceEnabled ? 0 : 1 }}"><button class="admin-tool-button" type="submit">{{ $geofenceEnabled ? 'Nonaktifkan radius' : 'Aktifkan radius' }}</button></form><a class="admin-tool-link" href="{{ route('admin.imports.create') }}">Import data</a></div>
    </section>

<section class="card attendance-report-card" id="attendance">
    <div class="card-top">
        <div><span class="eyebrow">ABSENSI HARIAN</span><h2>Rekap kehadiran</h2><p class="muted">{{ $date->translatedFormat('l, d F Y') }} · {{ $attendanceRows->total() }} pegawai tampil</p></div>
        <span class="date-chip">{{ $attendanceRows->total() }} data</span>
    </div>
    <form class="report-filter-bar" method="get">
        <input type="hidden" name="date" value="{{ $date->toDateString() }}">
        <input name="attendance_search" value="{{ request('attendance_search') }}" placeholder="Cari nama atau ID...">
        <select name="attendance_status"><option value="">Semua status</option><option value="present" @selected(request('attendance_status') === 'present')>Hadir</option><option value="complete" @selected(request('attendance_status') === 'complete')>Sudah pulang</option><option value="absent" @selected(request('attendance_status') === 'absent')>Belum absen</option></select>
        <select name="arrival"><option value="">Semua kedatangan</option><option value="on_time" @selected(request('arrival') === 'on_time')>Tepat waktu</option><option value="late" @selected(request('arrival') === 'late')>Terlambat</option><option value="correction" @selected(request('arrival') === 'correction')>Koreksi absensi</option><option value="none" @selected(request('arrival') === 'none')>Belum masuk</option></select>
        <select name="attendance_office"><option value="">Semua kantor</option>@foreach($attendanceOffices as $office)<option value="{{ $office }}" @selected(request('attendance_office') === $office)>{{ $office }}</option>@endforeach</select>
        <button class="button button-secondary" type="submit">Terapkan</button>
    </form>
    <div class="table-wrap attendance-table-wrap">
        <table class="attendance-table">
            <thead><tr><th>Pegawai</th><th>Kantor</th><th>Departemen</th><th>Status</th><th>Kedatangan</th><th>Masuk</th><th>Lokasi masuk</th><th>Pulang</th><th>Lokasi pulang</th></tr></thead>
            <tbody>
            @forelse($attendanceRows as $row)
                @php($user = $row['user'])
                <tr>
                    <td><strong>{{ $user->name }}</strong><small>{{ $user->employee_id }}</small></td>
                    <td>{{ $row['office_name'] }}</td>
                    <td>{{ $user->department ?: '—' }}</td>
                    <td><span class="status {{ $row['status'] === 'absent' ? 'status-rejected' : ($row['status'] === 'complete' ? 'status-approved' : 'status-info') }}">{{ $row['status'] === 'absent' ? 'Belum absen' : 'Hadir' }}</span></td>
                    <td><span class="status {{ $row['arrival'] === 'late' ? 'status-pending' : ($row['arrival'] === 'correction' ? 'status-rejected' : ($row['arrival'] === 'none' ? 'status-rejected' : 'status-info')) }}">{{ match($row['arrival']) { 'late' => 'Terlambat', 'correction' => 'Koreksi absensi', 'on_time' => 'Tepat waktu', default => '—' } }}</span></td>
                    <td>{{ $row['check_in']?->logged_at?->format('H:i') ?: '—' }}</td>
                    <td>@if($row['check_in']?->latitude !== null && $row['check_in']?->longitude !== null)<a class="location-link" href="https://www.google.com/maps?q={{ $row['check_in']->latitude }},{{ $row['check_in']->longitude }}" target="_blank" rel="noopener">Lihat peta ↗</a>@else—@endif</td>
                    <td>{{ $row['check_out']?->logged_at?->format('H:i') ?: '—' }}</td>
                    <td>@if($row['check_out']?->latitude !== null && $row['check_out']?->longitude !== null)<a class="location-link" href="https://www.google.com/maps?q={{ $row['check_out']->latitude }},{{ $row['check_out']->longitude }}" target="_blank" rel="noopener">Lihat peta ↗</a>@else—@endif</td>
                </tr>
            @empty
                <tr><td colspan="9" class="empty-state">Tidak ada data absensi yang sesuai filter.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($attendanceRows->hasPages())<div class="pagination">{{ $attendanceRows->links() }}</div>@endif
</section>

<section class="card" id="requests"><div class="card-top"><div><span class="eyebrow">PENGAJUAN</span><h2>Menunggu persetujuan</h2></div><a href="{{ route('admin.imports.create') }}" class="button button-ghost">Import data</a></div>
    <form class="filter-bar request-filter-bar" method="get"><input type="hidden" name="date" value="{{ $date->toDateString() }}"><input name="search" value="{{ request('search') }}" placeholder="Cari nama, ID, atau alasan"><select name="type"><option value="">Semua jenis</option><option value="ATTENDANCE_ERROR" @selected(request('type') === 'ATTENDANCE_ERROR')>Koreksi absensi</option><option value="OVERNIGHT" @selected(request('type') === 'OVERNIGHT')>Lintas hari</option><option value="SAKIT" @selected(request('type') === 'SAKIT')>Izin sakit</option><option value="DINAS_LUAR" @selected(request('type') === 'DINAS_LUAR')>Dinas</option></select><label>Tgl absensi<input type="date" name="attendance_date" value="{{ request('attendance_date') }}"></label><label>Tgl diajukan<input type="date" name="submitted_date" value="{{ request('submitted_date') }}"></label><button class="button button-secondary" type="submit">Terapkan filter</button></form>
    <div class="request-list">
    @forelse($requests as $item)
        <article class="request-item"><div class="card-top"><div><h3>{{ $item->employee_name }}</h3><p class="muted">{{ $item->employee_id }} · {{ $item->attendance_date->format('d/m/Y') }} · {{ $item->request_type === 'ATTENDANCE_ERROR' ? 'Koreksi ' . ($item->correction_action ?: 'absensi') : $item->request_type }}</p></div><span class="status status-pending">Menunggu</span></div><p>{{ $item->reason ?: 'Tidak ada alasan.' }}</p><div class="request-actions"><form method="post" action="{{ route('admin.requests.approve', $item) }}">@csrf<button class="button button-primary" type="submit">Setujui</button></form><form method="post" action="{{ route('admin.requests.reject', $item) }}">@csrf<input name="admin_note" placeholder="Alasan penolakan" required><button class="button button-danger" type="submit">Tolak</button></form></div></article>
    @empty
        <div class="empty-state">Tidak ada pengajuan yang sesuai filter.</div>
    @endforelse
    </div>
    <div class="pagination">{{ $requests->links() }}</div>
</section>
<section class="card sampling-card" id="sampling">
    <div class="card-top"><div><span class="eyebrow">KOREKSI KOORDINAT</span><h2>Rekap sampling koordinat kantor</h2><p class="muted">Menggabungkan koordinat dari absensi historis dan GeofenceLogs. Rekomendasi tetap perlu diverifikasi admin sebelum titik resmi diubah.</p></div><span class="date-chip">{{ $samplingRows->total() }} kantor</span></div>
    <form class="report-filter-bar sampling-filter-bar" method="get">
        <input name="sampling_search" value="{{ request('sampling_search') }}" placeholder="Cari nama kantor...">
        <select name="sampling_status"><option value="">Semua status</option><option value="Kandidat koordinat" @selected(request('sampling_status') === 'Kandidat koordinat')>Kandidat koordinat</option><option value="Perlu verifikasi" @selected(request('sampling_status') === 'Perlu verifikasi')>Perlu verifikasi</option><option value="Data belum cukup" @selected(request('sampling_status') === 'Data belum cukup')>Data belum cukup</option><option value="Sesuai" @selected(request('sampling_status') === 'Sesuai')>Sesuai</option></select>
        <button class="button button-secondary" type="submit">Terapkan</button>
    </form>
    <div class="table-wrap sampling-table-wrap">
        <table class="sampling-table">
            <thead><tr><th>Kantor</th><th>Koordinat resmi</th><th>Rekomendasi</th><th>Selisih</th><th>Sampel / pegawai</th><th>Cluster</th><th>Sebaran</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($samplingRows as $row)
                <tr>
                    <td><strong>{{ $row['office_name'] }}</strong><small>Terakhir {{ $row['sampled_at']?->format('d/m/Y H:i:s') ?: '—' }}</small></td>
                    <td>{{ $row['official_latitude'] !== null ? number_format((float) $row['official_latitude'], 6, '.', '') . ', ' . number_format((float) $row['official_longitude'], 6, '.', '') : '—' }}</td>
                    <td><a class="location-link" href="https://www.google.com/maps?q={{ $row['recommended_latitude'] }},{{ $row['recommended_longitude'] }}" target="_blank" rel="noopener">{{ number_format($row['recommended_latitude'], 6, '.', '') }}, {{ number_format($row['recommended_longitude'], 6, '.', '') }} ↗</a></td>
                    <td><strong>{{ $row['difference_m'] !== null ? number_format($row['difference_m'], 0, ',', '.') . ' m' : '—' }}</strong></td>
                    <td>{{ $row['sample_count'] }} / {{ $row['employee_count'] }}<small>di luar radius: {{ $row['outside_radius_count'] }}</small></td>
                    <td>{{ $row['cluster_sample_count'] }} sampel / {{ $row['cluster_employee_count'] }} pegawai<small>di luar cluster: {{ $row['outlier_count'] }}</small></td>
                    <td>{{ number_format($row['spread_m'], 0, ',', '.') }} m</td>
                    <td><span class="status {{ $row['status'] === 'Kandidat koordinat' ? 'status-approved' : ($row['status'] === 'Sesuai' ? 'status-info' : 'status-pending') }}">{{ $row['status'] }}</span></td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty-state">Belum ada koordinat yang bisa direkap.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($samplingRows->hasPages())<div class="pagination">{{ $samplingRows->links() }}</div>@endif
</section>
<section class="card"><div class="card-top"><h2>Log lokasi terbaru</h2><span class="muted">20 terakhir</span></div><div class="table-wrap"><table><thead><tr><th>Waktu</th><th>Pegawai</th><th>Aksi</th><th>Kantor</th><th>Jarak</th><th>Status</th></tr></thead><tbody>@forelse($geofenceLogs as $log)<tr><td>{{ $log->logged_at->format('d/m/Y H:i:s') }}</td><td>{{ $log->employee_id }}</td><td>{{ $log->expected_action }}</td><td>{{ $log->office_name ?: 'Belum terpetakan' }}</td><td>{{ $log->distance_m ? number_format($log->distance_m, 1, ',', '.') . ' m' : '—' }}</td><td>{{ $log->status }}</td></tr>@empty<tr><td colspan="6" class="muted">Belum ada log.</td></tr>@endforelse</tbody></table></div></section>
</section>
@endsection
