@extends('layouts.app', ['title' => 'Laporan kehadiran · Ruang Hadir'])

@section('content')
@php
    $statusLabels = [
        '' => 'Semua status',
        'present' => 'Sudah masuk',
        'complete' => 'Lengkap',
        'late' => 'Terlambat',
        'leave' => 'Izin / cuti',
        'absent' => 'Belum absen',
        'off' => 'Hari libur',
    ];
    $reportQuery = [
        'from' => $filters['from']->toDateString(),
        'to' => $filters['to']->toDateString(),
        'search' => $filters['search'],
        'office_id' => $filters['office_id'],
        'status' => $filters['status'],
        'per_page' => $filters['per_page'],
    ];
    $formatScore = static fn ($score) => $score === null ? '—' : number_format((float) $score, 1, ',', '.') . '%';
    $leaveNames = \App\Models\LeaveType::pluck('name', 'code');
    $formatStatus = static fn (array $row) => match ($row['status']) {
        'complete' => ['Lengkap', 'admin-report-status-ok'],
        'present' => ['Belum pulang', 'admin-report-status-info'],
        'leave' => [$leaveNames[$row['request_type']] ?? 'Izin / cuti', 'admin-report-status-leave'],
        'absent' => ['Belum absen', 'admin-report-status-none'],
        'off' => ['Hari libur', 'admin-report-status-info'],
        default => ['Terpantau', 'admin-report-status-info'],
    };
@endphp

