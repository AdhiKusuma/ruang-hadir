@extends('layouts.app', ['title' => 'Portal pegawai · Ruang Hadir'])

@section('content')
<section class="page-heading">
    <div>
        <span class="eyebrow">PORTAL PEGAWAI</span>
        <h1>Selamat datang, {{ $state['check_in']?->employee_name ?: auth()->user()->name }}.</h1>
        <p class="muted">{{ auth()->user()->employee_id }} · {{ auth()->user()->branch ?: 'Kantor belum dipetakan' }}</p>
    </div>
    <div class="date-chip">{{ \Carbon\Carbon::parse($state['date'])->translatedFormat('d F Y') }}</div>
</section>

<section class="grid-2">
    <div class="card attendance-card">
        <div class="card-top"><div><span class="eyebrow">MULAI HARI KERJA</span><h2>Absensi masuk</h2></div><span class="status {{ $state['check_in'] ? 'status-ok' : 'status-pending' }}">{{ $state['check_in'] ? 'Tercatat' : 'Belum tercatat' }}</span></div>
        <p class="muted">Absensi masuk dapat dilakukan kapan saja pada tanggal kerja ini. Status terlambat dihitung dari jam 07.45 WIB.</p>
        <p class="big-time">{{ $state['check_in']?->logged_at?->format('H:i') ?: '—' }}</p>
        <button class="button button-primary button-wide js-attendance" data-action="CHECK_IN" {{ $state['check_in'] ? 'disabled' : '' }}>Absen masuk</button>
    </div>
    <div class="card attendance-card">
        <div class="card-top"><div><span class="eyebrow">AKHIRI HARI KERJA</span><h2>Absensi pulang</h2></div><span class="status {{ $state['check_out'] ? 'status-ok' : 'status-pending' }}">{{ $state['check_out'] ? 'Tercatat' : 'Belum tercatat' }}</span></div>
        <p class="muted">Absensi pulang fleksibel dan tidak mensyaratkan clock in terlebih dahulu. Mendukung shift malam.</p>
        <p class="big-time">{{ $state['check_out']?->logged_at?->format('H:i') ?: '—' }}</p>
        <button class="button button-primary button-wide js-attendance" data-action="CHECK_OUT" {{ $state['check_out'] ? 'disabled' : '' }}>Absen pulang</button>
    </div>
</section>

<form id="attendance-form" method="post" action="{{ route('attendance.store') }}" hidden>
    @csrf
    <input name="action" id="attendance-action">
    <input name="latitude" id="attendance-latitude">
    <input name="longitude" id="attendance-longitude">
    <input name="accuracy_m" id="attendance-accuracy">
</form>

<section class="card request-card">
    <div class="card-top"><div><span class="eyebrow">SELF-ASSESSMENT</span><h2>Ajukan koreksi absensi</h2></div><span class="status status-info">{{ $geofenceEnabled ? 'Radius ' . $radius . ' m' : 'Radius nonaktif' }}</span></div>
    <p class="muted">Jika lokasi sudah benar tetapi absensi gagal tercatat, kirim tanggal, bagian yang dikoreksi, jam, dan alasan.</p>
    <form method="post" action="{{ route('employee.requests.correction') }}" enctype="multipart/form-data" class="stack-md">
        @csrf
        <div class="form-grid">
            <label>Tanggal absensi<input type="date" name="attendance_date" value="{{ now(config('attendance.timezone'))->toDateString() }}" required></label>
            <label>Bagian yang dikoreksi<select name="correction_action" id="correction-action" required><option value="CHECK_IN">Clock in</option><option value="CHECK_OUT">Clock out</option><option value="BOTH">Clock in dan clock out</option></select></label>
            <label id="time-in-field">Jam clock in<input type="time" name="correction_time_in" value="07:45"></label>
            <label id="time-out-field">Jam clock out<input type="time" name="correction_time_out" value="16:00"></label>
        </div>
        <label>Alasan<textarea name="reason" rows="3" placeholder="Contoh: lokasi sudah di kantor, tetapi absensi gagal tercatat." required></textarea></label>
        <label>Lampiran <span class="muted">(opsional, maksimal 1 MB)</span><input type="file" name="attachment" accept="image/jpeg,image/png,application/pdf"></label>
        <button class="button button-secondary" type="submit">Kirim pengajuan</button>
    </form>
</section>

<section class="card">
    <div class="card-top"><h2>Riwayat pengajuan</h2><span class="muted">10 terbaru</span></div>
    <div class="table-wrap"><table><thead><tr><th>Tanggal</th><th>Jenis</th><th>Status</th><th>Dikirim</th></tr></thead><tbody>
        @forelse($requests as $request)
            <tr><td>{{ $request->attendance_date->format('d/m/Y') }}</td><td>{{ $request->request_type === 'ATTENDANCE_ERROR' ? 'Koreksi absensi' : $request->request_type }}</td><td><span class="status status-{{ strtolower($request->status) }}">{{ $request->status }}</span></td><td>{{ $request->submitted_at->format('d/m/Y H:i') }}</td></tr>
        @empty
            <tr><td colspan="4" class="muted">Belum ada pengajuan.</td></tr>
        @endforelse
    </tbody></table></div>
</section>

<script>
document.querySelectorAll('.js-attendance').forEach((button) => {
    button.addEventListener('click', () => {
        if (!navigator.geolocation) return alert('Perangkat ini tidak menyediakan lokasi.');
        button.disabled = true;
        navigator.geolocation.getCurrentPosition((position) => {
            document.querySelector('#attendance-action').value = button.dataset.action;
            document.querySelector('#attendance-latitude').value = position.coords.latitude;
            document.querySelector('#attendance-longitude').value = position.coords.longitude;
            document.querySelector('#attendance-accuracy').value = position.coords.accuracy || '';
            document.querySelector('#attendance-form').submit();
        }, (error) => {
            button.disabled = false;
            alert('Izin lokasi wajib aktif agar absensi dapat dicatat. ' + error.message);
        }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 30000 });
    });
});
const correctionAction = document.querySelector('#correction-action');
const timeIn = document.querySelector('#time-in-field');
const timeOut = document.querySelector('#time-out-field');
function syncCorrectionFields() {
    timeIn.hidden = correctionAction.value === 'CHECK_OUT';
    timeOut.hidden = correctionAction.value === 'CHECK_IN';
}
correctionAction.addEventListener('change', syncCorrectionFields); syncCorrectionFields();
</script>
@endsection
