@php
    $today = \Carbon\Carbon::parse($state['date'], config('attendance.timezone'));
    $attachmentMaxMb = (int) (config('attendance.request_attachment_max_kb') / 1024);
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
    $historyLeaveByDate = $historyLeaveByDate ?? collect();
    foreach (($historyScheduleByDate ?? collect()) as $historyDate => $working) {
        if (!$historyByDate->has($historyDate)) $historyByDate->put($historyDate, collect());
    }
    foreach ($historyLeaveByDate as $leaveDate => $leave) {
        if (!$historyByDate->has($leaveDate)) $historyByDate->put($leaveDate, collect());
    }
    $historyByDate = $historyByDate->sortKeysDesc();
    $monthlyHistoryByDate = collect($monthlyHistory ?? [])->groupBy(fn ($row) => $row->attendance_date->toDateString());
    foreach (($historyScheduleByDate ?? collect()) as $historyDate => $working) {
        if (!$monthlyHistoryByDate->has($historyDate)) $monthlyHistoryByDate->put($historyDate, collect());
    }
    $monthlyHistoryByDate = $monthlyHistoryByDate->sortKeysDesc();
    $checkIns = $historyRows->where('action', 'CHECK_IN');
    $securityGuard = (bool) ($securityGuard ?? false);
    $lateCount = $securityGuard ? 0 : $checkIns->where('attendance_status', 'LATE')->count();
    $onTimeCount = $securityGuard ? $checkIns->count() : $checkIns->where('attendance_status', '!=', 'LATE')->count();
    $completionRate = $checkIns->count() > 0 ? round(($historyRows->where('action', 'CHECK_OUT')->count() / $checkIns->count()) * 100) : 0;
    $canCheckIn = !$state['check_in'];
    $canCheckOut = !$state['check_out'] && (! $securityGuard || (bool) $state['check_in']);
    $defaultAction = $canCheckIn ? 'CHECK_IN' : ($canCheckOut ? 'CHECK_OUT' : null);
    $phase = $defaultAction === null ? 'done' : ($defaultAction === 'CHECK_OUT' ? 'out' : 'in');
    $faceEnrolled = (bool) ($faceEnrolled ?? false);
    $faceRequired = (bool) ($faceRequired ?? true);
    $faceMatchThreshold = (float) ($faceMatchThreshold ?? 50);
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
        'KLAIM' => 'Penggantian biaya',
        'LEMBUR' => 'Lembur',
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
                        <h2 id="presence-title">Kehadiran hari ini <small>{{ $securityGuard ? 'Shift fleksibel' : 'Shift reguler' }}</small></h2>
                        <div class="bigclock"><span id="live-clock">{{ now(config('attendance.timezone'))->format('H:i') }}</span><span>WIB</span></div>
                        <div class="meta">
                            <div class="location-summary"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg><b>{{ \App\Models\Office::displayName($officeName) }}</b><span class="chip chip-pending" id="geofence-chip" data-enabled="{{ $geofenceEnabled ? '1' : '0' }}">{{ $geofenceEnabled ? 'Memeriksa lokasi…' : 'Radius nonaktif · ' . $radius . ' m' }}</span></div>
                            @if($geofenceEnabled)
                                <button type="button" class="location-refresh" id="refresh-dashboard-location">Perbarui lokasi</button>
                                <p id="dashboard-location-error" class="location-error" role="status" hidden></p>
                            @endif
                            <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><span>Jadwal <b>{{ $scheduleLabel }}</b></span></div>
                            <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="6" y="2" width="12" height="20" rx="3"/><path d="M11 18h2"/></svg><span>Wajah <b id="face-registration-label">{{ !$faceRequired ? 'tidak diperlukan' : ($faceEnrolled ? 'terdaftar' : 'belum terdaftar') }}</b></span></div>
                        </div>
                    </div>
                    <div class="attendance-actions-zone">
                        <div class="attendance-actions" role="group" aria-label="Catat kehadiran">
                            @foreach(['CHECK_IN' => 'Masuk', 'CHECK_OUT' => 'Pulang'] as $action => $actionName)
                                @php
                                    $actionAvailable = $action === 'CHECK_IN' ? $canCheckIn : $canCheckOut;
                                @endphp
                                <button type="button" class="attendance-action {{ $action === 'CHECK_IN' ? 'attendance-action-in' : 'attendance-action-out' }}" data-attendance-action="{{ $action }}" @disabled(!$actionAvailable)>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M14 4h5v16h-5M3 12h12"/><path d="{{ $action === 'CHECK_IN' ? 'm10 7 5 5-5 5' : 'm8 7-5 5 5 5' }}"/></svg>
                                    <span>{{ $actionName }}</span>
                                    <small>{{ $actionAvailable ? ($action === 'CHECK_IN' ? 'Mulai bekerja' : 'Selesai bekerja') : 'Sudah tercatat' }}</small>
                                </button>
                            @endforeach
                        </div>
                        <p class="attendance-action-status" id="attendance-action-status" role="status">{{ $phase === 'done' ? 'Absensi hari ini sudah lengkap' : 'Ketuk tombol untuk mencatat kehadiran' }}</p>
                    </div>
                </div>
                <div class="todayrow"><div><span>Masuk</span><b class="{{ $state['check_in'] ? '' : 'dim' }}">{{ $state['check_in']?->logged_at?->format('H:i') ?: '--.--' }}</b></div><div><span>Pulang</span><b class="{{ $state['check_out'] ? '' : 'dim' }}">{{ $state['check_out']?->logged_at?->format('H:i') ?: '--.--' }}</b></div><div><span>Durasi kerja</span><b class="{{ $state['check_in'] && $state['check_out'] ? '' : 'dim' }}">{{ $durationLabel }}</b></div></div>
            </section>

            <section class="card s5" aria-labelledby="rate-title">
                <h2 id="rate-title">Tingkat kehadiran <small>60 hari terakhir</small></h2>
                <div class="rate"><b>{{ $completionRate }}%</b><span>hari kerja tercatat</span></div>
                <div class="bar" aria-label="Persentase pulang tercatat"><i style="width: {{ $completionRate }}%;background:var(--ok)"></i><i style="width: {{ max(0, 100 - $completionRate) }}%;background:#ebebef"></i></div>
                <div class="minis"><div class="mini"><span><i style="background:var(--ink)"></i>Tepat waktu</span><b>{{ $onTimeCount }}</b></div><div class="mini"><span><i style="background:#e8a33d"></i>Terlambat</span><b>{{ $lateCount }}</b></div><div class="mini"><span><i style="background:#7fb2e5"></i>Izin / cuti</span><b>{{ $approvedLeaveCount ?? 0 }}</b></div><div class="mini"><span><i style="background:var(--line)"></i>Pengajuan cuti</span><b>{{ $cutiRequestCount ?? 0 }}</b></div></div>
            </section>

            <section class="card s7" aria-labelledby="week-title">
                <h2 id="week-title">Minggu ini <a href="#history" data-tab="history">Lihat riwayat</a></h2>
                <div class="week">
                    @foreach(collect(range(4, 0))->map(fn ($offset) => $today->copy()->subDays($offset)) as $day)
                        @php
                            $dayRows = $historyByDate->get($day->toDateString(), collect());
                            $dayIn = $dayRows->firstWhere('action', 'CHECK_IN');
                            $dayOut = $dayRows->firstWhere('action', 'CHECK_OUT');
                            $dayLeave = $historyLeaveByDate->get($day->toDateString());
                            $dayStatus = $dayIn
                                ? (! $securityGuard && $dayIn->attendance_status === 'LATE' ? 'Terlambat' : 'Hadir')
                                : ($securityGuard ? 'Belum ada shift' : (($calendarWorkingDays ?? collect())->get($day->toDateString(), false) ? 'Belum absen' : 'Libur'));
                            $dayStatusClass = $dayIn
                                ? (! $securityGuard && $dayIn->attendance_status === 'LATE' ? 'warn' : 'ok')
                                : '';
                            if ($dayLeave) {
                                $dayStatus = $requestTypeLabels[$dayLeave->request_type] ?? 'Izin';
                                $dayStatusClass = 'ok';
                            }
                        @endphp
                        <div class="day {{ $day->isSameDay($today) ? 'is-today' : '' }}"><div><span class="dn">{{ $day->translatedFormat('D') }}</span><span class="dd">{{ $day->format('d') }}</span></div><span class="pill {{ $dayStatusClass }}">{{ $dayStatus }}</span><div class="tm">Masuk <b>{{ $dayIn?->logged_at?->format('H:i') ?: '—' }}</b><br>Pulang <b>{{ $dayOut?->logged_at?->format('H:i') ?: '—' }}</b></div></div>
                    @endforeach
                </div>
            </section>

            <section class="card s5" aria-labelledby="action-title">
                <h2 id="action-title">Ajukan</h2>
                <div class="acts">
                    <button class="act" type="button" data-open-request data-request-choice="SAKIT"><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/></svg></span><div><b>Izin</b><span>Sakit atau keperluan mendesak</span></div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6"/></svg></button>
                    <button class="act" type="button" data-open-request data-request-choice="CUTI"><span class="ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="3"/><path d="M16 2v4M8 2v4M3 10h18"/></svg></span><div><b>Cuti</b><span>{{ $cutiRequestCount ?? 0 }} pengajuan dalam 60 hari</span></div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6"/></svg></button>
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
                                $heatClass = !$heatIn ? 'empty' : (! $securityGuard && $heatIn->attendance_status === 'LATE' ? 'late' : 'on-time');
                                $heatLeave = $historyLeaveByDate->get($heatDay->toDateString());
                                if ($heatLeave) $heatClass = 'leave';
                            @endphp
                            <span class="heat-cell {{ $heatClass }}" title="{{ $heatDay->format('d/m/Y') }} · {{ $heatLeave ? ($requestTypeLabels[$heatLeave->request_type] ?? 'Izin') : ($heatIn ? (! $securityGuard && $heatIn->attendance_status === 'LATE' ? 'Terlambat' : 'Hadir') : (($calendarWorkingDays ?? collect())->has($heatDay->toDateString()) && !$calendarWorkingDays->get($heatDay->toDateString()) ? 'Libur' : 'Tidak tercatat')) }}"></span>
                        @endforeach
                    </div>
                </div>
                <div class="legend"><span><i class="on-time"></i>Tepat waktu</span><span><i class="late"></i>Terlambat</span><span><i class="leave"></i>Izin / cuti</span><span><i class="empty"></i>Tidak tercatat</span></div>
            </section>

            <section class="card s5" aria-labelledby="news-title"><h2 id="news-title">Pengumuman</h2><div class="news">
                @forelse(($announcements ?? collect()) as $announcement)
                    <article data-announcement id="announcement-{{ $announcement->id }}" tabindex="-1"><time>{{ $announcement->published_at?->locale('id')->translatedFormat('d M Y') ?: 'Terbaru' }}</time><h3>{{ $announcement->title }}</h3><p class="announcement-body" id="announcement-body-{{ $announcement->id }}">{{ $announcement->body }}</p><button type="button" class="announcement-toggle" data-announcement-toggle aria-expanded="false" aria-controls="announcement-body-{{ $announcement->id }}">Baca selengkapnya</button></article>
                @empty
                    <article><time>Informasi sistem</time><h3>Belum ada pengumuman untuk kantor Anda.</h3></article>
                @endforelse
                @foreach(($documents ?? collect()) as $document)
                    <article><time>Dokumen kantor</time><h3>{{ $document->title }}</h3><a class="news-link" href="{{ route('employee.documents.download', $document) }}">Unduh berkas</a></article>
                @endforeach
            </div></section>
        </div>
    </section>

    <section class="employee-panel panel" id="history" aria-labelledby="history-title">
        <div class="page-heading history-heading">
            <div><span class="eyebrow">{{ $historyMonthLabel }}</span><h1 class="dh" id="history-title">Riwayat kehadiran.</h1></div>
            @php
                $selectedMonth = \Carbon\Carbon::createFromFormat('!Y-m', $historyMonth);
                $currentMonth = now(config('attendance.timezone'))->startOfMonth();
            @endphp
            <div class="history-period" aria-label="Periode riwayat">
                <a class="history-period-arrow" href="{{ route('employee.dashboard', ['history_month' => $selectedMonth->copy()->subMonth()->format('Y-m')]) }}#history" aria-label="Bulan sebelumnya"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m14 6-6 6 6 6"/></svg></a>
                <details class="history-month-picker" data-history-month-picker data-current-month="{{ $currentMonth->format('Y-m') }}" data-selected-month="{{ $historyMonth }}" data-dashboard-url="{{ route('employee.dashboard') }}">
                    <summary><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 11h18"/></svg><span>{{ $historyMonthLabel }}</span><svg class="history-month-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                    <div class="history-month-popover">
                        <div class="history-month-heading"><b>Pilih bulan</b><select aria-label="Tahun riwayat" data-history-year>
                            @for($year = max($currentMonth->year, $selectedMonth->year); $year >= min($currentMonth->year - 10, $selectedMonth->year); $year--)
                                <option value="{{ $year }}" @selected($year === $selectedMonth->year)>{{ $year }}</option>
                            @endfor
                        </select></div>
                        <div class="history-month-grid">
                            @for($month = 1; $month <= 12; $month++)
                                @php $monthDate = $selectedMonth->copy()->month($month); @endphp
                                <a data-history-month="{{ $month }}" href="{{ route('employee.dashboard', ['history_month' => $monthDate->format('Y-m')]) }}#history" @class(['is-selected' => $monthDate->format('Y-m') === $historyMonth, 'is-future' => $monthDate->gt($currentMonth)]) @if($monthDate->gt($currentMonth)) aria-disabled="true" tabindex="-1" @endif @if($monthDate->format('Y-m') === $historyMonth) aria-current="date" @endif>{{ $monthDate->locale('id')->translatedFormat('M') }}</a>
                            @endfor
                        </div>
                        <a class="history-current-month" href="{{ route('employee.dashboard', ['history_month' => $currentMonth->format('Y-m')]) }}#history">Kembali ke bulan ini</a>
                    </div>
                </details>
                @if($selectedMonth->lt($currentMonth))
                    <a class="history-period-arrow" href="{{ route('employee.dashboard', ['history_month' => $selectedMonth->copy()->addMonth()->format('Y-m')]) }}#history" aria-label="Bulan berikutnya"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m10 6 6 6-6 6"/></svg></a>
                @else
                    <span class="history-period-arrow is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m10 6 6 6-6 6"/></svg></span>
                @endif
            </div>
        </div>
        <section class="history-card" aria-label="Riwayat kehadiran">
            <div class="history-card-head">
                <div class="history-filter" role="tablist" aria-label="Filter riwayat">
                    <button type="button" class="is-active" data-history-filter="all" role="tab" aria-selected="true">Semua</button>
                    <button type="button" data-history-filter="late" role="tab" aria-selected="false">Terlambat</button>
                    <button type="button" data-history-filter="leave" role="tab" aria-selected="false">Izin / cuti</button>
                    <button type="button" data-history-filter="missing" role="tab" aria-selected="false">Tidak / belum absen</button>
                    <button type="button" data-history-filter="incomplete" role="tab" aria-selected="false">Belum lengkap</button>
                </div>
                <span class="history-count" data-history-count>{{ $monthlyHistoryByDate->count() }} catatan</span>
            </div>
            <div class="history-table-wrap">
                <table class="history-table">
                    <thead><tr><th>Tanggal</th><th>Masuk</th><th>Pulang</th><th>Durasi</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse($monthlyHistoryByDate as $dateKey => $rows)
                            @php
                                $in = $rows->firstWhere('action', 'CHECK_IN');
                                $out = $rows->firstWhere('action', 'CHECK_OUT');
                                $date = \Carbon\Carbon::parse($dateKey, config('attendance.timezone'))->locale('id');
                                $isLate = ! $securityGuard && $in?->attendance_status === 'LATE';
                                $approvedLeave = $historyLeaveByDate->get($dateKey);
                                $noAttendance = !$in && !$out;
                                $workingDay = ($historyScheduleByDate ?? collect())->get($dateKey, false);
                                $missing = !$approvedLeave && $noAttendance && $workingDay && !$securityGuard;
                                $incomplete = !$approvedLeave && !$noAttendance && (!$in || !$out);
                                $historyCategory = $approvedLeave ? 'leave' : ($missing ? 'missing' : ($incomplete ? 'incomplete' : ($isLate ? 'late' : 'all')));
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
                            <tr data-history-row data-history-date="{{ $dateKey }}" data-history-category="{{ $historyCategory }}">
                                <td>{{ $date->translatedFormat('D, j M') }}</td>
                                <td>{{ $in?->logged_at?->format('H:i') ?: '—' }}</td>
                                <td>{{ $out?->logged_at?->format('H:i') ?: '—' }}</td>
                                <td class="history-duration">{{ $duration }}</td>
                                <td>
                                    @if($approvedLeave)
                                        <span class="history-status on-time">{{ $requestTypeLabels[$approvedLeave->request_type] ?? 'Izin' }}</span>
                                    @elseif($missing)
                                        <span class="history-status late">{{ $date->isSameDay($today) ? 'Belum absen' : 'Tidak absen' }}</span>
                                    @elseif($noAttendance)
                                        <span class="history-status {{ $securityGuard ? 'neutral' : 'holiday' }}">{{ $securityGuard ? 'Tidak ada shift tercatat' : 'Libur' }}</span>
                                    @elseif($incomplete)
                                        <span class="history-status late">{{ !$in ? 'Belum clock in' : 'Belum clock out' }}</span>
                                    @elseif($isLate)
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
                @forelse($requestGroups as $requestGroup)
                    @if($requestGroup->count() > 1)
                        @php
                            $groupFirst = $requestGroup->first();
                            $groupLast = $requestGroup->last();
                            $groupStatuses = $requestGroup->countBy('status');
                            $groupStatus = $groupStatuses->count() === 1 ? $groupFirst->status : 'MIXED';
                            $groupStatusLabel = $groupStatus === 'MIXED' ? 'Ditinjau sebagian' : ($requestStatusLabels[$groupStatus] ?? $groupStatus);
                        @endphp
                        <details class="request-range-group">
                            <summary class="request-range-summary">
                                <span class="request-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 11h18"/></svg></span>
                                <span class="request-copy"><b>Koreksi absensi · {{ $groupFirst->attendance_date->locale('id')->translatedFormat('j M Y') }} – {{ $groupLast->attendance_date->locale('id')->translatedFormat('j M Y') }}</b><span>{{ $groupFirst->reason ?: 'Koreksi absensi' }}</span><small>{{ $requestGroup->count() }} tanggal · {{ ['CHECK_IN' => 'Clock in', 'CHECK_OUT' => 'Clock out', 'BOTH' => 'Clock in & out'][$groupFirst->correction_action] ?? 'Koreksi' }} · Lihat rincian</small></span>
                                <span class="request-status request-status-{{ strtolower($groupStatus) }}">{{ $groupStatusLabel }}</span>
                                <svg class="request-range-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                            </summary>
                            <div class="request-range-dates">
                    @endif
                    @foreach($requestGroup as $request)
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
                            @if($request->status === 'REJECTED' && filled($request->admin_note))
                                <span class="request-admin-note">Alasan admin: {{ $request->admin_note }}</span>
                            @endif
                        </div>
                        <div class="request-row-actions">
                        <span class="request-status request-status-{{ strtolower((string) $request->status) }}">{{ $status }}</span>
                        @if($request->status === 'PENDING')
                            <button type="button" class="request-edit-button" aria-label="Edit pengajuan {{ $type }} tanggal {{ $dateText }}" data-edit-request="{{ json_encode([
                                'url' => route('employee.requests.update', $request),
                                'type' => $request->request_type,
                                'start_date' => ($request->start_date ?? $request->attendance_date)?->toDateString(),
                                'end_date' => ($request->end_date ?? $request->start_date ?? $request->attendance_date)?->toDateString(),
                                'reason' => preg_replace('/^(?:Periode|Tanggal|Tanggal transaksi):[^\r\n]*\R\s*/u', '', (string) $request->reason),
                                'correction_action' => $request->correction_action,
                                'correction_time_in' => substr((string) $request->correction_time_in, 0, 5),
                                'correction_time_out' => substr((string) $request->correction_time_out, 0, 5),
                            ]) }}"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m16 4 4 4M4 20l4-1L20 7a2.83 2.83 0 0 0-4-4L4 15z"/></svg><span>Edit</span></button>
                        @endif
                        </div>
                    </div>
                    @endforeach
                    @if($requestGroup->count() > 1)
                            </div>
                        </details>
                    @endif
                @empty
                    <p class="request-empty">Belum ada pengajuan.</p>
                @endforelse
            </div>
        </section>
    </section>

    <nav class="tabbar" aria-label="Navigasi portal"><a href="#home" data-tab="home" class="active"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="m4 11 8-7 8 7v9H4z"/></svg><span>Beranda</span></a><a href="#history" data-tab="history"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M5 5h14v14H5zM8 9h8M8 13h8M8 17h5"/></svg><span>Riwayat</span></a><a href="#requests" data-tab="requests"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M6 3h9l3 3v15H6zM9 11h6M9 15h4"/></svg><span>Pengajuan</span></a></nav>

    <form id="attendance-form" method="post" action="{{ route('attendance.store') }}" hidden>@csrf<input name="action" id="attendance-action"><input name="latitude" id="attendance-latitude"><input name="longitude" id="attendance-longitude"><input name="accuracy_m" id="attendance-accuracy"><input name="face_capture" id="attendance-face-capture"></form>

    <dialog class="sheet face-sheet" id="face-sheet" aria-labelledby="face-sheet-title">
        <form class="face-form" method="dialog">
            <div class="sh">
                <div><span class="eyebrow">VERIFIKASI KEHADIRAN</span><h2 id="face-sheet-title">Daftarkan wajah</h2></div>
                <button class="icon-btn" type="button" data-close-face aria-label="Tutup"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
            </div>
            <p class="muted" id="face-sheet-description">Wajah perlu didaftarkan satu kali sebelum Anda dapat mencatat kehadiran.</p>
            <div class="face-camera"><video id="face-video" autoplay muted playsinline></video><span class="face-camera-guide" aria-hidden="true"></span></div>
            <p class="face-status" id="face-status" role="status" aria-live="polite">Menyiapkan kamera…</p>
            <label class="face-consent" id="face-consent-wrap"><input type="checkbox" id="face-consent"><span id="face-consent-text">Saya menyetujui penyimpanan foto referensi wajah secara terenkripsi untuk verifikasi absensi.</span></label>
            <div class="face-action-footer">
                <button class="primary" id="face-action" type="button" disabled>Ambil sampel wajah</button>
            </div>
        </form>
    </dialog>

    <dialog class="sheet attendance-confirm-sheet" id="attendance-confirm-sheet" aria-labelledby="attendance-confirm-title">
        <form class="attendance-confirm-form" method="dialog">
            <div class="sh">
                <div><span class="eyebrow">KONFIRMASI ABSENSI</span><h2 id="attendance-confirm-title">Periksa posisi Anda</h2></div>
                <button class="icon-btn" type="button" data-cancel-attendance-confirm aria-label="Tutup"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
            </div>
            <div class="attendance-confirm-body">
            <div class="attendance-location-status" id="attendance-location-status" role="status" aria-live="polite"><i></i><span id="attendance-location-status-label">Memeriksa posisi…</span></div>
            <div class="attendance-map-shell">
                <img class="attendance-map-static-base" id="attendance-map-static-base" alt="" aria-hidden="true" hidden>
                <div class="attendance-map" id="attendance-map" role="img" aria-label="Peta posisi absensi dan radius kantor"></div>
                <div class="attendance-map-offline" id="attendance-map-offline" hidden aria-label="Peta lokal posisi absensi dan radius kantor"></div>
                <div class="attendance-map-legend"><span><i class="is-user"></i>Posisi Anda</span><span><i class="is-office"></i>Kantor</span><span><i class="is-radius"></i>Radius kantor</span></div>
            </div>
            <div class="attendance-location-grid">
                <div class="attendance-office-summary"><span>Kantor</span><b id="attendance-office-value">—</b></div>
                <div><span>Jarak dari kantor</span><b id="attendance-distance-value">—</b></div>
                <div><span>Radius kantor</span><b id="attendance-radius-value">—</b></div>
            </div>
            <details class="attendance-gps-details">
                <summary>Detail koordinat &amp; akurasi GPS</summary>
                <b id="attendance-position-value">—</b><span id="attendance-accuracy-value">Akurasi GPS —</span>
            </details>
            </div>
            <div class="attendance-confirm-actions">
                <button class="attendance-cancel" type="button" data-cancel-attendance-confirm>Batal</button>
                <button class="primary" id="confirm-attendance" type="button">Konfirmasi &amp; absen</button>
            </div>
        </form>
    </dialog>

    <dialog class="sheet" id="request-sheet" aria-labelledby="request-sheet-title"><form method="post" action="{{ route('employee.requests.general') }}" enctype="multipart/form-data">@csrf<div class="sh"><h2 id="request-sheet-title">Pengajuan baru</h2><button class="icon-btn" type="button" data-close-request aria-label="Tutup"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div><div class="seg" role="group" aria-label="Jenis pengajuan">@foreach(($leaveTypes ?? collect()) as $leaveType)<button type="button" data-request-type="{{ $leaveType->code }}" aria-pressed="false">{{ $leaveType->name }}</button>@endforeach<button type="button" data-request-type="KLAIM" aria-pressed="false">Klaim biaya</button><button type="button" data-request-type="LEMBUR" aria-pressed="false">Lembur</button><button type="button" data-request-type="CORRECTION" aria-pressed="false">Koreksi</button></div><p class="muted" data-request-description hidden></p><input type="hidden" name="request_type" id="request-type" value="SAKIT"><div class="f2" data-request-dates><label class="f"><span data-request-date-label>Mulai</span><input type="hidden" name="start_date" value="{{ $today->toDateString() }}"><input class="ui-date-input" type="text" value="{{ $today->format('d/m/Y') }}" data-date-display data-date-target="start_date" inputmode="numeric" maxlength="10" placeholder="dd/mm/yyyy" autocomplete="off" aria-label="Tanggal mulai" required></label><label class="f" data-request-end>Selesai<input type="hidden" name="end_date" value="{{ $today->toDateString() }}"><input class="ui-date-input" type="text" value="{{ $today->format('d/m/Y') }}" data-date-display data-date-target="end_date" inputmode="numeric" maxlength="10" placeholder="dd/mm/yyyy" autocomplete="off" aria-label="Tanggal selesai" required></label></div><label class="f">Keterangan<textarea name="reason" required placeholder="Tulis alasan singkat"></textarea></label><label class="f">Lampiran <small>(opsional, maksimal {{ $attachmentMaxMb }} MB; foto JPG besar diperkecil otomatis)</small><span class="file-picker"><input class="file-input" type="file" name="attachment" accept="image/jpeg,image/png,application/pdf" data-file-input><button class="file-picker-button" type="button" data-file-trigger>Pilih berkas</button><span class="file-name" data-file-name>Belum ada file dipilih</span></span></label><button class="primary" type="submit">Kirim pengajuan</button></form></dialog>
    <dialog class="sheet" id="correction-sheet"><form method="post" action="{{ route('employee.requests.correction') }}" enctype="multipart/form-data">@csrf<div class="sh"><h2>Ajukan koreksi</h2><button class="icon-btn" type="button" data-close-correction aria-label="Tutup"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div><p class="muted">Pilih satu tanggal atau rentang maksimal 31 hari. Hari libur otomatis dilewati untuk pengajuan rentang tanggal; Satpam tetap dapat mengajukan koreksi pada hari Minggu dan hari libur. Jam, alasan, dan lampiran berlaku untuk setiap hari kerja; admin meninjau pengajuan per hari.</p><div class="correction-date-picker" data-correction-calendar data-max-date="{{ now(config('attendance.timezone'))->toDateString() }}">
    <div class="f2">
        @foreach(['attendance_date' => 'Dari tanggal', 'end_date' => 'Sampai tanggal'] as $field => $caption)
            <div class="f"><span>{{ $caption }}</span>
                <input type="hidden" name="{{ $field }}" value="{{ old($field, old('attendance_date', now(config('attendance.timezone'))->toDateString())) }}" data-correction-value="{{ $field }}">
                <button type="button" class="correction-date-trigger" data-correction-open="{{ $field }}" aria-expanded="false" aria-label="{{ $caption }} koreksi"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 11h18"/></svg><span data-correction-label="{{ $field }}">Pilih tanggal</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
            </div>
        @endforeach
    </div>
    <div class="correction-calendar" data-correction-panel hidden>
        <div class="correction-calendar-heading"><button type="button" data-correction-prev aria-label="Bulan sebelumnya">‹</button><b data-correction-month aria-live="polite"></b><button type="button" data-correction-next aria-label="Bulan berikutnya">›</button></div>
        <p data-correction-hint class="correction-calendar-hint">Pilih tanggal awal</p>
        <div class="correction-calendar-weekdays" aria-hidden="true"><span>Min</span><span>Sen</span><span>Sel</span><span>Rab</span><span>Kam</span><span>Jum</span><span>Sab</span></div>
        <div class="correction-calendar-days" data-correction-days></div>
        <div class="correction-calendar-footer"><button type="button" data-correction-today>Hari ini</button><button type="button" data-correction-close>Selesai</button></div>
    </div>
