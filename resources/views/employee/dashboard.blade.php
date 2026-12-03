@php
    $today = \Carbon\Carbon::parse($state['date'], config('attendance.timezone'));
    $now = now(config('attendance.timezone'));
    $fullName = trim((string) auth()->user()->name);
    $firstName = preg_split('/\s+/', $fullName)[0] ?? $fullName;
    $firstName = \Illuminate\Support\Str::title(strtolower($firstName));
    $greeting = match (true) {
        $now->hour < 11 => 'Selamat pagi',
        $now->hour < 15 => 'Selamat siang',
        $now->hour < 18 => 'Selamat sore',
        default => 'Selamat malam',
    };
    $historyRows = collect($history ?? []);
    $historyByDate = $historyRows->groupBy(fn ($row) => $row->attendance_date->toDateString());
    $checkIns = $historyRows->where('action', 'CHECK_IN');
    $lateCount = $checkIns->where('attendance_status', 'LATE')->count();
    $onTimeCount = $checkIns->where('attendance_status', '!=', 'LATE')->count();
    $completionRate = $checkIns->count() > 0 ? round(($historyRows->where('action', 'CHECK_OUT')->count() / $checkIns->count()) * 100) : 0;
    $canCheckIn = !$state['check_in'];
    $canCheckOut = !$state['check_out'];
    $defaultAction = $canCheckIn ? 'CHECK_IN' : ($canCheckOut ? 'CHECK_OUT' : null);
    $phase = $defaultAction === null ? 'done' : ($defaultAction === 'CHECK_OUT' ? 'out' : 'in');
    $durationLabel = '0j 0m';
    if ($state['check_in']?->logged_at && $state['check_out']?->logged_at) {
        $durationMinutes = max(0, $state['check_in']->logged_at->diffInMinutes($state['check_out']->logged_at));
        $durationLabel = intdiv($durationMinutes, 60) . 'j ' . ($durationMinutes % 60) . 'm';
    }
    $heatDates = collect(range(83, 0))->map(fn ($offset) => $today->copy()->subDays($offset));
    $requestTypeLabels = [
        'ATTENDANCE_ERROR' => 'Koreksi absensi',
        'CUTI' => 'Cuti',
        'SAKIT' => 'Izin',
        'DINAS_LUAR' => 'Dinas',
        'OVERNIGHT' => 'Dinas',
    ];
    $requestStatusLabels = [
        'PENDING' => 'Menunggu',
        'APPROVED' => 'Disetujui',
        'REJECTED' => 'Ditolak',
    ];
@endphp

@extends('layouts.app', ['title' => 'Portal pegawai · Ruang Hadir'])