<section class="admin-screen attendance-report-screen">
    <div class="admin-hero">
        <div>
            <p class="admin-date">{{ $filters['from']->locale('id')->translatedFormat('d M Y') }} – {{ $filters['to']->locale('id')->translatedFormat('d M Y') }}</p>
            <h1>Laporan kehadiran</h1>
        </div>
        <div class="admin-hero-actions">
            <a class="admin-export" href="{{ route('admin.attendance.export', $reportQuery) }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 20h14"/></svg>
                <span>Ekspor Excel</span>
            </a>
        </div>
    </div>

    <article class="admin-card admin-report-card">
        <div class="admin-card-heading admin-report-heading">
            <div><span class="eyebrow">REKAP ABSENSI</span><h2>Riwayat pegawai</h2></div>
            <span>{{ number_format($summary['rows'], 0, ',', '.') }} baris</span>
        </div>
        <p class="admin-card-description">Gunakan rentang tanggal untuk memeriksa jam masuk, jam pulang, keterlambatan, dan hasil verifikasi wajah.</p>

        <form class="admin-report-filters" method="get" action="{{ route('admin.attendance') }}">
            <label class="admin-report-search"><span class="sr-only">Cari pegawai</span><input type="search" name="search" value="{{ $filters['search'] }}" placeholder="Cari nama, NIP, atau unit" autocomplete="off"></label>
            <div class="report-range" data-report-range>
                <span class="report-range-label">Tanggal</span>
                <input type="hidden" name="from" value="{{ $filters['from']->toDateString() }}" data-range-from>
                <input type="hidden" name="to" value="{{ $filters['to']->toDateString() }}" data-range-to>
                <button class="report-range-trigger" type="button" data-range-toggle aria-expanded="false" aria-haspopup="dialog" aria-label="Pilih rentang tanggal">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 10h18"/></svg>
                    <span data-range-summary>{{ $filters['from']->format('d/m/Y') }} – {{ $filters['to']->format('d/m/Y') }}</span>
                </button>
                <div class="report-range-popover" data-range-popover role="dialog" aria-label="Pilih rentang tanggal" hidden>
                    <div class="report-range-heading">
                        <button type="button" data-range-prev aria-label="Bulan sebelumnya">‹</button>
                        <strong data-range-month></strong>
                        <button type="button" data-range-next aria-label="Bulan berikutnya">›</button>
                    </div>
                    <div class="report-range-weekdays" aria-hidden="true"><span>Min</span><span>Sen</span><span>Sel</span><span>Rab</span><span>Kam</span><span>Jum</span><span>Sab</span></div>
                    <div class="report-range-days" data-range-days></div>
                    <div class="report-range-footer"><span data-range-hint>Klik tanggal awal, lalu tanggal akhir</span><button type="button" data-range-close>Selesai</button></div>
                </div>
            </div>
            <label><span>Kantor</span><select name="office_id" aria-label="Filter kantor"><option value="">Semua kantor</option>@foreach($offices as $office)<option value="{{ $office->id }}" @selected($filters['office_id'] === (string) $office->id)>{{ $office->display_name }}</option>@endforeach</select></label>
            <label><span>Status</span><select name="status" aria-label="Filter status">@foreach($statusLabels as $value => $label)<option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>@endforeach</select></label>
            <label><span>Tampilkan</span><select name="per_page" aria-label="Jumlah data per halaman">@foreach([25, 50, 100, 200] as $size)<option value="{{ $size }}" @selected($filters['per_page'] === $size)>{{ $size }} data</option>@endforeach</select></label>
            <button class="admin-filter-button" type="submit">Terapkan</button>
        </form>

        <div class="admin-report-summary" aria-label="Ringkasan laporan">
            <div><span>Total baris</span><b>{{ number_format($summary['rows'], 0, ',', '.') }}</b></div>
            <div><span>Sudah masuk</span><b>{{ number_format($summary['checked_in'], 0, ',', '.') }}</b></div>
            <div><span>Lengkap</span><b>{{ number_format($summary['complete'], 0, ',', '.') }}</b></div>
            <div><span>Terlambat</span><b>{{ number_format($summary['late'], 0, ',', '.') }}</b></div>
            <div><span>Belum absen</span><b>{{ number_format($summary['absent'], 0, ',', '.') }}</b></div>
        </div>

        <div class="admin-report-table-wrap">
            <table class="admin-report-table">
                <thead>
                    <tr><th>Tanggal</th><th>Pegawai</th><th>Kantor</th><th>Masuk</th><th>Pulang</th><th>Status</th><th>Wajah</th></tr>
                </thead>
                <tbody>
                @forelse($rows as $row)
                    @php [$statusLabel, $statusClass] = $formatStatus($row); @endphp
                    <tr>
                        <td class="admin-report-date">{{ $row['date']->format('d/m/Y') }}</td>
                        <td><div class="admin-person"><span class="admin-avatar" aria-hidden="true">{{ strtoupper(collect(preg_split('/\s+/', trim((string) $row['user']->name), -1, PREG_SPLIT_NO_EMPTY))->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('')) }}</span><div><b>{{ $row['user']->name }}</b><span>{{ $row['user']->employee_id }}{{ $row['user']->department ? ' · ' . $row['user']->department : '' }}</span></div></div></td>
                        <td class="admin-report-office">{{ \App\Models\Office::displayName($row['office_name']) }}</td>
                        <td class="admin-report-time {{ $row['check_in'] ? '' : 'muted' }}" @if($row['check_in']?->source === 'approved-leave-schedule') title="Jam sesuai jadwal dari pengajuan disetujui" @endif>{{ $row['check_in']?->logged_at?->format('H.i') ?: '—' }}@if($row['status'] !== 'leave' && $row['late_minutes'] > 0)<small>+{{ $row['late_minutes'] }} mnt</small>@endif</td>
                        <td class="admin-report-time {{ $row['check_out'] ? '' : 'muted' }}" @if($row['check_out']?->source === 'approved-leave-schedule') title="Jam sesuai jadwal dari pengajuan disetujui" @endif>{{ $row['check_out']?->logged_at?->format('H.i') ?: '—' }}</td>
                        <td><span class="admin-report-status {{ $statusClass }}">{{ $row['status'] !== 'leave' && $row['arrival'] === 'late' ? 'Terlambat' : $statusLabel }}</span></td>
                        <td class="admin-report-face">{{ $formatScore($row['face_score']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="admin-directory-empty">Tidak ada data yang cocok dengan filter ini.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($rows->hasPages())
            <div class="admin-report-pagination">
                <div class="pagination">{{ $rows->links() }}</div>
            </div>
        @endif
    </article>
</section>
@endsection

@section('page-scripts')
<script>
(() => {
    const root = document.querySelector('[data-report-range]');
    if (!root) return;
    const from = root.querySelector('[data-range-from]');
    const to = root.querySelector('[data-range-to]');
    const popover = root.querySelector('[data-range-popover]');
    const toggle = root.querySelector('[data-range-toggle]');
    const days = root.querySelector('[data-range-days]');
    const monthLabel = root.querySelector('[data-range-month]');
    const summary = root.querySelector('[data-range-summary]');
    const hint = root.querySelector('[data-range-hint]');
    const parse = (value) => { const [y, m, d] = value.split('-').map(Number); return new Date(y, m - 1, d, 12); };
    const iso = (date) => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
    const display = (value) => value.split('-').reverse().join('/');
    let visible = parse(from.value);
    let choosingEnd = false;
    let dragStart = null;
    let dragEnd = null;
    let dragged = false;
    let suppressClick = false;
    const paint = (start = from.value, end = choosingEnd ? from.value : to.value) => {
        const low = start <= end ? start : end;
        const high = start <= end ? end : start;
        days.querySelectorAll('.report-range-day').forEach((button) => {
            const value = button.dataset.date;
            const weekday = Number(button.dataset.weekday);
            const selected = value >= low && value <= high;
            button.classList.toggle('in-range', selected);
            button.classList.toggle('is-edge', selected && (value === low || value === high));
            button.classList.toggle('range-row-start', selected && (value === low || weekday === 0));
            button.classList.toggle('range-row-end', selected && (value === high || weekday === 6));
        });
    };
    const updateSummary = () => { summary.textContent = `${display(from.value)} – ${display(to.value)}`; };
    const commit = (start, end) => {
        from.value = start <= end ? start : end;
        to.value = start <= end ? end : start;
        choosingEnd = false;
        hint.textContent = 'Rentang dipilih · klik Terapkan untuk memfilter';
        updateSummary();
        paint();
    };
    const render = () => {
        monthLabel.textContent = new Intl.DateTimeFormat('id-ID', { month: 'long', year: 'numeric' }).format(visible);
        days.replaceChildren();
        const first = new Date(visible.getFullYear(), visible.getMonth(), 1, 12);
        const count = new Date(visible.getFullYear(), visible.getMonth() + 1, 0).getDate();
        for (let i = 0; i < first.getDay(); i++) days.append(document.createElement('span'));
        for (let day = 1; day <= count; day++) {
            const date = new Date(visible.getFullYear(), visible.getMonth(), day, 12);
            const value = iso(date);
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.date = value;
            button.dataset.weekday = String(date.getDay());
            button.className = 'report-range-day';
            button.setAttribute('aria-label', display(value));
            const number = document.createElement('span');
            number.textContent = day;
            button.append(number);
            button.addEventListener('click', () => {
                if (suppressClick) { suppressClick = false; return; }
                if (choosingEnd) commit(from.value, value);
                else {
                    from.value = value;
                    to.value = value;
                    choosingEnd = true;
                    hint.textContent = 'Pilih tanggal akhir atau seret untuk memilih rentang';
                    updateSummary();
                    paint();
                }
            });
            days.append(button);
        }
        paint();
    };
    const dayAt = (event) => document.elementFromPoint(event.clientX, event.clientY)?.closest('.report-range-day');
    days.addEventListener('pointerdown', (event) => {
        const button = event.target.closest('.report-range-day');
        if (!button) return;
        dragStart = button.dataset.date;
        dragEnd = dragStart;
        dragged = false;
    });
    document.addEventListener('pointermove', (event) => {
        if (!dragStart) return;
        const button = dayAt(event);
        if (!button || !days.contains(button)) return;
        dragEnd = button.dataset.date;
        if (dragEnd !== dragStart) dragged = true;
        if (dragged) paint(dragStart, dragEnd);
    });
    document.addEventListener('pointerup', (event) => {
        if (!dragStart) return;
        const button = dayAt(event);
        const end = button && days.contains(button) ? button.dataset.date : dragEnd;
        if (dragged && end) {
            commit(dragStart, end);
            suppressClick = true;
            setTimeout(() => { suppressClick = false; }, 0);
        }
        dragStart = null;
        dragEnd = null;
        dragged = false;
    });
    document.addEventListener('pointercancel', () => { dragStart = null; dragEnd = null; dragged = false; paint(); });
    const close = () => { popover.hidden = true; toggle.setAttribute('aria-expanded', 'false'); choosingEnd = false; paint(); };
    toggle.addEventListener('click', () => { popover.hidden = !popover.hidden; toggle.setAttribute('aria-expanded', String(!popover.hidden)); if (!popover.hidden) render(); });
    root.querySelector('[data-range-prev]').addEventListener('click', () => { visible = new Date(visible.getFullYear(), visible.getMonth() - 1, 1, 12); render(); });
    root.querySelector('[data-range-next]').addEventListener('click', () => { visible = new Date(visible.getFullYear(), visible.getMonth() + 1, 1, 12); render(); });
    root.querySelector('[data-range-close]').addEventListener('click', close);
    document.addEventListener('pointerdown', (event) => { if (!root.contains(event.target)) close(); });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !popover.hidden) { close(); toggle.focus(); } });
})();
</script>
@endsection
