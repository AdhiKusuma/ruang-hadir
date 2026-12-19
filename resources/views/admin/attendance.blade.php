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
    $reportView = $reportView ?? 'daily';
    $reportQuery = [
        'report_view' => $reportView,
        'from' => $filters['from']->toDateString(),
        'to' => $filters['to']->toDateString(),
        'search' => $filters['search'],
        'office_id' => $filters['office_id'],
        'branch_office_id' => $filters['branch_office_id'],
        'office_type' => $filters['office_type'],
        'status' => $filters['status'],
        'per_page' => $filters['per_page'],
    ];
    $talentaTabQuery = array_merge($reportQuery, ['report_view' => 'talenta']);
    if (!request()->filled('from') && !request()->filled('to')) {
        unset($talentaTabQuery['from'], $talentaTabQuery['to']);
    }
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

<section @class(['admin-screen', 'attendance-report-screen', 'is-talenta-report' => $reportView === 'talenta'])>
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
            <a class="admin-export" href="{{ route('admin.attendance.export', array_merge($reportQuery, ['format' => 'talenta'])) }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 20h14"/></svg><span>Ekspor Rekap Breakdown</span></a>
        </div>
    </div>
    <nav class="attendance-report-tabs" aria-label="Jenis laporan kehadiran">
        <a href="{{ route('admin.attendance', array_merge($reportQuery, ['report_view' => 'daily'])) }}" @class(['is-active' => $reportView === 'daily']) @if($reportView === 'daily') aria-current="page" @endif>Riwayat harian</a>
        <a href="{{ route('admin.attendance', $talentaTabQuery) }}" @class(['is-active' => $reportView === 'talenta']) @if($reportView === 'talenta') aria-current="page" @endif>Rekap Breakdown</a>
    </nav>

    <article class="admin-card admin-report-card">
        <div class="admin-card-heading admin-report-heading">
            <div><span class="eyebrow">REKAP ABSENSI</span><h2>{{ $reportView === 'talenta' ? 'Rekap Breakdown pegawai' : 'Riwayat pegawai' }}</h2></div>
            <span>{{ number_format($reportView === 'talenta' ? $talentaEmployees->total() : $summary['rows'], 0, ',', '.') }} {{ $reportView === 'talenta' ? 'pegawai' : 'baris' }}</span>
        </div>
        <p class="admin-card-description">{{ $reportView === 'talenta' ? 'Kode kehadiran harian dan total per pegawai sesuai rentang tanggal yang dipilih.' : 'Gunakan rentang tanggal untuk memeriksa jam masuk, jam pulang, keterlambatan, dan hasil verifikasi wajah.' }}</p>

        <form class="admin-report-filters" method="get" action="{{ route('admin.attendance') }}">
            <input type="hidden" name="report_view" value="{{ $reportView }}">
            <label class="admin-report-search"><span class="sr-only">Cari pegawai</span><input type="search" name="search" value="{{ $filters['search'] }}" placeholder="Cari nama, NIP, atau unit" autocomplete="off"></label>
            <x-date-range :from="$filters['from']->toDateString()" :to="$filters['to']->toDateString()" />
            @if(!$scopedReport || $branchOffices->count() > 1)
            <label><span>Cabang induk</span><select name="branch_office_id" data-report-branch aria-label="Filter cabang induk"><option value="">Semua cabang</option>@foreach($branchOffices as $branchOffice)<option value="{{ $branchOffice->id }}" @selected($filters['branch_office_id'] === (string) $branchOffice->id)>{{ $branchOffice->display_name }}</option>@endforeach</select></label>
            @endif
            <label><span>Jenis kantor</span><select name="office_type" data-report-type aria-label="Filter jenis kantor"><option value="">Semua jenis</option>@foreach($officeTypeOptions as $officeType)<option value="{{ $officeType }}" @selected($filters['office_type'] === $officeType)>{{ $officeType }}</option>@endforeach</select></label>
            <label><span>Kantor</span><select name="office_id" data-report-office data-searchable aria-label="Filter kantor"><option value="">Semua kantor</option>@foreach($officeGroups as $group)<optgroup label="{{ $group['label'] }}">@foreach($group['offices'] as $office)<option value="{{ $office->id }}" data-branch-id="{{ $group['branch_id'] }}" data-office-type="{{ $office->office_type }}" @selected($filters['office_id'] === (string) $office->id)>{{ $group['branch_id'] !== '' && mb_strtolower((string) $office->office_type) === 'kantor cabang' ? 'Seluruh '.$office->display_name : $office->display_name }}</option>@endforeach</optgroup>@endforeach</select></label>
            <label><span>{{ $reportView === 'talenta' ? 'Pegawai dengan status' : 'Status' }}</span><select name="status" aria-label="Filter status">@foreach($statusLabels as $value => $label)<option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>@endforeach</select></label>
            <label><span>Tampilkan</span><select name="per_page" aria-label="Jumlah data per halaman">@foreach([25, 50, 100, 200] as $size)<option value="{{ $size }}" @selected($filters['per_page'] === $size)>{{ $size }} data</option>@endforeach</select></label>
            <button class="admin-filter-button" type="submit">Terapkan</button>
        </form>

        @if($reportView === 'talenta')
            @include('admin.partials.talenta-attendance')
        @else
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
                        <td class="admin-report-time {{ $row['check_in'] ? '' : 'muted' }}" @if($row['check_in']?->source === 'approved-leave-schedule') title="Jam sesuai jadwal dari pengajuan disetujui" @endif>
                            {{ $row['check_in']?->logged_at?->format('H.i') ?: '—' }}
                            @if($row['status'] !== 'leave' && $row['late_minutes'] > 0)
                                @php
                                    $lateMinutes = (int) $row['late_minutes'];
                                    $lateHours = intdiv($lateMinutes, 60);
                                    $lateRemainder = $lateMinutes % 60;
                                    $lateLabel = $lateHours > 0
                                        ? $lateHours . ' jam' . ($lateRemainder > 0 ? ' ' . $lateRemainder . ' mnt' : '')
                                        : $lateMinutes . ' mnt';
                                @endphp
                                <small>+{{ $lateLabel }}</small>
                            @endif
                        </td>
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
        @endif
    </article>
</section>
@endsection

@section('page-scripts')
<script src="{{ asset('date-range.js') }}?v={{ filemtime(public_path('date-range.js')) }}"></script>
<script src="{{ asset('attendance-report-filters.js') }}?v={{ filemtime(public_path('attendance-report-filters.js')) }}"></script>
@endsection