@section('content')
<section class="employee-screen">
    <section class="employee-panel panel active" id="home" aria-labelledby="home-title">
        <div class="hero">
            <div><span class="eyebrow">{{ $today->translatedFormat('l, d F Y') }}</span><h1 class="dh" id="home-title">{{ $greeting }}, {{ $firstName }}.</h1></div>
            <span class="status-pill {{ $state['check_in'] ? 'ok' : '' }}"><i></i>{{ $state['check_in'] ? 'Hari kerja berjalan' : 'Siap mencatat kehadiran' }}</span>
        </div>

        <div class="grid">
            <section class="card s7 presence" aria-labelledby="presence-title">
                <div class="pres-top">
                    <div>
                        <h2 id="presence-title">Kehadiran hari ini <small>Shift reguler</small></h2>
                        <div class="bigclock"><span id="live-clock">{{ now(config('attendance.timezone'))->format('H:i') }}</span><span>WIB</span></div>
                        <div class="meta">
                            <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg><b>{{ $officeName }}</b><span class="chip chip-pending" id="geofence-chip" data-enabled="{{ $geofenceEnabled ? '1' : '0' }}">{{ $geofenceEnabled ? 'Memeriksa lokasi…' : 'Radius nonaktif · ' . $radius . ' m' }}</span></div>
                            <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><span>Jadwal <b>{{ $scheduleLabel }}</b></span></div>
                            <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="6" y="2" width="12" height="20" rx="3"/><path d="M11 18h2"/></svg><span>Perangkat <b>terverifikasi</b></span></div>
                        </div>
                    </div>
                    <div class="hold-zone">
                        @if($canCheckIn && $canCheckOut)
                            <div class="hold-actions" role="group" aria-label="Pilih jenis absensi">
                                <button type="button" class="hold-action is-selected" data-hold-action="CHECK_IN" aria-pressed="true">Masuk</button>
                                <button type="button" class="hold-action" data-hold-action="CHECK_OUT" aria-pressed="false">Pulang</button>
                            </div>
                        @endif
                        <button class="hold {{ $phase }}" id="hold" type="button" aria-label="Tekan dan tahan untuk mencatat absensi" aria-disabled="{{ $phase === 'done' ? 'true' : 'false' }}" {{ $phase === 'done' ? 'disabled' : '' }}>
                            <svg class="ring" viewBox="0 0 176 176" aria-hidden="true"><circle class="t" cx="88" cy="88" r="82" fill="none" stroke-width="6"/><circle class="p" id="hold-progress" cx="88" cy="88" r="82" fill="none" stroke-width="6" stroke-dasharray="515.2" stroke-dashoffset="515.2"/></svg>
                            <span class="face" id="hold-face"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M7 3v5M17 3v5M4 10h16M6 5h12a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Z"/></svg><span id="hold-label">{{ $phase === 'done' ? 'Selesai' : ($phase === 'out' ? 'Tahan untuk pulang' : 'Tahan untuk masuk') }}</span></span>
                        </button>
                        <p class="hold-hint">Tekan dan tahan 1 detik</p>
                    </div>
                </div>
                <div class="todayrow"><div><span>Masuk</span><b class="{{ $state['check_in'] ? '' : 'dim' }}">{{ $state['check_in']?->logged_at?->format('H:i') ?: '--.--' }}</b></div><div><span>Pulang</span><b class="{{ $state['check_out'] ? '' : 'dim' }}">{{ $state['check_out']?->logged_at?->format('H:i') ?: '--.--' }}</b></div><div><span>Durasi kerja</span><b class="{{ $state['check_in'] && $state['check_out'] ? '' : 'dim' }}">{{ $durationLabel }}</b></div></div>
            </section>

            <section class="card s5" aria-labelledby="rate-title">
                <h2 id="rate-title">Tingkat kehadiran <small>60 hari terakhir</small></h2>
                <div class="rate"><b>{{ $completionRate }}%</b><span>hari kerja tercatat</span></div>
                <div class="bar" aria-label="Persentase pulang tercatat"><i style="width: {{ $completionRate }}%;background:var(--ok)"></i><i style="width: {{ max(0, 100 - $completionRate) }}%;background:#ebebef"></i></div>
                <div class="minis"><div class="mini"><span><i style="background:var(--ink)"></i>Tepat waktu</span><b>{{ $onTimeCount }}</b></div><div class="mini"><span><i style="background:#e8a33d"></i>Terlambat</span><b>{{ $lateCount }}</b></div><div class="mini"><span><i style="background:#7fb2e5"></i>Izin / cuti</span><b>0</b></div><div class="mini"><span><i style="background:var(--line)"></i>Sisa cuti</span><b>9 hari</b></div></div>
            </section>

            <section class="card s7" aria-labelledby="week-title">
                <h2 id="week-title">Minggu ini <a href="#history" data-tab="history">Lihat riwayat</a></h2>
                <div class="week">
                    @foreach(collect(range(4, 0))->map(fn ($offset) => $today->copy()->subDays($offset)) as $day)
                        @php
                            $dayRows = $historyByDate->get($day->toDateString(), collect());
                            $dayIn = $dayRows->firstWhere('action', 'CHECK_IN');
                            $dayOut = $dayRows->firstWhere('action', 'CHECK_OUT');
                            $dayStatus = $dayIn
                                ? ($dayIn->attendance_status === 'LATE' ? 'Terlambat' : 'Hadir')
                                : ($day->isSunday() ? 'Libur' : 'Belum absen');
                            $dayStatusClass = $dayIn
                                ? ($dayIn->attendance_status === 'LATE' ? 'warn' : 'ok')
                                : '';
                        @endphp
                        <div class="day {{ $day->isSameDay($today) ? 'is-today' : '' }}"><div><span class="dn">{{ $day->translatedFormat('D') }}</span><span class="dd">{{ $day->format('d') }}</span></div><span class="pill {{ $dayStatusClass }}">{{ $dayStatus }}</span><div class="tm">Masuk <b>{{ $dayIn?->logged_at?->format('H:i') ?: '—' }}</b><br>Pulang <b>{{ $dayOut?->logged_at?->format('H:i') ?: '—' }}</b></div></div>
                    @endforeach
                </div>
            </section>

            <section class="card s5" aria-labelledby="action-title">
                <h2 id="action-title">Ajukan</h2>
                <div class="acts">
                    <button class="act" type="button" data-open-request data-request-choice="SAKIT"><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/></svg></span><div><b>Izin</b><span>Sakit atau keperluan mendesak</span></div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6"/></svg></button>
                    <button class="act" type="button" data-open-request data-request-choice="CUTI"><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="3"/><path d="M16 2v4M8 2v4M3 10h18"/></svg></span><div><b>Cuti</b><span>Sisa 9 hari tahun ini</span></div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6"/></svg></button>
                    <button class="act" type="button" data-open-request data-request-choice="DINAS_LUAR"><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16v13H4zM8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M4 12h16M10 12v2h4v-2"/></svg></span><div><b>Dinas</b><span>Ajukan keperluan dinas luar</span></div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6"/></svg></button>
                    <button class="act" type="button" data-open-correction><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg></span><div><b>Koreksi kehadiran</b><span>Lupa absen atau data keliru</span></div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6"/></svg></button>
                </div>
            </section>

            <section class="card s7" aria-labelledby="heat-title">
                <h2 id="heat-title">Kalender kehadiran <small>12 minggu</small></h2>
                <div class="heatwrap">
                    <div class="heatlbl" aria-hidden="true"><span>Sen</span><span></span><span>Rab</span><span></span><span>Jum</span></div>
                    <div class="heat" role="img" aria-label="Peta kehadiran 12 minggu terakhir">
                        @foreach($heatDates as $heatDay)
                            @php
                                $heatRows = $historyByDate->get($heatDay->toDateString(), collect());
                                $heatIn = $heatRows->firstWhere('action', 'CHECK_IN');
                                $heatClass = !$heatIn ? 'empty' : ($heatIn->attendance_status === 'LATE' ? 'late' : 'on-time');
                            @endphp
                            <span class="heat-cell {{ $heatClass }}" title="{{ $heatDay->format('d/m/Y') }} · {{ $heatIn ? ($heatIn->attendance_status === 'LATE' ? 'Terlambat' : 'Tepat waktu') : 'Tidak tercatat' }}"></span>
                        @endforeach
                    </div>
                </div>
                <div class="legend"><span><i class="on-time"></i>Tepat waktu</span><span><i class="late"></i>Terlambat</span><span><i class="leave"></i>Izin / cuti</span><span><i class="empty"></i>Tidak tercatat</span></div>
            </section>

            <section class="card s5" aria-labelledby="news-title"><h2 id="news-title">Pengumuman</h2><div class="news"><article><time>Hari ini</time><h3>Pastikan izin lokasi aktif sebelum mencatat kehadiran.</h3></article><article><time>Pengajuan</time><h3>Jika lokasi sudah benar tetapi absensi gagal, kirim koreksi beserta titik koordinat pada alasannya.</h3></article><article><time>Catatan</time><h3>Absensi masuk dan pulang dapat dicatat sesuai kebutuhan jadwal kerja.</h3></article></div></section>
        </div>
    </section>

    <section class="employee-panel panel" id="history" aria-labelledby="history-title">
        <div class="page-heading history-heading">
            <div><span class="eyebrow">60 hari terakhir</span><h1 class="dh" id="history-title">Riwayat kehadiran.</h1></div>
        </div>
        <section class="history-card" aria-label="Riwayat kehadiran">
            <div class="history-card-head">
                <div class="history-filter" role="tablist" aria-label="Filter riwayat">
                    <button type="button" class="is-active" data-history-filter="all" role="tab" aria-selected="true">Semua</button>
                    <button type="button" data-history-filter="late" role="tab" aria-selected="false">Terlambat</button>
                    <button type="button" data-history-filter="leave" role="tab" aria-selected="false">Izin / cuti</button>
                </div>
                <span class="history-count" data-history-count>{{ $historyByDate->count() }} catatan</span>
            </div>
            <div class="history-table-wrap">
                <table class="history-table">
                    <thead><tr><th>Tanggal</th><th>Masuk</th><th>Pulang</th><th>Durasi</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse($historyByDate as $dateKey => $rows)
                            @php
                                $in = $rows->firstWhere('action', 'CHECK_IN');
                                $out = $rows->firstWhere('action', 'CHECK_OUT');
                                $date = \Carbon\Carbon::parse($dateKey, config('attendance.timezone'))->locale('id');
                                $isLate = $in?->attendance_status === 'LATE';
                                $duration = '—';
                                if ($in?->logged_at && $out?->logged_at) {
                                    $minutes = max(0, $in->logged_at->diffInMinutes($out->logged_at, false));
                                    $duration = intdiv($minutes, 60) . 'j ' . ($minutes % 60) . 'm';
                                }
                                $lateMinutes = 0;
                                if ($isLate && $in?->logged_at) {
                                    $lateMinutes = max(0, $in->logged_at->hour * 60 + $in->logged_at->minute - 465);
                                }
                            @endphp
                            <tr data-history-row data-history-category="{{ $isLate ? 'late' : 'all' }}">
                                <td>{{ $date->translatedFormat('D, j M') }}</td>
                                <td>{{ $in?->logged_at?->format('H:i') ?: '—' }}</td>
                                <td>{{ $out?->logged_at?->format('H:i') ?: '—' }}</td>
                                <td class="history-duration">{{ $duration }}</td>
                                <td>
                                    @if($isLate)
                                        <span class="history-status late">Terlambat{{ $lateMinutes > 0 ? ' ' . $lateMinutes . ' mnt' : '' }}</span>
                                    @else
                                        <span class="history-status on-time">Tepat waktu</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="history-empty">Belum ada riwayat kehadiran.</td></tr>
                        @endforelse
                        <tr data-history-filter-empty hidden><td colspan="5" class="history-empty">Tidak ada catatan untuk filter ini.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>
    </section>

    <section class="employee-panel panel" id="requests" aria-labelledby="requests-title">
        <div class="page-heading request-heading">
            <div><span class="eyebrow">Izin, cuti &amp; lembur</span><h1 class="dh" id="requests-title">Pengajuan saya.</h1></div>
            <button class="btn-sm" type="button" data-open-request>Pengajuan baru</button>
        </div>
        <section class="requests-card" aria-label="Daftar pengajuan">
            <div class="request-list">
                @forelse($requests as $request)
                    @php
                        $type = $requestTypeLabels[$request->request_type] ?? ucwords(strtolower(str_replace('_', ' ', (string) $request->request_type)));
                        $status = $requestStatusLabels[$request->status] ?? ucfirst(strtolower((string) $request->status));
                        $dateLabel = $request->attendance_date?->locale('id')->translatedFormat('j M Y') ?: 'Tanggal belum diisi';
                        $dateText = $dateLabel;
                    @endphp
                    <div class="request-row">
                        <span class="request-icon" aria-hidden="true">
                            @if($request->request_type === 'CUTI')
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4M16 3v4M4 10h16"/></svg>
                            @elseif(in_array($request->request_type, ['DINAS_LUAR', 'OVERNIGHT'], true))
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M4 7h16v13H4zM8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M4 12h16M10 12v2h4v-2"/></svg>
                            @else
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M6 3h9l3 3v15H6zM9 11h6M9 15h6M9 7h3"/></svg>
                            @endif
                        </span>
                        <div class="request-copy">
                            <b>{{ $type }} · {{ $dateText }}</b>
                            <span>{{ $request->reason ?: ($request->correction_action ? 'Koreksi ' . strtolower(str_replace('_', ' ', $request->correction_action)) : 'Tanpa catatan') }}</span>
                        </div>
                        <span class="request-status request-status-{{ strtolower((string) $request->status) }}">{{ $status }}</span>
                    </div>
                @empty
                    <p class="request-empty">Belum ada pengajuan.</p>
                @endforelse
            </div>
        </section>
    </section>

    <nav class="tabbar" aria-label="Navigasi portal"><a href="#home" data-tab="home" class="active"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="m4 11 8-7 8 7v9H4z"/></svg><span>Beranda</span></a><a href="#history" data-tab="history"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M5 5h14v14H5zM8 9h8M8 13h8M8 17h5"/></svg><span>Riwayat</span></a><a href="#requests" data-tab="requests"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M6 3h9l3 3v15H6zM9 11h6M9 15h4"/></svg><span>Pengajuan</span></a></nav>

    <form id="attendance-form" method="post" action="{{ route('attendance.store') }}" hidden>@csrf<input name="action" id="attendance-action"><input name="latitude" id="attendance-latitude"><input name="longitude" id="attendance-longitude"><input name="accuracy_m" id="attendance-accuracy"></form>

    <dialog class="sheet" id="request-sheet" aria-labelledby="request-sheet-title"><form method="post" action="{{ route('employee.requests.general') }}" enctype="multipart/form-data">@csrf<div class="sh"><h2 id="request-sheet-title">Pengajuan baru</h2><button class="icon-btn" type="button" data-close-request aria-label="Tutup"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div><div class="seg" role="group" aria-label="Jenis pengajuan"><button type="button" data-request-type="SAKIT" aria-pressed="true">Izin</button><button type="button" data-request-type="CUTI" aria-pressed="false">Cuti</button><button type="button" data-request-type="DINAS_LUAR" aria-pressed="false">Dinas</button><button type="button" data-request-type="CORRECTION" aria-pressed="false">Koreksi</button></div><input type="hidden" name="request_type" id="request-type" value="SAKIT"><div class="f2"><label class="f">Mulai<input type="date" name="start_date" value="{{ $today->toDateString() }}" required></label><label class="f">Selesai<input type="date" name="end_date" value="{{ $today->toDateString() }}" required></label></div><label class="f">Keterangan<textarea name="reason" required placeholder="Tulis alasan singkat"></textarea></label><label class="f">Lampiran <small>(opsional, maksimal 1 MB)</small><span class="file-picker"><input class="file-input" type="file" name="attachment" accept="image/jpeg,image/png,application/pdf" data-file-input><button class="file-picker-button" type="button" data-file-trigger>Pilih berkas</button><span class="file-name" data-file-name>Belum ada file dipilih</span></span></label><button class="primary" type="submit">Kirim pengajuan</button></form></dialog>
    <dialog class="sheet" id="correction-sheet"><form method="post" action="{{ route('employee.requests.correction') }}" enctype="multipart/form-data">@csrf<div class="sh"><h2>Ajukan koreksi</h2><button class="icon-btn" type="button" data-close-correction aria-label="Tutup"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div><p class="muted">Kirim koreksi untuk tanggal dan bagian absensi yang bermasalah.</p><label class="f">Tanggal absensi<input type="date" name="attendance_date" value="{{ $today->toDateString() }}" required></label><div class="seg" role="group" aria-label="Bagian yang dikoreksi"><button type="button" data-correction="CHECK_IN" aria-pressed="true">Clock in</button><button type="button" data-correction="CHECK_OUT" aria-pressed="false">Clock out</button><button type="button" data-correction="BOTH" aria-pressed="false">Keduanya</button></div><input type="hidden" name="correction_action" id="correction-action" value="CHECK_IN"><div class="f2"><label class="f" id="time-in-field">Jam clock in<input type="time" name="correction_time_in" value="07:45"></label><label class="f" id="time-out-field" hidden>Jam clock out<input type="time" name="correction_time_out"></label></div><label class="f">Alasan<textarea name="reason" required placeholder="Contoh: lokasi sudah benar, tetapi absensi gagal tercatat."></textarea></label><label class="f">Lampiran <small>(opsional, maksimal 1 MB)</small><span class="file-picker"><input class="file-input" type="file" name="attachment" accept="image/jpeg,image/png,application/pdf" data-file-input><button class="file-picker-button" type="button" data-file-trigger>Pilih berkas</button><span class="file-name" data-file-name>Belum ada file dipilih</span></span></label><button class="primary" type="submit">Kirim pengajuan</button></form></dialog>
    <div class="toast" id="toast" role="status" aria-live="polite"></div>
