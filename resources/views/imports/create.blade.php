@extends('layouts.app', ['title' => 'Import & Export Data · Ruang Hadir'])

@section('content')
@php
    $datasetLabels = [
        'attendance' => 'Rekap absensi', 'attendance_requests' => 'Pengajuan pegawai',
        'employees' => 'Data pegawai', 'offices' => 'Daftar lokasi kantor',
        'branch_map' => 'Pemetaan cabang pegawai', 'geofence_logs' => 'Log lokasi/radius',
        'pin_reset_requests' => 'Permintaan reset PIN', 'admins' => 'Akun admin',
        'settings' => 'Pengaturan aplikasi',
    ];
    $latestBatch = session('import_batch');
@endphp
<section class="admin-screen import-screen">
    <div class="admin-hero">
        <div>
            <p class="admin-date">Migrasi data terkontrol · Excel atau CSV</p>
            <h1>Import &amp; Export Data</h1>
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
                        <optgroup label="Operasional">
                            <option value="employees">Data pegawai</option>
                            <option value="offices">Daftar lokasi kantor</option>
                            <option value="branch_map">Pemetaan cabang pegawai</option>
                            <option value="attendance" selected>Rekap absensi</option>
                            <option value="geofence_logs">Log lokasi/radius</option>
                            <option value="attendance_requests">Pengajuan pegawai</option>
                        </optgroup>
                        <optgroup label="Administrasi">
                            <option value="pin_reset_requests">Permintaan reset PIN</option>
                            <option value="admins">Akun admin</option>
                            <option value="settings">Pengaturan aplikasi</option>
                        </optgroup>
                    </select>
                </label>
            </div>
            <div id="data-import-panel">
                <form id="data-import-form" method="post" action="{{ route('admin.imports.store') }}" enctype="multipart/form-data" class="admin-import-form" novalidate data-import-xlsx-max="{{ config('attendance.import_max_xlsx_kb') * 1024 }}" data-import-csv-max="{{ config('attendance.import_max_csv_kb') * 1024 }}">
                    @csrf
                    <input type="hidden" name="dataset" id="import-dataset" value="{{ old('dataset', 'attendance') }}">
                    <div class="admin-upload-field"><span>File Excel atau CSV</span>
                        <label class="admin-upload-zone" data-import-dropzone><input class="admin-file-input" type="file" name="file" accept=".xlsx,.xls,.csv,.txt" required data-import-file aria-label="Pilih file Excel atau CSV"><span class="admin-upload-plus" aria-hidden="true">+</span><strong>Tarik berkas ke sini atau klik untuk memilih</strong><small>Excel maksimal {{ number_format(config('attendance.import_max_xlsx_kb') / 1024, 0) }} MB · CSV maksimal {{ number_format(config('attendance.import_max_csv_kb') / 1024, 0) }} MB · {{ number_format(config('attendance.max_import_rows')) }} baris</small></label>
                        <div class="admin-upload-selection" data-import-selection hidden><span class="admin-upload-file-icon" aria-hidden="true">▤</span><span class="admin-upload-file-copy"><strong data-import-name></strong><small data-import-size></small></span><button type="button" data-import-remove aria-label="Hapus berkas yang dipilih">×</button></div>
                        <small class="admin-field-error" data-import-error aria-live="polite"></small>
                    </div>
                    <label class="import-gps-option" id="import-gps-option">
                        <input type="checkbox" name="allow_low_gps_accuracy" value="1" id="allow-low-gps-accuracy">
                        <span><strong>Tetap masukkan riwayat dengan akurasi GPS rendah</strong><small>Izinkan akurasi di atas 100.000 meter. Nilai asli tetap disimpan. Jika tidak dicentang, baris tersebut ditolak; data valid lainnya tetap diproses.</small></span>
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
                    <input type="hidden" name="operation" value="export">
                    <div id="export-date-field">
                        <x-date-range label="Rentang tanggal (opsional)" :from="old('from', '')" :to="old('to', '')" :clearable="true" complete-message="Rentang dipilih · klik Unduh CSV untuk mengekspor" />
                        <p class="export-range-note">Pilih tanggal awal dan akhir. Biarkan “Semua tanggal” untuk mengunduh seluruh data.</p>
                    </div>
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
            <div class="admin-card-heading"><div><span class="eyebrow">HASIL TERAKHIR</span><h2>{{ $batch->error_count ? ($batch->rows_read ? 'Import selesai dengan catatan' : 'Import gagal diproses') : 'Import selesai' }}</h2></div><span>{{ $batch->filename }}</span></div>
            <div class="admin-import-result-grid">
                <div><span>Dibaca</span><strong>{{ $batch->rows_read }}</strong></div>
                <div><span>Baru</span><strong>{{ $batch->rows_inserted }}</strong></div>
                <div><span>Diperbarui</span><strong>{{ $batch->rows_updated }}</strong></div>
                <div><span>Dilewati</span><strong>{{ $batch->rows_skipped }}</strong></div>
                <div><span>Error</span><strong>{{ $batch->error_count }}</strong></div>
            </div>
            @if($batch->errors)
                <details class="import-batch-detail" id="import-latest-errors" open>
                    <summary><span>Rincian masalah</span><span>{{ number_format($batch->error_count, 0, ',', '.') }} error</span></summary>
                    <x-import-errors :errors="$batch->errors" />
                </details>
            @endif
        </section>
    @endif

    @if(isset($batches) && $batches->isNotEmpty())
        <section class="admin-card import-history-card">
            <div class="admin-card-heading"><div><span class="eyebrow">RIWAYAT</span><h2>Import terbaru</h2></div><span>{{ $batches->count() }} batch</span></div>
            <p class="admin-card-description">Riwayat import berhasil disimpan 90 hari; riwayat dengan error atau proses terhenti disimpan 180 hari. Pembersihan riwayat tidak menghapus data absensi atau pengajuan.</p>
            <div class="admin-import-history">
                @foreach($batches as $item)
                    <article class="import-batch-row">
                        <div class="import-batch-heading">
                            <div class="import-batch-copy"><strong>{{ $datasetLabels[$item->dataset] ?? $item->dataset }}</strong><span>{{ $item->filename }}</span><small>{{ $item->finished_at?->format('d/m/Y H.i') ?: 'Proses belum selesai' }}</small></div>
                            <span class="import-batch-status {{ $item->error_count ? 'is-error' : ($item->finished_at ? 'is-success' : 'is-pending') }}">{{ $item->error_count ? number_format($item->error_count, 0, ',', '.') . ' error' : ($item->finished_at ? 'Selesai' : 'Belum selesai') }}</span>
                        </div>
                        <div class="import-batch-stats"><span><b>{{ number_format($item->rows_read, 0, ',', '.') }}</b> dibaca</span><span><b>{{ number_format($item->rows_inserted, 0, ',', '.') }}</b> baru</span><span><b>{{ number_format($item->rows_updated, 0, ',', '.') }}</b> diperbarui</span><span><b>{{ number_format($item->rows_skipped, 0, ',', '.') }}</b> dilewati</span></div>
                        @if($item->error_count || $item->rows_skipped)
                            <details class="import-batch-detail">
                                <summary><span>{{ $item->error_count ? 'Lihat rincian masalah' : 'Lihat rincian hasil' }}</span><span>{{ $item->error_count ? number_format($item->error_count, 0, ',', '.') . ' error' : number_format($item->rows_skipped, 0, ',', '.') . ' dilewati' }}</span></summary>
                                @if($item->errors)
                                    <x-import-errors :errors="$item->errors" />
                                @else
                                    <p>Tidak ada pesan error. Baris hanya dilewati karena data yang sama sudah tersimpan atau tidak perlu diperbarui.</p>
                                @endif
                            </details>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    @if(session('import_error') || $errors->any())
        <div class="import-error-backdrop" data-import-error-backdrop></div>
        <section class="import-error-dialog" data-import-error-dialog role="alertdialog" aria-modal="true" aria-labelledby="import-error-title" tabindex="-1">
            <div class="import-error-dialog-icon" aria-hidden="true">!</div>
            <span class="eyebrow">PROSES BELUM SELESAI SEMPURNA</span>
            <h2 id="import-error-title">Periksa permintaan data</h2>
            <p>{{ session('import_error') ?: 'Ada bagian data yang belum dapat diproses.' }}</p>
            @if($latestBatch?->errors)
                <x-import-errors :errors="array_slice($latestBatch->errors, 0, 3)" />
            @elseif($errors->any())
                <x-import-errors :errors="$errors->all()" />
            @endif
            <div class="import-error-actions">
                <button class="admin-template-button" type="button" data-import-error-close>Tutup</button>
                @if($latestBatch?->errors)<button class="admin-import-button" type="button" data-import-error-details>Lihat rincian</button>@endif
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
    const dateDatasets = new Set(['attendance', 'geofence_logs', 'attendance_requests', 'pin_reset_requests']);
    operation.value = @json(old('operation', 'import'));
    dataset.value = @json(old('dataset', 'attendance'));
    const sync = () => {
        const isExport = operation.value === 'export';
        importDataset.value = dataset.value;
        exportDataset.value = dataset.value;
        templateDataset.value = dataset.value;
        const gpsOption = document.querySelector('#import-gps-option');
        const gpsInput = document.querySelector('#allow-low-gps-accuracy');
        gpsOption.hidden = dataset.value !== 'attendance';
        gpsInput.disabled = dataset.value !== 'attendance';
        if (gpsInput.disabled) gpsInput.checked = false;
        importPanel.hidden = isExport;
        exportPanel.hidden = !isExport;
        title.textContent = isExport ? 'Mulai export' : 'Mulai import';
        description.textContent = isExport ? 'Unduh data terpilih sebagai CSV yang langsung terbaca per kolom di Excel.' : 'Pilih jenis data dan sheet yang ingin dimasukkan. Unduh template terlebih dahulu jika belum punya formatnya.';
        exportDateField.hidden = !dateDatasets.has(dataset.value);
        exportDateField.querySelectorAll('input').forEach((input) => { input.disabled = exportDateField.hidden; });
    };
    operation?.addEventListener('change', sync);
    dataset?.addEventListener('change', sync);
    sync();
})();
(() => {
    const form = document.querySelector('#data-import-form');
    const input = form?.querySelector('[data-import-file]');
    const zone = form?.querySelector('[data-import-dropzone]');
    const selected = form?.querySelector('[data-import-selection]');
    const error = form?.querySelector('[data-import-error]');
    if (!input || !zone || !selected || !error) return;
    const check = () => {
        const file = input.files[0];
        if (!file) return 'Pilih file Excel atau CSV terlebih dahulu.';
        if (!/\.(xlsx|xls|csv|txt)$/i.test(file.name)) return 'Format file harus Excel atau CSV.';
        const isCsv = /\.(csv|txt)$/i.test(file.name);
        const maxBytes = Number(form.dataset[isCsv ? 'importCsvMax' : 'importXlsxMax']);
        if (maxBytes > 0 && file.size > maxBytes) {
            return `Ukuran berkas terlalu besar. Batas ${isCsv ? 'CSV/TXT' : 'Excel'} ${(maxBytes / 1048576).toFixed(0)} MB.`;
        }
        return '';
    };
    const update = () => {
        const file = input.files[0];
        selected.hidden = !file;
        if (file) {
            selected.querySelector('[data-import-name]').textContent = file.name;
            selected.querySelector('[data-import-size]').textContent = `${(file.size / 1048576).toFixed(2)} MB`;
        }
        error.textContent = file ? check() : '';
        zone.classList.toggle('is-invalid', Boolean(error.textContent));
    };
    input.addEventListener('change', update);
    ['dragenter', 'dragover'].forEach((name) => zone.addEventListener(name, (event) => { event.preventDefault(); zone.classList.add('is-dragging'); }));
    ['dragleave', 'drop'].forEach((name) => zone.addEventListener(name, (event) => { event.preventDefault(); zone.classList.remove('is-dragging'); }));
    zone.addEventListener('drop', (event) => { if (event.dataTransfer?.files.length) { input.files = event.dataTransfer.files; update(); } });
    form.querySelector('[data-import-remove]').addEventListener('click', () => { input.value = ''; update(); });
    form.addEventListener('submit', (event) => {
        const message = check();
        error.textContent = message;
        zone.classList.toggle('is-invalid', Boolean(message));
        if (message) { event.preventDefault(); input.focus(); }
    }, true);
})();
(() => {
    const dialog = document.querySelector('[data-import-error-dialog]');
    const backdrop = document.querySelector('[data-import-error-backdrop]');
    const close = dialog?.querySelector('[data-import-error-close]');
    if (!dialog || !backdrop || !close) return;
    const dismiss = () => {
        dialog.hidden = true;
        backdrop.hidden = true;
    };
    close.addEventListener('click', dismiss);
    dialog.querySelector('[data-import-error-details]')?.addEventListener('click', () => {
        dismiss();
        const details = document.querySelector('#import-latest-errors');
        if (details) {
            details.open = true;
            details.scrollIntoView({ behavior: 'smooth', block: 'center' });
            details.querySelector('summary')?.focus();
        }
    });
    backdrop.addEventListener('click', dismiss);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') dismiss();
    });
    close.focus();
})();
</script>
@endsection

@section('page-scripts')
<script src="{{ asset('date-range.js') }}?v={{ filemtime(public_path('date-range.js')) }}"></script>
@endsection
