@extends('layouts.app', ['title' => 'Dashboard admin · Ruang Hadir'])

@section('content')
<section class="page-heading"><div><span class="eyebrow">DASHBOARD ADMIN</span><h1>Ringkasan kehadiran.</h1><p class="muted">Pantau absensi, radius, dan pengajuan pada satu tempat.</p></div><form class="inline-form"><input type="date" name="date" value="{{ $date->toDateString() }}"><button class="button button-secondary" type="submit">Muat ulang</button></form></section>
<section class="metric-grid">
    <div class="metric"><span>Total aktif</span><strong>{{ $summary['activeEmployees'] }}</strong></div><div class="metric"><span>Sudah masuk</span><strong>{{ $summary['checkedIn'] }}</strong></div><div class="metric"><span>Sudah pulang</span><strong>{{ $summary['checkedOut'] }}</strong></div><div class="metric"><span>Pengajuan pending</span><strong>{{ $requests->total() }}</strong></div>
</section>
<section class="card settings-card"><div><span class="eyebrow">PENGATURAN ABSENSI</span><h2>Validasi radius kantor</h2><p class="muted">{{ $geofenceEnabled ? 'Radius aktif. Absensi dibatasi oleh titik kantor dan radius masing-masing.' : 'Radius nonaktif. Lokasi tetap direkam untuk sampling koordinat.' }}</p></div><form method="post" action="{{ route('admin.geofence.toggle') }}">@csrf<input type="hidden" name="enabled" value="{{ $geofenceEnabled ? 0 : 1 }}"><button class="button {{ $geofenceEnabled ? 'button-danger' : 'button-primary' }}" type="submit">{{ $geofenceEnabled ? 'Nonaktifkan radius' : 'Aktifkan radius' }}</button></form></section>

<section class="card attendance-report-card">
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

<section class="card"><div class="card-top"><div><span class="eyebrow">PENGAJUAN</span><h2>Menunggu persetujuan</h2></div><a href="{{ route('admin.imports.create') }}" class="button button-ghost">Import data</a></div>
    <form class="filter-bar" method="get"><input type="hidden" name="date" value="{{ $date->toDateString() }}"><input name="search" value="{{ request('search') }}" placeholder="Cari nama, ID, atau alasan"><select name="type"><option value="">Semua jenis</option><option value="ATTENDANCE_ERROR" @selected(request('type') === 'ATTENDANCE_ERROR')>Koreksi absensi</option><option value="OVERNIGHT" @selected(request('type') === 'OVERNIGHT')>Lintas hari</option><option value="SAKIT" @selected(request('type') === 'SAKIT')>Izin sakit</option><option value="DINAS_LUAR" @selected(request('type') === 'DINAS_LUAR')>Dinas luar</option></select><label>Tgl absensi<input type="date" name="attendance_date" value="{{ request('attendance_date') }}"></label><label>Tgl diajukan<input type="date" name="submitted_date" value="{{ request('submitted_date') }}"></label><button class="button button-secondary" type="submit">Filter</button></form>
    <div class="request-list">
    @forelse($requests as $item)
        <article class="request-item"><div class="card-top"><div><h3>{{ $item->employee_name }}</h3><p class="muted">{{ $item->employee_id }} · {{ $item->attendance_date->format('d/m/Y') }} · {{ $item->request_type === 'ATTENDANCE_ERROR' ? 'Koreksi ' . ($item->correction_action ?: 'absensi') : $item->request_type }}</p></div><span class="status status-pending">Menunggu</span></div><p>{{ $item->reason ?: 'Tidak ada alasan.' }}</p><div class="request-actions"><form method="post" action="{{ route('admin.requests.approve', $item) }}">@csrf<button class="button button-primary" type="submit">Setujui</button></form><form method="post" action="{{ route('admin.requests.reject', $item) }}">@csrf<input name="admin_note" placeholder="Alasan penolakan" required><button class="button button-danger" type="submit">Tolak</button></form></div></article>
    @empty
        <div class="empty-state">Tidak ada pengajuan yang sesuai filter.</div>
    @endforelse
    </div>
    <div class="pagination">{{ $requests->links() }}</div>
</section>
<section class="card sampling-card">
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
@endsection