</section>

<script>
(() => {
    const hold = document.querySelector('#hold');
    const geofenceChip = document.querySelector('#geofence-chip');
    const progress = document.querySelector('#hold-progress');
    const label = document.querySelector('#hold-label');
    const toast = document.querySelector('#toast');
    const actionButtons = [...document.querySelectorAll('[data-hold-action]')];
    const available = { CHECK_IN: @json($canCheckIn), CHECK_OUT: @json($canCheckOut) };
    const circumference = 2 * Math.PI * 82;
    const holdDuration = 1000;
    let selectedAction = @json($defaultAction ?? 'CHECK_IN');
    let pressing = false;
    let submitted = false;
    let pointerId = null;
    let startedAt = 0;
    let animationFrame = 0;
    let toastTimer;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const showToast = (message) => { toast.textContent = message; toast.classList.add('show'); clearTimeout(toastTimer); toastTimer = setTimeout(() => toast.classList.remove('show'), 4200); };
    const renderGeofence = (status, label) => { if (!geofenceChip) return; geofenceChip.classList.remove('chip-pending', 'chip-within', 'chip-outside', 'chip-disabled', 'chip-unmapped'); geofenceChip.classList.add('chip-' + status); geofenceChip.textContent = label; };
    const checkGeofence = () => {
        if (!geofenceChip || geofenceChip.dataset.enabled !== '1') return;
        if (!navigator.geolocation) { renderGeofence('unmapped', 'Lokasi tidak tersedia'); return; }
        navigator.geolocation.getCurrentPosition(async (position) => {
            try {
                const response = await fetch('{{ route('location.status') }}', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ latitude: position.coords.latitude, longitude: position.coords.longitude }) });
                const result = await response.json();
                if (!response.ok) throw new Error(result.message || 'Status lokasi gagal diperiksa.');
                renderGeofence(result.status, result.label);
            } catch (error) {
                renderGeofence('unmapped', 'Status lokasi belum tersedia');
            }
        }, () => renderGeofence('unmapped', 'Lokasi belum tersedia'), { enableHighAccuracy: true, timeout: 10000, maximumAge: 30000 });
    };
    const renderHold = (value) => { if (progress) progress.style.strokeDashoffset = String(circumference * (1 - value)); };
    const actionLabel = (action) => action === 'CHECK_OUT' ? 'Tahan untuk pulang' : 'Tahan untuk masuk';
    const setAction = (action) => {
        if (!available[action] || pressing || submitted) return;
        selectedAction = action;
        hold?.classList.toggle('out', action === 'CHECK_OUT');
        hold?.classList.toggle('in', action === 'CHECK_IN');
        if (label) label.textContent = actionLabel(action);
        actionButtons.forEach((button) => {
            const active = button.dataset.holdAction === action;
            button.classList.toggle('is-selected', active);
            button.setAttribute('aria-pressed', String(active));
        });
    };
    const resetHold = () => {
        if (submitted) return;
        cancelAnimationFrame(animationFrame);
        pressing = false;
        pointerId = null;
        hold?.classList.remove('pressing');
        renderHold(0);
    };
    const failHold = (message) => {
        submitted = false;
        hold?.removeAttribute('aria-busy');
        if (hold && available[selectedAction]) hold.disabled = false;
        resetHold();
        setAction(selectedAction);
        showToast(message);
    };
    const completeHold = () => {
        if (!hold || submitted || !available[selectedAction]) return;
        submitted = true;
        pressing = false;
        cancelAnimationFrame(animationFrame);
        hold.classList.remove('pressing');
        hold.classList.add('checking');
        hold.setAttribute('aria-busy', 'true');
        hold.disabled = true;
        if (label) label.textContent = 'Memeriksa lokasi…';
        if (!navigator.geolocation) {
            failHold('Perangkat ini tidak menyediakan lokasi.');
            return;
        }
        navigator.geolocation.getCurrentPosition((position) => {
            document.querySelector('#attendance-action').value = selectedAction;
            document.querySelector('#attendance-latitude').value = position.coords.latitude;
            document.querySelector('#attendance-longitude').value = position.coords.longitude;
            document.querySelector('#attendance-accuracy').value = position.coords.accuracy || '';
            document.querySelector('#attendance-form').submit();
        }, (error) => {
            hold?.classList.remove('checking');
            failHold('Izin lokasi wajib aktif agar absensi dapat dicatat. ' + (error.message || ''));
        }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 30000 });
    };
    const animateHold = (now) => {
        if (!pressing) return;
        const value = Math.min((now - startedAt) / holdDuration, 1);
        renderHold(value);
        if (value >= 1) completeHold();
        else animationFrame = requestAnimationFrame(animateHold);
    };
    const startHold = (event) => {
        if (!hold || !available[selectedAction] || submitted || pressing) return;
        event?.preventDefault();
        if (event?.pointerId !== undefined) {
            pointerId = event.pointerId;
            hold.setPointerCapture?.(event.pointerId);
        }
        pressing = true;
        startedAt = performance.now();
        hold.classList.add('pressing');
        renderHold(0);
        animationFrame = requestAnimationFrame(animateHold);
    };
    const endHold = (event) => {
        if (pointerId !== null && event?.pointerId !== undefined && event.pointerId !== pointerId) return;
        if (pressing) resetHold();
    };
    hold?.addEventListener('pointerdown', startHold);
    hold?.addEventListener('pointerup', endHold);
    hold?.addEventListener('pointercancel', endHold);
    hold?.addEventListener('lostpointercapture', endHold);
    hold?.addEventListener('keydown', (event) => { if ((event.key === 'Enter' || event.key === ' ') && !event.repeat) startHold(event); });
    hold?.addEventListener('keyup', (event) => { if (event.key === 'Enter' || event.key === ' ') endHold(event); });
    checkGeofence();
    actionButtons.forEach((button) => button.addEventListener('click', () => setAction(button.dataset.holdAction)));
    setAction(selectedAction);
    renderHold(@json($phase === 'done' ? 1 : 0));
    const clock = document.querySelector('#live-clock'); const tick = () => { if (clock) clock.textContent = new Intl.DateTimeFormat('id-ID', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'Asia/Jakarta' }).format(new Date()); }; tick(); setInterval(tick, 30000);
    const panels = ['home', 'history', 'requests']; const goTab = (tab) => { const active = panels.includes(tab) ? tab : 'home'; panels.forEach((name) => document.querySelector('#' + name)?.classList.toggle('active', name === active)); document.querySelectorAll('[data-tab]').forEach((link) => { const selected = link.dataset.tab === active; link.classList.toggle('active', selected); link.classList.toggle('is-active', selected); }); if (location.hash !== '#' + active) history.replaceState(null, '', '#' + active); window.scrollTo({ top: 0, behavior: 'smooth' }); }; document.querySelectorAll('[data-tab]').forEach((link) => link.addEventListener('click', (event) => { event.preventDefault(); goTab(link.dataset.tab); })); window.addEventListener('hashchange', () => goTab(location.hash.slice(1))); goTab(location.hash.slice(1) || 'home');
    const historyRows = [...document.querySelectorAll('[data-history-row]')]; const historyCount = document.querySelector('[data-history-count]'); const historyFilters = [...document.querySelectorAll('[data-history-filter]')]; const historyFilterEmpty = document.querySelector('[data-history-filter-empty]'); const filterHistory = (filter) => { let visible = 0; historyRows.forEach((row) => { const show = filter === 'all' || row.dataset.historyCategory === filter; row.hidden = !show; if (show) visible += 1; }); if (historyCount) historyCount.textContent = `${visible} catatan`; if (historyFilterEmpty) historyFilterEmpty.hidden = visible > 0; historyFilters.forEach((button) => { const selected = button.dataset.historyFilter === filter; button.classList.toggle('is-active', selected); button.setAttribute('aria-selected', String(selected)); }); }; historyFilters.forEach((button) => button.addEventListener('click', () => filterHistory(button.dataset.historyFilter))); filterHistory('all');
    const sheet = document.querySelector('#correction-sheet'), requestSheet = document.querySelector('#request-sheet'), actionInput = document.querySelector('#correction-action'), requestTypeInput = document.querySelector('#request-type'), timeIn = document.querySelector('#time-in-field'), timeOut = document.querySelector('#time-out-field'); const syncCorrection = (action) => { actionInput.value = action; timeIn.hidden = action === 'CHECK_OUT'; timeOut.hidden = action === 'CHECK_IN'; document.querySelectorAll('[data-correction]').forEach((button) => button.setAttribute('aria-pressed', button.dataset.correction === action ? 'true' : 'false')); }; const syncRequestType = (type) => { requestTypeInput.value = type; document.querySelectorAll('[data-request-type]').forEach((button) => button.setAttribute('aria-pressed', button.dataset.requestType === type ? 'true' : 'false')); }; document.querySelectorAll('[data-open-correction]').forEach((button) => button.addEventListener('click', () => sheet?.showModal())); document.querySelectorAll('[data-open-request]').forEach((button) => button.addEventListener('click', () => { syncRequestType(button.dataset.requestChoice || 'SAKIT'); requestSheet?.showModal(); })); document.querySelector('[data-close-correction]')?.addEventListener('click', () => sheet?.close()); document.querySelector('[data-close-request]')?.addEventListener('click', () => requestSheet?.close()); document.querySelectorAll('[data-correction]').forEach((button) => button.addEventListener('click', () => syncCorrection(button.dataset.correction))); document.querySelectorAll('[data-request-type]').forEach((button) => button.addEventListener('click', () => { if (button.dataset.requestType === 'CORRECTION') { requestSheet?.close(); syncCorrection('CHECK_IN'); sheet?.showModal(); return; } syncRequestType(button.dataset.requestType); })); document.querySelectorAll('[data-file-input]').forEach((input) => { const picker = input.closest('.file-picker'); picker?.querySelector('[data-file-trigger]')?.addEventListener('click', () => input.click()); input.addEventListener('change', () => { const name = picker?.querySelector('[data-file-name]'); const file = input.files?.[0]; if (!name) return; name.textContent = file?.name || 'Belum ada file dipilih'; name.classList.toggle('has-file', Boolean(file)); }); }); sheet?.addEventListener('click', (event) => { if (event.target === sheet) sheet.close(); }); requestSheet?.addEventListener('click', (event) => { if (event.target === requestSheet) requestSheet.close(); });
})();
</script>
@endsection
