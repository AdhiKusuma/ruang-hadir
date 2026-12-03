@extends('layouts.app', ['title' => 'Import data · Ruang Hadir'])

@section('content')
<section class="admin-screen import-screen">
    <div class="admin-hero">
        <div>
            <p class="admin-date">Migrasi data terkontrol · Excel atau CSV</p>
            <h1>Import data</h1>
        </div>
    </div>

    <div class="import-admin-grid">
        <section class="admin-card import-upload-card">
            <div class="admin-card-heading">
                <div><span class="eyebrow">UNGGAH DATA</span><h2>Mulai import</h2></div>
                <span>CSV / Excel</span>
            </div>
            <p class="admin-card-description">Pilih jenis data dan sheet yang ingin dimasukkan. Data yang sama akan diperbarui, bukan digandakan.</p>
            <form method="post" action="{{ route('admin.imports.store') }}" enctype="multipart/form-data" class="admin-import-form">
                @csrf
                <label>Jenis data
                    <select name="dataset" required>
                        <option value="attendance">Attendance</option>
                        <option value="employees">Employees / Pegawai</option>
                        <option value="branch_map">BranchMap / penempatan pegawai</option>
                        <option value="offices">OfficeLocations / kantor</option>
                        <option value="geofence_logs">GeofenceLogs / riwayat lokasi</option>
                        <option value="attendance_requests">OvernightRequests / pengajuan</option>
                        <option value="pin_reset_requests">PinResetRequests</option>
                        <option value="admins">Admins</option>
                        <option value="settings">Config / pengaturan</option>
                    </select>
                </label>
                <label>Nama sheet <span class="muted">(opsional)</span>
                    <input name="sheet_name" placeholder="Otomatis jika kosong">
                </label>
                <label>File Excel atau CSV
                    <input class="admin-file-input" type="file" name="file" accept=".xlsx,.xls,.csv,.txt" required>
                </label>
                <button class="admin-import-button" type="submit">Mulai import</button>
            </form>
        </section>

        <section class="admin-card import-guide-card">
            <div class="admin-card-heading">
                <div><span class="eyebrow">PANDUAN</span><h2>Urutan yang disarankan</h2></div>
            </div>
            <div class="admin-import-steps">
                <div><span>01</span><div><strong>Employees</strong><p>Pastikan data pegawai dan branch sudah tersedia.</p></div></div>
                <div><span>02</span><div><strong>BranchMap</strong><p>Hubungkan pegawai dengan penempatan cabangnya.</p></div></div>
                <div><span>03</span><div><strong>OfficeLocations</strong><p>Isi koordinat kantor, radius, dan status aktif.</p></div></div>
                <div><span>04</span><div><strong>Attendance</strong><p>Masukkan riwayat absensi setelah master siap.</p></div></div>
            </div>
            <p class="admin-import-note">PIN disimpan sebagai hash. Kesalahan per baris akan dicatat pada riwayat batch import.</p>
        </section>
    </div>

    @if(session('import_batch'))
        @php($batch = session('import_batch'))
        <section class="admin-card import-result-card">
            <div class="admin-card-heading"><div><span class="eyebrow">HASIL TERAKHIR</span><h2>Import selesai</h2></div><span>{{ $batch->filename }}</span></div>
            <div class="admin-import-result-grid">
                <div><span>Dibaca</span><strong>{{ $batch->rows_read }}</strong></div>
                <div><span>Baru</span><strong>{{ $batch->rows_inserted }}</strong></div>
                <div><span>Diperbarui</span><strong>{{ $batch->rows_updated }}</strong></div>
                <div><span>Error</span><strong>{{ $batch->rows_skipped + $batch->error_count }}</strong></div>
            </div>
            @if($batch->errors)
                <details class="admin-import-errors"><summary>Lihat pesan baris</summary><ul>@foreach($batch->errors as $error)<li>{{ $error }}</li>@endforeach</ul></details>
            @endif
        </section>
    @endif

    @if(isset($batches) && $batches->isNotEmpty())
        <section class="admin-card import-history-card">
            <div class="admin-card-heading"><div><span class="eyebrow">RIWAYAT</span><h2>Import terbaru</h2></div><span>{{ $batches->count() }} batch</span></div>
            <div class="admin-import-history">
                @foreach($batches as $item)
                    <div class="admin-import-history-row">
                        <span class="admin-import-history-icon">↗</span>
                        <div><strong>{{ $item->dataset }}</strong><span>{{ $item->filename }} · {{ $item->finished_at?->format('d/m/Y H.i') ?: 'Berjalan/gagal' }}</span></div>
                        <div class="admin-import-history-stats"><span>{{ $item->rows_read }} dibaca</span><b>{{ $item->rows_inserted }} baru · {{ $item->rows_updated }} diperbarui</b></div>
                        <span class="status {{ $item->error_count ? 'status-pending' : 'status-approved' }}">{{ $item->error_count ? $item->error_count . ' error' : 'Selesai' }}</span>
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</section>
@endsection
