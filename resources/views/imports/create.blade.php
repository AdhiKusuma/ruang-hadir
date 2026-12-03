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
                <div><span class="eyebrow">MIGRASI DATA</span><h2 id="data-operation-title">Mulai import</h2></div>
                <span>Excel / CSV</span>
            </div>
            <p class="admin-card-description" id="data-operation-description">Pilih jenis data dan sheet yang ingin dimasukkan. Unduh template terlebih dahulu jika belum punya formatnya.</p>
            <div class="admin-import-controls">
                <label>Operasi
                    <select id="data-operation">
                        <option value="import">Import data</option>
                        <option value="export">Export data</option>
                    </select>
                </label>
                <label>Jenis data
                    <select id="data-dataset" required>
                        <option value="attendance">Rekap absensi · menu Pegawai</option>
                        <option value="attendance_requests">Pengajuan · menu Persetujuan</option>
                        <option value="offices">Daftar lokasi kantor · Kantor &amp; radius</option>
                    </select>
                </label>
            </div>
            <div id="data-import-panel">
                <form id="data-import-form" method="post" action="{{ route('admin.imports.store') }}" enctype="multipart/form-data" class="admin-import-form">
                    @csrf
                    <input type="hidden" name="dataset" id="import-dataset" value="{{ old('dataset', 'attendance') }}">
                    <label>File Excel atau CSV
                        <input class="admin-file-input" type="file" name="file" accept=".xlsx,.xls,.csv,.txt" required>
                    </label>
                </form>
                <div class="admin-import-actions">
                    <button class="admin-import-button" type="submit" form="data-import-form">Mulai import</button>
                    <form method="get" action="{{ route('admin.imports.template') }}" class="admin-template-form" data-download-form>
                        <input type="hidden" name="dataset" id="template-dataset" value="attendance">
                        <button class="admin-template-button" type="submit">Unduh template import</button>
                    </form>
                </div>
            </div>
            <div id="data-export-panel" hidden>
                <form method="get" action="{{ route('admin.imports.export') }}" class="admin-import-form" data-download-form>
                    <input type="hidden" name="dataset" id="export-dataset" value="attendance">
                    <label id="export-date-field">Tanggal <span class="muted">(opsional)</span>
                        <input type="date" name="date">
                    </label>
                    <button class="admin-import-button" type="submit">Unduh CSV untuk Excel</button>
                </form>
            </div>
        </section>

        <section class="admin-card import-guide-card">
            <div class="admin-card-heading">
                <div><span class="eyebrow">PANDUAN</span><h2>Urutan yang disarankan</h2></div>
            </div>
            <div class="admin-import-steps">
                <div><span>01</span><div><strong>Rekap absensi</strong><p>Data yang ditampilkan pada menu Pegawai.</p></div></div>
                <div><span>02</span><div><strong>Pengajuan</strong><p>Data yang ditinjau pada menu Persetujuan.</p></div></div>
                <div><span>03</span><div><strong>Daftar lokasi kantor</strong><p>Koordinat, radius, dan status dari Kantor &amp; radius.</p></div></div>
            </div>
            <p class="admin-import-note">Template Excel memiliki sheet pertama untuk data import dan sheet kedua berisi contoh pengisian. Sistem hanya membaca sheet pertama. Kolom wajib, tipe data, relasi, dan struktur tabel akan diperiksa; baris yang tidak valid ditolak dan dicatat per baris, sedangkan data valid tetap diproses.</p>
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

<script>
(() => {
    const operation = document.querySelector('#data-operation');
    const dataset = document.querySelector('#data-dataset');
    const importDataset = document.querySelector('#import-dataset');
    const exportDataset = document.querySelector('#export-dataset');
    const templateDataset = document.querySelector('#template-dataset');
    const importPanel = document.querySelector('#data-import-panel');
    const exportPanel = document.querySelector('#data-export-panel');
    const title = document.querySelector('#data-operation-title');
    const description = document.querySelector('#data-operation-description');
    const exportDateField = document.querySelector('#export-date-field');
    const dateDatasets = new Set(['attendance', 'attendance_requests']);
    const sync = () => {
        const isExport = operation.value === 'export';
        importDataset.value = dataset.value;
        exportDataset.value = dataset.value;
        templateDataset.value = dataset.value;
        importPanel.hidden = isExport;
        exportPanel.hidden = !isExport;
        title.textContent = isExport ? 'Mulai export' : 'Mulai import';
        description.textContent = isExport ? 'Unduh data terpilih sebagai CSV yang langsung terbaca per kolom di Excel.' : 'Pilih jenis data dan sheet yang ingin dimasukkan. Unduh template terlebih dahulu jika belum punya formatnya.';
        exportDateField.hidden = !dateDatasets.has(dataset.value);
    };
    operation?.addEventListener('change', sync);
    dataset?.addEventListener('change', sync);
    sync();
})();
</script>
@endsection