</div><div class="seg" role="group" aria-label="Bagian yang dikoreksi"><button type="button" data-correction="CHECK_IN" aria-pressed="true">Clock in</button><button type="button" data-correction="CHECK_OUT" aria-pressed="false">Clock out</button><button type="button" data-correction="BOTH" aria-pressed="false">Keduanya</button></div><input type="hidden" name="correction_action" id="correction-action" value="CHECK_IN"><div class="f2"><label class="f" id="time-in-field">Jam clock in<input class="ui-time-input" type="text" name="correction_time_in" value="07:45" data-time-input inputmode="numeric" maxlength="5" placeholder="07:45" autocomplete="off"></label><label class="f" id="time-out-field" hidden>Jam clock out<input class="ui-time-input" type="text" name="correction_time_out" data-time-input inputmode="numeric" maxlength="5" placeholder="16:00" autocomplete="off"></label></div><label class="f">Alasan<textarea name="reason" required placeholder="Contoh: lokasi sudah benar, tetapi absensi gagal tercatat."></textarea></label><label class="f">Lampiran <small>(opsional, maksimal {{ $attachmentMaxMb }} MB; foto JPG besar diperkecil otomatis)</small><span class="file-picker"><input class="file-input" type="file" name="attachment" accept="image/jpeg,image/png,application/pdf" data-file-input><button class="file-picker-button" type="button" data-file-trigger>Pilih berkas</button><span class="file-name" data-file-name>Belum ada file dipilih</span></span></label><button class="primary" type="submit">Kirim pengajuan</button></form></dialog>
    <dialog class="sheet" id="edit-request-sheet" aria-labelledby="edit-request-title">
        <form method="post" enctype="multipart/form-data">
            @csrf
            @method('PATCH')
            <div class="sh"><h2 id="edit-request-title">Edit pengajuan</h2><button class="icon-btn" type="button" data-close-edit-request aria-label="Tutup">×</button></div>
            <p class="muted">Perubahan dapat disimpan selama pengajuan masih menunggu persetujuan.</p>
            <label class="f">Tanggal mulai<input type="date" name="start_date" required></label>
            <label class="f" data-edit-end>Tanggal selesai<input type="date" name="end_date" required></label>
            <div data-edit-correction>
                <label class="f">Bagian yang dikoreksi<select name="correction_action"><option value="CHECK_IN">Clock in</option><option value="CHECK_OUT">Clock out</option><option value="BOTH">Keduanya</option></select></label>
                <label class="f" data-edit-time-in>Jam clock in<input type="time" name="correction_time_in"></label>
                <label class="f" data-edit-time-out>Jam clock out<input type="time" name="correction_time_out"></label>
            </div>
            <label class="f">Alasan<textarea name="reason" required maxlength="2000"></textarea></label>
            <label class="f">Ganti lampiran <small>Opsional · JPG, PNG, PDF, maksimal {{ $attachmentMaxMb }} MB. Foto JPG besar diperkecil otomatis. Kosongkan untuk mempertahankan lampiran lama.</small><input type="file" name="attachment" accept="image/jpeg,image/png,application/pdf"></label>
            <button class="primary" type="submit">Simpan perubahan</button>
        </form>
    </dialog>
    <div class="toast" id="toast" role="status" aria-live="polite"></div>
</section>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="anonymous">
<script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="anonymous"></script>
<script src="{{ asset('request-attachment.js') }}?v={{ filemtime(public_path('request-attachment.js')) }}" data-max-bytes="{{ config('attendance.request_attachment_max_kb') * 1024 }}"></script>
<script src="{{ asset('attendance-location.js') }}?v={{ filemtime(public_path('attendance-location.js')) }}"></script>
<script src="{{ asset('correction-calendar.js') }}?v={{ filemtime(public_path('correction-calendar.js')) }}"></script>
<script src="{{ asset('announcement-preview.js') }}?v={{ filemtime(public_path('announcement-preview.js')) }}"></script>
<script src="{{ asset('history-month-picker.js') }}?v={{ filemtime(public_path('history-month-picker.js')) }}"></script>
<script>
(() => {
    const editSheet = document.querySelector('#edit-request-sheet');
    const editForm = editSheet?.querySelector('form');
    const syncEditTimes = () => {
        const action = editForm.elements.correction_action.value;
        [['in', 'CHECK_IN'], ['out', 'CHECK_OUT']].forEach(([suffix, value]) => {
            const show = action === value || action === 'BOTH';
            const field = editForm.querySelector('[data-edit-time-' + suffix + ']');
            field.hidden = !show;
            field.querySelector('input').disabled = !show;
            field.querySelector('input').required = show;
        });
    };
    document.querySelectorAll('[data-edit-request]').forEach(button => button.addEventListener('click', () => {
        const data = JSON.parse(button.dataset.editRequest);
        editForm.reset();
        editForm.action = data.url;
        ['start_date', 'end_date', 'reason', 'correction_action', 'correction_time_in', 'correction_time_out'].forEach(name => { editForm.elements[name].value = data[name] || ''; });
        const correction = data.type === 'ATTENDANCE_ERROR';
        const single = correction || data.type === 'KLAIM';
        editForm.querySelector('[data-edit-end]').hidden = single;
        editForm.elements.end_date.disabled = single;
        editForm.querySelector('[data-edit-correction]').hidden = !correction;
        editForm.querySelectorAll('[data-edit-correction] input, [data-edit-correction] select').forEach(input => { input.disabled = !correction; input.required = false; });
        if (correction) syncEditTimes();
        editSheet.showModal();
    }));
    editForm?.elements.correction_action.addEventListener('change', syncEditTimes);
    document.querySelector('[data-close-edit-request]')?.addEventListener('click', () => editSheet.close());
    let hold = null;
    const geofenceChip = document.querySelector('#geofence-chip');
    const dashboardLocationRefresh = document.querySelector('#refresh-dashboard-location');
    const dashboardLocationError = document.querySelector('#dashboard-location-error');
    const label = document.querySelector('#attendance-action-status');
    const toast = document.querySelector('#toast');
    const actionButtons = [...document.querySelectorAll('[data-attendance-action]')];
    const available = { CHECK_IN: @json($canCheckIn), CHECK_OUT: @json($canCheckOut) };
    const faceSheet = document.querySelector('#face-sheet');
    const faceVideo = document.querySelector('#face-video');
    const faceStatus = document.querySelector('#face-status');
    const faceAction = document.querySelector('#face-action');
    const faceConsent = document.querySelector('#face-consent');
    const faceConsentWrap = document.querySelector('#face-consent-wrap');
    const faceConsentText = document.querySelector('#face-consent-text');
    const faceTitle = document.querySelector('#face-sheet-title');
    const faceDescription = document.querySelector('#face-sheet-description');
    const faceRegistrationLabel = document.querySelector('#face-registration-label');
    const faceCaptureInput = document.querySelector('#attendance-face-capture');
    const attendanceConfirmSheet = document.querySelector('#attendance-confirm-sheet');
    const attendanceConfirmButton = document.querySelector('#confirm-attendance');
    const attendanceLocationStatus = document.querySelector('#attendance-location-status');
    const attendanceLocationStatusLabel = document.querySelector('#attendance-location-status-label');
    const attendancePositionValue = document.querySelector('#attendance-position-value');
    const attendanceAccuracyValue = document.querySelector('#attendance-accuracy-value');
    const attendanceOfficeValue = document.querySelector('#attendance-office-value');
    const attendanceDistanceValue = document.querySelector('#attendance-distance-value');
    const attendanceRadiusValue = document.querySelector('#attendance-radius-value');
    const attendanceMapElement = document.querySelector('#attendance-map');
    const attendanceMapStaticBase = document.querySelector('#attendance-map-static-base');
    const attendanceMapOffline = document.querySelector('#attendance-map-offline');
    let selectedAction = @json($defaultAction ?? 'CHECK_IN');
    let submitted = false;
    let toastTimer;
    let faceEnrolled = @json($faceEnrolled);
    const faceRequired = @json($faceRequired);
    const attendanceConfirmationEnabled = @json($attendanceConfirmationEnabled ?? true);
    let faceMode = 'enroll';
    let faceStream = null;
    let cameraAttempt = 0;
    let pendingFaceCapture = null;
    let pendingAttendancePosition = null;
    let pendingLocationStatus = null;
    let attendanceMap = null;
    let attendanceMapOverlay = null;
    let attendanceMapImageTimer = null;
    let attendanceMapImageAttempt = 0;
    let attendanceMapImageLoaded = false;
    let attendanceMapImageUrl = '';
    const attendanceMapImageCache = new Map();
    const attendanceMapImageCacheLimit = 8;
    let faceBusy = false;
    let faceSubmitInProgress = false;
    let locationRetryInProgress = false;
    let locationRetryAttempt = 0;
    let locationStatusAttempt = 0;
    let geofenceCheckInProgress = false;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const showToast = (message) => { toast.textContent = message; toast.classList.add('show'); clearTimeout(toastTimer); toastTimer = setTimeout(() => toast.classList.remove('show'), 4200); };
    const setFaceStatus = (message, kind = '') => { if (!faceStatus) return; faceStatus.textContent = message; faceStatus.className = 'face-status' + (kind ? ' ' + kind : ''); };
    const stopFaceCamera = () => { cameraAttempt += 1; faceStream?.getTracks().forEach((track) => track.stop()); faceStream = null; if (faceVideo) faceVideo.srcObject = null; };
    const startFaceCamera = async () => {
        if (!navigator.mediaDevices?.getUserMedia) throw new Error('Perangkat ini tidak mendukung kamera.');
        stopFaceCamera();
        const attempt = cameraAttempt;
        let timer;
        try {
            await Promise.race([
                (async () => {
                    const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } }, audio: false });
                    if (attempt !== cameraAttempt) { stream.getTracks().forEach((track) => track.stop()); return; }
                    faceStream = stream;
                    if (!faceVideo) throw new Error('Tampilan kamera tidak tersedia. Muat ulang halaman.');
                    faceVideo.srcObject = stream;
                    await faceVideo.play();
                })(),
                new Promise((resolve, reject) => {
                    timer = setTimeout(() => reject(new Error('Kamera belum merespons. Izinkan akses kamera untuk situs ini, lalu coba lagi.')), 15000);
                }),
            ]);
            return attempt === cameraAttempt;
        } catch (error) {
            if (attempt === cameraAttempt) stopFaceCamera();
            throw error;
        } finally {
            clearTimeout(timer);
        }
    };
    const captureFace = () => {
        if (!faceVideo || faceVideo.readyState < 2 || !faceVideo.videoWidth || !faceVideo.videoHeight) throw new Error('Kamera belum siap.');
        const canvas = document.createElement('canvas');
        const maxDimension = 960;
        const scale = Math.min(1, maxDimension / Math.max(faceVideo.videoWidth, faceVideo.videoHeight));
        canvas.width = Math.max(1, Math.round(faceVideo.videoWidth * scale));
        canvas.height = Math.max(1, Math.round(faceVideo.videoHeight * scale));
        const context = canvas.getContext('2d', { alpha: false });
        if (!context) throw new Error('Kamera tidak dapat mengambil foto.');
        context.drawImage(faceVideo, 0, 0, canvas.width, canvas.height);
        return canvas.toDataURL('image/jpeg', .84);
    };
    const closeFaceSheet = () => { stopFaceCamera(); pendingFaceCapture = null; faceBusy = false; faceSubmitInProgress = false; if (faceSheet?.open) faceSheet.close(); };
    const failFaceAttendance = (message) => { closeFaceSheet(); if (submitted) failHold(message); };
    const closeAttendanceConfirmation = (message = '') => {
        locationRetryAttempt += 1;
        locationRetryInProgress = false;
        pendingFaceCapture = null;
        pendingAttendancePosition = null;
        pendingLocationStatus = null;
        if (attendanceConfirmSheet?.open) attendanceConfirmSheet.close();
        if (message && submitted) failHold(message);
    };
    const fetchLocationStatus = async (position) => {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 12000);
        try {
        const response = await fetch('{{ route('location.status') }}', {
            signal: controller.signal,
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ latitude: position.coords.latitude, longitude: position.coords.longitude }),
        });
        if ([401, 419].includes(response.status)) throw new Error('Sesi sudah berakhir. Silakan masuk kembali untuk memeriksa lokasi.');
        const result = await response.json().catch(() => { throw new Error('Server belum dapat memeriksa lokasi. Silakan coba lagi.'); });
        if (!response.ok) throw new Error(result.message || 'Status lokasi gagal diperiksa.');
        return result;
        } catch (error) {
            if (error.name === 'AbortError') throw new Error('Pemeriksaan lokasi terlalu lama. Silakan coba lagi.');
            if (error instanceof TypeError) throw new Error('Koneksi ke server terputus. Periksa koneksi internet, lalu coba lagi.');
            throw error;
        } finally {
            clearTimeout(timer);
        }
    };
    const getAttendancePosition = (options) => {
        if (typeof window.getFreshAttendancePosition !== 'function') {
            return Promise.reject(new Error('Fitur lokasi belum termuat. Muat ulang halaman, lalu coba lagi.'));
        }
        return window.getFreshAttendancePosition(options);
    };
    const setAttendancePosition = (position) => {
        pendingAttendancePosition = position;
        document.querySelector('#attendance-latitude').value = position.coords.latitude;
        document.querySelector('#attendance-longitude').value = position.coords.longitude;
        document.querySelector('#attendance-accuracy').value = position.coords.accuracy || '';
    };
    const attendanceMapImageEndpoint = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/export';
    const attendanceMapImageTimeout = 6000;
    const renderOfflineMap = (visible = false, note = 'Peta dasar offline · posisi dan radius tetap terlihat') => {
        if (!attendanceMapOffline) return;
        const position = pendingAttendancePosition;
        const status = pendingLocationStatus || {};
        const userLat = Number(position?.coords?.latitude);
        const userLng = Number(position?.coords?.longitude);
        const officeLat = Number(status.office_latitude);
        const officeLng = Number(status.office_longitude);
        const hasUser = Number.isFinite(userLat) && Number.isFinite(userLng);
        const hasOffice = Number.isFinite(officeLat) && Number.isFinite(officeLng);
        if (!hasUser) {
            attendanceMapOffline.innerHTML = '<span class="attendance-map-offline-note">Lokasi Anda belum tersedia.</span>';
            attendanceMapOffline.hidden = !visible;
            return;
        }

        const centerLat = hasOffice ? (userLat + officeLat) / 2 : userLat;
        const centerLng = hasOffice ? (userLng + officeLng) / 2 : userLng;
        const metersPerLng = 111320 * Math.cos(centerLat * Math.PI / 180);
        const toMeters = (lat, lng) => ({
            x: (lng - centerLng) * metersPerLng,
            y: (lat - centerLat) * 110540,
        });
        const userPoint = toMeters(userLat, userLng);
        const officePoint = hasOffice ? toMeters(officeLat, officeLng) : null;
        const radius = Math.max(1, Number(status.radius_m) || 100);
        const extent = Math.max(
            radius,
            Math.abs(userPoint.x),
            Math.abs(userPoint.y),
            officePoint ? Math.abs(officePoint.x) : 0,
            officePoint ? Math.abs(officePoint.y) : 0,
            35,
        ) * 1.45;
        const project = (point) => ({
            x: 50 + (point.x / extent) * 43,
            y: 50 - (point.y / extent) * 43,
        });
        const user = project(userPoint);
        const office = officePoint ? project(officePoint) : null;
        const radiusPx = Math.min(44, Math.max(8, (radius / extent) * 43));
        const line = office ? `<line x1="${office.x.toFixed(2)}" y1="${office.y.toFixed(2)}" x2="${user.x.toFixed(2)}" y2="${user.y.toFixed(2)}" />` : '';
        const officeMarker = office ? `<circle class="offline-office" cx="${office.x.toFixed(2)}" cy="${office.y.toFixed(2)}" r="4.2" /><text x="${(office.x + 5).toFixed(2)}" y="${(office.y - 5).toFixed(2)}">Kantor</text>` : '';
        attendanceMapOffline.innerHTML = `<span class="attendance-map-offline-note">${note}</span><svg viewBox="0 0 100 100" role="img" aria-label="Posisi Anda, kantor, dan radius absensi"><defs><pattern id="offline-map-grid" width="10" height="10" patternUnits="userSpaceOnUse"><path d="M 10 0 L 0 0 0 10" fill="none" stroke="#dfe5e8" stroke-width=".55" /></pattern></defs><rect width="100" height="100" fill="url(#offline-map-grid)" />${office ? `<circle class="offline-radius" cx="${office.x.toFixed(2)}" cy="${office.y.toFixed(2)}" r="${radiusPx.toFixed(2)}" />` : ''}${line}<circle class="offline-user" cx="${user.x.toFixed(2)}" cy="${user.y.toFixed(2)}" r="4.2" /><text x="${(user.x + 5).toFixed(2)}" y="${(user.y - 5).toFixed(2)}">Anda</text>${officeMarker}</svg>`;
        attendanceMapOffline.hidden = !visible;
    };
    const hideOfflineMap = () => {
        if (attendanceMapOffline) attendanceMapOffline.hidden = true;
    };
    const buildAttendanceMapImageUrl = (bounds) => {
        const southWest = bounds.getSouthWest();
        const northEast = bounds.getNorthEast();
        const width = Math.min(900, Math.max(520, Math.round(attendanceMapElement?.clientWidth || 640) * 2));
        const height = Math.min(600, Math.max(380, Math.round(attendanceMapElement?.clientHeight || 220) * 2));
        const params = new URLSearchParams({
            bbox: [southWest.lng, southWest.lat, northEast.lng, northEast.lat].map((value) => Number(value).toFixed(7)).join(','),
            bboxSR: '4326',
            imageSR: '4326',
            size: `${width},${height}`,
            format: 'png32',
            transparent: 'false',
            f: 'image',
        });
        return `${attendanceMapImageEndpoint}?${params.toString()}`;
    };
    const loadAttendanceMapImage = (bounds) => {
        if (!attendanceMap) return;
        clearTimeout(attendanceMapImageTimer);
        const attempt = ++attendanceMapImageAttempt;
        const imageUrl = buildAttendanceMapImageUrl(bounds);
        const cached = attendanceMapImageCache.get(imageUrl);
        const rememberAttendanceMapImage = () => {
            attendanceMapImageCache.delete(imageUrl);
            attendanceMapImageCache.set(imageUrl, true);
            while (attendanceMapImageCache.size > attendanceMapImageCacheLimit) {
                const oldestUrl = attendanceMapImageCache.keys().next().value;
                if (!oldestUrl) break;
                attendanceMapImageCache.delete(oldestUrl);
            }
        };
        const markImageLoaded = () => {
            if (attempt !== attendanceMapImageAttempt) return;
            attendanceMapImageLoaded = true;
            if (attendanceMapStaticBase) attendanceMapStaticBase.hidden = false;
            attendanceMapElement?.classList.remove('is-unavailable');
            hideOfflineMap();
            rememberAttendanceMapImage();
        };
        const markImageFailed = () => {
            if (attempt !== attendanceMapImageAttempt) return;
            attendanceMapImageLoaded = false;
            attendanceMapElement?.classList.add('is-unavailable');
            if (attendanceMapStaticBase) attendanceMapStaticBase.hidden = true;
            renderOfflineMap(true, 'Peta online tidak tersedia · posisi dan radius tetap terlihat');
        };

        if (attendanceMapImageUrl === imageUrl && attendanceMapStaticBase?.complete && attendanceMapStaticBase.naturalWidth > 0) {
            attendanceMapImageLoaded = true;
            hideOfflineMap();
            return;
        }

        attendanceMapImageLoaded = false;
        renderOfflineMap(true, 'Memuat peta…');
        attendanceMapElement?.classList.remove('is-unavailable');
        if (attendanceMapStaticBase) {
            attendanceMapStaticBase.hidden = false;
            attendanceMapStaticBase.onload = markImageLoaded;
            attendanceMapStaticBase.onerror = markImageFailed;
            attendanceMapStaticBase.decoding = 'async';
            attendanceMapStaticBase.loading = 'eager';
            attendanceMapImageUrl = imageUrl;
            attendanceMapStaticBase.src = imageUrl;
        }
        if (cached === true || (attendanceMapStaticBase?.complete && attendanceMapStaticBase.naturalWidth > 0)) {
            markImageLoaded();
            return;
        }
        attendanceMapImageTimer = setTimeout(() => {
            if (attempt !== attendanceMapImageAttempt || attendanceMapImageLoaded) return;
            markImageFailed();
        }, attendanceMapImageTimeout);
    };
    const displayOfficeName = (value) => String(value || '').trim()
        .replace(/^kantor\s+cabang\b\s*/i, 'KC. ')
        .replace(/^kc\.\s*/i, 'KC. ');
    const renderAttendanceMap = () => {
        if (!attendanceMapElement) return;
        const position = pendingAttendancePosition;
        const status = pendingLocationStatus || {};
        const userCoords = position ? [Number(position.coords.latitude), Number(position.coords.longitude)] : null;
        const officeCoords = [Number(status.office_latitude), Number(status.office_longitude)];
        const hasUser = userCoords?.every(Number.isFinite);
        const hasOffice = officeCoords.every(Number.isFinite);
        if (!window.L || !hasUser) {
            renderOfflineMap(true);
            return;
        }
        if (!attendanceMap) {
            attendanceMap = L.map(attendanceMapElement, { zoomControl: false, attributionControl: true, dragging: true, scrollWheelZoom: false });
            L.control.zoom({ position: 'topright' }).addTo(attendanceMap);
            attendanceMap.attributionControl.addAttribution('Map data &copy; Esri');
        }
        attendanceMapOverlay?.clearLayers();
        const layers = [];
        const userMarker = L.circleMarker(userCoords, { radius: 8, color: '#fff', weight: 3, fillColor: '#2476d2', fillOpacity: 1 }).bindTooltip('Posisi Anda', { direction: 'top', offset: [0, -8] });
        layers.push(userMarker);
        const bounds = L.latLngBounds([userCoords]);
        if (hasOffice) {
            const officeMarker = L.circleMarker(officeCoords, { radius: 8, color: '#fff', weight: 3, fillColor: '#1f1f22', fillOpacity: 1 }).bindTooltip(displayOfficeName(status.office_name) || 'Kantor', { direction: 'top', offset: [0, -8] });
            layers.push(officeMarker);
            bounds.extend(officeCoords);
            if (Number.isFinite(Number(status.radius_m)) && Number(status.radius_m) > 0) {
                const radiusMeters = Number(status.radius_m);
                const radiusCircle = L.circle(officeCoords, { radius: radiusMeters, color: '#198754', weight: 2, fillColor: '#198754', fillOpacity: .13 });
                layers.push(radiusCircle);
                bounds.extend(L.latLng(officeCoords).toBounds(radiusMeters));
            }
        }
        attendanceMapOverlay = L.layerGroup(layers).addTo(attendanceMap);
        const fitAttendanceMap = () => {
            if (!attendanceMap) return;
            attendanceMap.invalidateSize({ pan: false, animate: false });
            attendanceMap.fitBounds(bounds, { padding: [24, 24], maxZoom: hasOffice ? 17 : 16, animate: false });
        };
        fitAttendanceMap();
        loadAttendanceMapImage(attendanceMap.getBounds());
        renderOfflineMap(!attendanceMapImageLoaded, 'Memuat peta…');
        requestAnimationFrame(fitAttendanceMap);
        setTimeout(fitAttendanceMap, 120);
        setTimeout(fitAttendanceMap, 420);
        setTimeout(fitAttendanceMap, 800);
    };
    const renderAttendanceConfirmation = () => {
        if (!attendanceConfirmationEnabled
            && ['within', 'disabled'].includes(pendingLocationStatus?.status)
            && (!faceRequired || Boolean(pendingFaceCapture))) {
            attendanceConfirmSheet?.close();
            confirmAttendance();
            return;
        }
        if (!attendanceConfirmSheet || typeof attendanceConfirmSheet.showModal !== 'function') throw new Error('Konfirmasi absensi tidak dapat dibuka. Muat ulang halaman, lalu coba lagi.');
        const position = pendingAttendancePosition;
        const status = pendingLocationStatus || {};
        const statusClass = ['within', 'outside', 'disabled', 'unmapped'].includes(status.status) ? status.status : 'unmapped';
        const statusLabel = {
            within: 'Posisi berada dalam radius kantor.',
            outside: 'Posisi di luar radius. Periksa akurasi GPS, lalu perbarui lokasi.',
            disabled: 'Radius kantor sedang nonaktif.',
            unmapped: 'Kantor untuk akun ini belum dipetakan.',
        }[statusClass];
        attendanceLocationStatus?.classList.remove('is-within', 'is-outside', 'is-disabled', 'is-unmapped');
        attendanceLocationStatus?.classList.add('is-' + statusClass);
        if (attendanceLocationStatusLabel) attendanceLocationStatusLabel.textContent = statusLabel;
        if (attendancePositionValue) attendancePositionValue.textContent = position ? `${Number(position.coords.latitude).toFixed(6)}, ${Number(position.coords.longitude).toFixed(6)}` : '—';
        if (attendanceAccuracyValue) attendanceAccuracyValue.textContent = Number.isFinite(Number(position?.coords?.accuracy))
            ? `Perkiraan akurasi GPS ±${Math.round(Number(position.coords.accuracy))} m`
            : 'Akurasi GPS belum tersedia';
        if (attendanceOfficeValue) attendanceOfficeValue.textContent = displayOfficeName(status.office_name) || @json(\App\Models\Office::displayName($officeName));
        if (attendanceDistanceValue) attendanceDistanceValue.textContent = formatLocationDistance(status.distance_m);
        if (attendanceRadiusValue) attendanceRadiusValue.textContent = Number.isFinite(Number(status.radius_m)) ? `${Math.round(Number(status.radius_m))} m` : (status.status === 'disabled' ? 'Nonaktif' : '—');
        const canConfirm = ['within', 'disabled'].includes(statusClass) && (!faceRequired || Boolean(pendingFaceCapture));
        if (attendanceConfirmButton) {
            attendanceConfirmButton.disabled = locationRetryInProgress || (!canConfirm && statusClass !== 'outside');
            attendanceConfirmButton.textContent = locationRetryInProgress ? 'Memperbarui lokasi…'
                : canConfirm ? 'Konfirmasi & absen'
                : statusClass === 'outside' ? 'Perbarui lokasi' : 'Tidak dapat absen';
        }
        if (attendanceConfirmSheet && !attendanceConfirmSheet.open) attendanceConfirmSheet.showModal();
        if (label) label.textContent = statusClass === 'outside' ? 'Periksa lokasi' : 'Konfirmasi absensi';
        requestAnimationFrame(renderAttendanceMap);
    };
    const confirmAttendance = async () => {
        if (pendingLocationStatus?.status === 'outside') {
            if (locationRetryInProgress) return;
            const attempt = ++locationRetryAttempt;
            locationStatusAttempt += 1;
            locationRetryInProgress = true;
            renderAttendanceConfirmation();
            try {
                const position = await getAttendancePosition();
                const status = await fetchLocationStatus(position);
                if (attempt !== locationRetryAttempt || !attendanceConfirmSheet?.open) return;
                setAttendancePosition(position);
                pendingLocationStatus = status;
                renderLocationStatus(status);
                if (['within', 'disabled'].includes(status.status)) {
                    if (faceRequired) {
                        attendanceConfirmSheet?.close();
                        if (label) label.textContent = 'Verifikasi wajah';
                        await openFaceSheet('verify', position);
                    } else {
                        renderAttendanceConfirmation();
                    }
                } else {
                    renderAttendanceConfirmation();
                }
            } catch (error) {
                if (attempt === locationRetryAttempt) showToast(error.message || 'Lokasi belum dapat diperbarui.');
            } finally {
                if (attempt === locationRetryAttempt) {
                    locationRetryInProgress = false;
                    if (attendanceConfirmSheet?.open) renderAttendanceConfirmation();
                }
            }
            return;
        }
        if ((faceRequired && !pendingFaceCapture) || !pendingLocationStatus || !['within', 'disabled'].includes(pendingLocationStatus.status) || faceSubmitInProgress) return;
        faceCaptureInput.value = faceRequired ? pendingFaceCapture : '';
        faceSubmitInProgress = true;
        attendanceConfirmButton && (attendanceConfirmButton.disabled = true);
        attendanceConfirmButton && (attendanceConfirmButton.innerHTML = '<span class="button-spinner" aria-hidden="true"></span> Mengirim');
        if (label) label.textContent = 'Menyimpan absensi…';
        document.querySelector('#attendance-form')?.submit();
    };
    const setFaceMode = (mode) => {
        faceMode = mode;
        pendingFaceCapture = null;
        if (faceConsent) faceConsent.checked = false;
        if (faceConsentWrap) faceConsentWrap.hidden = mode !== 'enroll';
        if (faceConsentText) faceConsentText.textContent = mode === 'enroll'
            ? 'Saya menyetujui penyimpanan foto referensi wajah secara terenkripsi untuk verifikasi absensi.'
            : 'Saya menyetujui penggunaan foto wajah ini untuk verifikasi absensi.';
        if (faceTitle) faceTitle.textContent = mode === 'enroll' ? 'Daftarkan wajah' : 'Verifikasi wajah';
        if (faceDescription) faceDescription.textContent = mode === 'enroll'
            ? 'Wajah perlu didaftarkan satu kali sebelum Anda dapat mencatat kehadiran.'
            : 'Posisikan wajah Anda di tengah bingkai agar verifikasi berjalan lancar.';
        if (faceAction) {
            faceAction.textContent = mode === 'enroll' ? 'Ambil sampel wajah' : 'Verifikasi & absen';
            faceAction.disabled = mode === 'enroll';
        }
        setFaceStatus('Menyiapkan kamera…');
    };
    const enrollFace = async () => {
        if (!pendingFaceCapture || !faceConsent?.checked || faceBusy) return;
        faceBusy = true;
        faceAction.disabled = true;
        faceAction.innerHTML = '<span class="button-spinner" aria-hidden="true"></span> Menyimpan';
        setFaceStatus('Menyimpan template wajah…');
        try {
            const response = await fetch('{{ route('face.enroll') }}', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ capture: pendingFaceCapture, consent: true }) });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'Pendaftaran wajah gagal.');
            faceEnrolled = true;
            if (faceRegistrationLabel) faceRegistrationLabel.textContent = 'terdaftar';
            closeFaceSheet();
            if (label && !submitted) label.textContent = actionLabel(selectedAction);
            showToast('Wajah berhasil terdaftar. Anda sudah dapat absen.');
        } catch (error) {
            faceAction.disabled = false;
            faceAction.textContent = 'Daftarkan wajah';
            setFaceStatus(error.message || 'Pendaftaran wajah gagal.', 'is-error');
        } finally {
            faceBusy = false;
        }
    };
    const scanFace = async () => {
        if (faceBusy) return;
        if (faceMode === 'enroll' && !faceConsent?.checked) {
            setFaceStatus('Centang persetujuan terlebih dahulu untuk melanjutkan.', 'is-error');
            return;
        }
        faceBusy = true;
        faceAction.disabled = true;
        faceAction.innerHTML = '<span class="button-spinner" aria-hidden="true"></span> Memindai';
        setFaceStatus(faceMode === 'enroll' ? 'Memindai wajah…' : 'Memindai dan mencocokkan wajah…');
        try {
            const capture = captureFace();
            if (faceMode === 'enroll') {
                pendingFaceCapture = capture;
                faceAction.disabled = !faceConsent?.checked;
                faceAction.textContent = 'Daftarkan wajah';
                setFaceStatus(faceConsent?.checked ? 'Foto siap. Lanjutkan pendaftaran.' : 'Foto siap. Centang persetujuan untuk melanjutkan.');
            } else {
                setFaceStatus('Memeriksa wajah di server…');
                const response = await fetch('{{ route('face.verify') }}', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ capture }),
                });
                const result = await response.json();
                if (!response.ok) throw new Error(result.message || 'Wajah tidak cocok.');
                pendingFaceCapture = capture;
                setFaceStatus(`Wajah cocok ${Number(result.score).toFixed(1)}%. Menyiapkan konfirmasi lokasi…`);
                stopFaceCamera();
                faceSheet?.close();
                renderAttendanceConfirmation();
            }
        } catch (error) {
            faceAction.disabled = false;
            faceAction.textContent = faceMode === 'enroll' ? 'Ambil sampel wajah' : 'Coba lagi';
            setFaceStatus(error.message || 'Wajah belum dapat dipindai.', 'is-error');
            if (faceMode === 'verify' && !faceSheet?.open) {
                closeAttendanceConfirmation();
                failHold(error.message || 'Konfirmasi absensi gagal dibuka. Silakan coba lagi.');
            }
        } finally {
            faceBusy = false;
        }
    };
    const openFaceSheet = async (mode, position = null) => {
        try {
            if (!faceSheet || typeof faceSheet.showModal !== 'function') throw new Error('Dialog kamera tidak tersedia. Muat ulang halaman atau gunakan browser terbaru.');
            setFaceMode(mode);
            if (!faceSheet.open) faceSheet.showModal();
            if (!await startFaceCamera() || !faceSheet.open) return;
            setFaceStatus(mode === 'enroll'
                ? 'Centang persetujuan, lalu posisikan satu wajah di dalam bingkai.'
                : 'Posisikan satu wajah di dalam bingkai, lalu mulai verifikasi.');
            if (faceAction) faceAction.disabled = mode === 'enroll' && !faceConsent?.checked;
        } catch (error) {
            setFaceStatus(error.message || 'Kamera tidak dapat digunakan.', 'is-error');
            faceAction && (faceAction.disabled = mode === 'enroll' && !faceConsent?.checked);
            if (mode === 'verify') failFaceAttendance(error.message || 'Verifikasi wajah gagal.');
        }
    };
    const renderGeofence = (status, label) => { if (!geofenceChip) return; geofenceChip.classList.remove('chip-pending', 'chip-within', 'chip-outside', 'chip-disabled', 'chip-unmapped'); geofenceChip.classList.add('chip-' + status); geofenceChip.textContent = label; };
    const formatLocationDistance = (value) => {
        if (value === null || value === undefined || value === '' || !Number.isFinite(Number(value))) return '—';
        const meters = Number(value);
        return meters >= 1000
            ? `${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 1 }).format(meters / 1000)} km`
            : `${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(meters)} m`;
    };
    const renderLocationStatus = (result) => {
        if (dashboardLocationError) dashboardLocationError.hidden = true;
        renderGeofence(result.status, result.status === 'outside' && Number.isFinite(Number(result.distance_m))
            ? `Di luar area · ${formatLocationDistance(result.distance_m)}`
            : result.label);
    };
    const checkGeofence = async () => {
        if (!geofenceChip || geofenceChip.dataset.enabled !== '1' || submitted || geofenceCheckInProgress) return;
        if (!navigator.geolocation) { renderGeofence('unmapped', 'Lokasi tidak tersedia'); return; }
        const attempt = ++locationStatusAttempt;
        geofenceCheckInProgress = true;
        if (dashboardLocationRefresh) {
            dashboardLocationRefresh.disabled = true;
            dashboardLocationRefresh.textContent = 'Memperbarui lokasi…';
        }
        if (dashboardLocationError) dashboardLocationError.hidden = true;
        renderGeofence('pending', 'Memeriksa lokasi…');
        try {
            const position = await getAttendancePosition({ timeoutMs: 5000 });
            if (attempt !== locationStatusAttempt) return;
            const result = await fetchLocationStatus(position);
            if (attempt === locationStatusAttempt) renderLocationStatus(result);
        } catch (error) {
            if (attempt === locationStatusAttempt) {
                renderGeofence('unmapped', 'Lokasi belum terkonfirmasi');
                if (dashboardLocationError) {
                    dashboardLocationError.textContent = error.message || 'Lokasi belum tersedia. Periksa izin lokasi, lalu coba lagi.';
                    dashboardLocationError.hidden = false;
                }
            }
        } finally {
            geofenceCheckInProgress = false;
            if (dashboardLocationRefresh) {
                dashboardLocationRefresh.disabled = false;
                dashboardLocationRefresh.textContent = 'Perbarui lokasi';
            }
        }
    };
    const actionLabel = () => 'Ketuk tombol untuk mencatat kehadiran';
    const setAction = (action) => {
        if (!available[action] || submitted) return;
        selectedAction = action;
        hold = actionButtons.find((button) => button.dataset.attendanceAction === action);
        if (label) label.textContent = actionLabel(action);
    };
    const resetHold = () => {
        if (submitted) return;
        actionButtons.forEach((button) => { button.disabled = !available[button.dataset.attendanceAction]; });
    };
    const failHold = (message) => {
        submitted = false;
        hold?.classList.remove('checking');
        hold?.removeAttribute('aria-busy');
        if (hold && available[selectedAction]) hold.disabled = false;
        resetHold();
        setAction(selectedAction);
        showToast(message);
    };
    const completeHold = async () => {
        if (!hold || submitted || !available[selectedAction]) return;
        if (faceRequired && !faceEnrolled) {
            openFaceSheet('enroll');
            return;
        }
        submitted = true;
        locationStatusAttempt += 1;
        hold.classList.add('checking');
        hold.setAttribute('aria-busy', 'true');
        actionButtons.forEach((button) => { button.disabled = true; });
        if (label) label.textContent = 'Memeriksa lokasi…';
        try {
            const position = await getAttendancePosition();
            document.querySelector('#attendance-action').value = selectedAction;
            setAttendancePosition(position);
            pendingLocationStatus = await fetchLocationStatus(position);
            renderLocationStatus(pendingLocationStatus);
            if (pendingLocationStatus.status === 'outside') {
                hold.classList.remove('checking');
                renderAttendanceConfirmation();
                return;
            }
            hold.classList.remove('checking');
            if (faceRequired) {
                if (label) label.textContent = 'Verifikasi wajah';
                await openFaceSheet('verify', position);
            } else {
                renderAttendanceConfirmation();
            }
        } catch (error) {
            failHold(error.message || 'Status lokasi belum tersedia.');
        }
    };
    faceAction?.addEventListener('click', () => faceMode === 'enroll' && pendingFaceCapture ? enrollFace() : scanFace());
    attendanceConfirmButton?.addEventListener('click', confirmAttendance);
    document.querySelectorAll('[data-cancel-attendance-confirm]').forEach((button) => button.addEventListener('click', () => closeAttendanceConfirmation('Konfirmasi dibatalkan. Absensi belum dicatat.')));
    attendanceConfirmSheet?.addEventListener('animationend', () => {
        attendanceMap?.invalidateSize({ pan: false, animate: false });
    });
    faceConsent?.addEventListener('change', () => {
        if (!faceAction) return;
        faceAction.disabled = !faceConsent.checked;
        if (faceMode === 'enroll' && pendingFaceCapture) {
            faceAction.textContent = 'Daftarkan wajah';
            setFaceStatus(faceConsent.checked ? 'Foto siap. Lanjutkan pendaftaran.' : 'Centang persetujuan untuk melanjutkan.');
        } else if (faceMode === 'enroll') {
            setFaceStatus(faceConsent.checked ? 'Persetujuan diterima. Posisikan wajah di dalam bingkai.' : 'Centang persetujuan untuk melanjutkan.');
        }
    });
    document.querySelector('[data-close-face]')?.addEventListener('click', () => {
        if (faceMode === 'verify' && submitted && !faceSubmitInProgress) failFaceAttendance('Verifikasi wajah dibatalkan. Absensi belum dicatat.');
        else closeFaceSheet();
    });
    faceSheet?.addEventListener('cancel', (event) => {
        event.preventDefault();
        if (faceMode === 'verify' && submitted && !faceSubmitInProgress) failFaceAttendance('Verifikasi wajah dibatalkan. Absensi belum dicatat.');
        else closeFaceSheet();
    });
    faceSheet?.addEventListener('click', (event) => {
        if (event.target !== faceSheet) return;
        if (faceMode === 'verify' && submitted && !faceSubmitInProgress) failFaceAttendance('Verifikasi wajah dibatalkan. Absensi belum dicatat.');
        else closeFaceSheet();
    });
    attendanceConfirmSheet?.addEventListener('cancel', (event) => { event.preventDefault(); closeAttendanceConfirmation('Konfirmasi dibatalkan. Absensi belum dicatat.'); });
    attendanceConfirmSheet?.addEventListener('click', (event) => { if (event.target === attendanceConfirmSheet) closeAttendanceConfirmation('Konfirmasi dibatalkan. Absensi belum dicatat.'); });
    checkGeofence();
    dashboardLocationRefresh?.addEventListener('click', checkGeofence);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') checkGeofence();
    });
    window.addEventListener('pageshow', (event) => { if (event.persisted) checkGeofence(); });
    actionButtons.forEach((button) => button.addEventListener('click', () => {
        if (submitted || !available[button.dataset.attendanceAction]) return;
        setAction(button.dataset.attendanceAction);
        completeHold();
    }));
    setAction(selectedAction);
    if (faceRequired && !faceEnrolled) setTimeout(() => openFaceSheet('enroll'), 250);
    const clock = document.querySelector('#live-clock'); const tick = () => { if (clock) clock.textContent = new Intl.DateTimeFormat('id-ID', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'Asia/Jakarta' }).format(new Date()); }; tick(); setInterval(tick, 30000);
    const panels = ['home', 'history', 'requests']; const goTab = (tab) => { const active = panels.includes(tab) ? tab : 'home'; panels.forEach((name) => document.querySelector('#' + name)?.classList.toggle('active', name === active)); document.querySelectorAll('[data-tab]').forEach((link) => { const selected = link.dataset.tab === active; link.classList.toggle('active', selected); link.classList.toggle('is-active', selected); }); if (location.hash !== '#' + active) history.replaceState(null, '', '#' + active); if (!(active === 'home' && new URLSearchParams(location.search).has('announcement'))) window.scrollTo({ top: 0, behavior: 'smooth' }); }; document.querySelectorAll('[data-tab]').forEach((link) => link.addEventListener('click', (event) => { event.preventDefault(); goTab(link.dataset.tab); })); window.addEventListener('hashchange', () => goTab(location.hash.slice(1))); goTab(location.hash.slice(1) || 'home');
    const historyRows = [...document.querySelectorAll('[data-history-row]')]; const historyCount = document.querySelector('[data-history-count]'); const historyFilters = [...document.querySelectorAll('[data-history-filter]')]; const historyFilterEmpty = document.querySelector('[data-history-filter-empty]'); const filterHistory = (filter) => { let visible = 0; historyRows.forEach((row) => { const show = filter === 'all' || row.dataset.historyCategory === filter; row.hidden = !show; if (show) visible += 1; }); if (historyCount) historyCount.textContent = `${visible} catatan`; if (historyFilterEmpty) historyFilterEmpty.hidden = visible > 0; historyFilters.forEach((button) => { const selected = button.dataset.historyFilter === filter; button.classList.toggle('is-active', selected); button.setAttribute('aria-selected', String(selected)); }); }; historyFilters.forEach((button) => button.addEventListener('click', () => filterHistory(button.dataset.historyFilter))); filterHistory('all');
    const sheet = document.querySelector('#correction-sheet'), requestSheet = document.querySelector('#request-sheet'), actionInput = document.querySelector('#correction-action'), requestTypeInput = document.querySelector('#request-type'), timeIn = document.querySelector('#time-in-field'), timeOut = document.querySelector('#time-out-field'); const syncCorrection = (action) => { actionInput.value = action; timeIn.hidden = action === 'CHECK_OUT'; timeOut.hidden = action === 'CHECK_IN'; document.querySelectorAll('[data-correction]').forEach((button) => button.setAttribute('aria-pressed', button.dataset.correction === action ? 'true' : 'false')); }; const syncRequestType = (type) => { const choices = [...document.querySelectorAll('[data-request-type]')]; if (!choices.some(button => button.dataset.requestType === type)) type = choices.find(button => button.dataset.requestType !== 'CORRECTION')?.dataset.requestType || ''; requestTypeInput.value = type; const isClaim = type === 'KLAIM'; requestSheet.querySelector('[data-request-date-label]').textContent = isClaim ? 'Tanggal transaksi' : 'Mulai'; requestSheet.querySelector('[data-request-dates]').classList.toggle('is-single-date', isClaim); const endField = requestSheet.querySelector('[data-request-end]'); endField.hidden = isClaim; endField.querySelectorAll('input').forEach(input => { input.disabled = isClaim; }); requestSheet.querySelector('[data-date-target="start_date"][data-date-display]').setAttribute('aria-label', isClaim ? 'Tanggal transaksi' : 'Tanggal mulai'); const description = requestSheet.querySelector('[data-request-description]'); description.hidden = !isClaim; description.textContent = isClaim ? 'Ajukan penggantian biaya keperluan kerja.' : ''; requestSheet.querySelector('[name="reason"]').placeholder = isClaim ? 'Jelaskan barang atau keperluan kerja, nominal, dan lampirkan bukti pembelian.' : 'Tulis alasan singkat'; document.querySelectorAll('[data-request-type]').forEach((button) => button.setAttribute('aria-pressed', button.dataset.requestType === type ? 'true' : 'false')); }; document.querySelectorAll('[data-open-correction]').forEach((button) => button.addEventListener('click', () => sheet?.showModal())); document.querySelectorAll('[data-open-request]').forEach((button) => button.addEventListener('click', () => { syncRequestType(button.dataset.requestChoice || 'SAKIT'); requestSheet?.showModal(); })); document.querySelector('[data-close-correction]')?.addEventListener('click', () => sheet?.close()); document.querySelector('[data-close-request]')?.addEventListener('click', () => requestSheet?.close()); document.querySelectorAll('[data-correction]').forEach((button) => button.addEventListener('click', () => syncCorrection(button.dataset.correction))); document.querySelectorAll('[data-request-type]').forEach((button) => button.addEventListener('click', () => { if (button.dataset.requestType === 'CORRECTION') { requestSheet?.close(); syncCorrection('CHECK_IN'); sheet?.showModal(); return; } syncRequestType(button.dataset.requestType); })); document.querySelectorAll('[data-file-input]').forEach((input) => { const picker = input.closest('.file-picker'); picker?.querySelector('[data-file-trigger]')?.addEventListener('click', () => input.click()); input.addEventListener('change', () => { const name = picker?.querySelector('[data-file-name]'); const file = input.files?.[0]; if (!name) return; name.textContent = file?.name || 'Belum ada file dipilih'; name.classList.toggle('has-file', Boolean(file)); }); }); sheet?.addEventListener('click', (event) => { if (event.target === sheet) sheet.close(); }); requestSheet?.addEventListener('click', (event) => { if (event.target === requestSheet) requestSheet.close(); });
})();
</script>
@endsection
