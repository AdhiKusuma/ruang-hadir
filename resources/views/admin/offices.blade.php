@extends('layouts.app', ['title' => 'Kantor & radius · Ruang Hadir'])

@section('content')
<section class="admin-screen office-screen">
    <div class="admin-hero">
        <div>
            <p class="admin-date">{{ $offices->total() }} kantor terdaftar · Pengaturan lokasi absensi</p>
            <h1>Kantor &amp; radius</h1>
        </div>
    </div>

    <dialog class="office-dialog" id="office-dialog" aria-labelledby="office-dialog-title" @if($editingOffice || $errors->any()) open @endif>
        <section class="admin-card office-form-card">
            <div class="admin-card-heading">
                <div>
                    <span class="eyebrow">{{ $editingOffice ? 'EDIT KANTOR' : 'KANTOR BARU' }}</span>
                    <h2 id="office-dialog-title">{{ $editingOffice ? 'Perbarui titik kantor' : 'Tambah titik kantor' }}</h2>
                </div>
                @if($editingOffice)
                    <a class="icon-btn" href="{{ route('admin.offices', ['search' => request('search')]) }}" aria-label="Tutup dialog">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
                    </a>
                @else
                    <button class="icon-btn" type="button" data-close-office aria-label="Tutup dialog">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
                    </button>
                @endif
            </div>
            <p class="muted office-form-note">Pastikan titik berada di area kantor sebenarnya. Radius dapat diatur berbeda untuk setiap lokasi.</p>

            <form method="post" action="{{ $editingOffice ? route('admin.offices.update', $editingOffice) : route('admin.offices.store') }}" class="stack-md">
                @csrf
                @if($editingOffice)
                    @method('PUT')
                @endif
                <div class="office-form-section">
                    <span class="office-section-label">INFORMASI KANTOR</span>
                    <div class="form-grid">
                        <label>Nama kantor
                            <input name="office_name" value="{{ old('office_name', $editingOffice?->office_name) }}" placeholder="Contoh: Kantor Pusat" required>
                        </label>
                        <label>Jenis kantor
                            <input name="office_type" value="{{ old('office_type', $editingOffice?->office_type) }}" placeholder="Contoh: Kantor pusat">
                        </label>
                    </div>
                    <div class="form-grid">
                        <label>Kode cabang
                            <input name="branch_code" value="{{ old('branch_code', $editingOffice?->branch_code) }}" placeholder="Contoh: PUSAT">
                        </label>
                        <label>Nama cabang
                            <input name="branch_name" value="{{ old('branch_name', $editingOffice?->branch_name) }}" placeholder="Contoh: Kantor Pusat">
                        </label>
                    </div>
                </div>
                <div class="office-form-section">
                    <span class="office-section-label">KOORDINAT KANTOR</span>
                    <div class="form-grid">
                        <label>Latitude
                            <input id="office-latitude" name="latitude" type="number" step="0.0000001" min="-90" max="90" value="{{ old('latitude', $editingOffice?->latitude) }}" placeholder="-6.2000000" required>
                        </label>
                        <label>Longitude
                            <input id="office-longitude" name="longitude" type="number" step="0.0000001" min="-180" max="180" value="{{ old('longitude', $editingOffice?->longitude) }}" placeholder="106.8166667" required>
                        </label>
                    </div>
                    <div class="office-coordinate-actions">
                        <button class="button button-secondary" id="use-office-location" type="button">Gunakan lokasi perangkat</button>
                        <span class="muted" id="office-location-status">Atau masukkan koordinat dari Google Maps.</span>
                    </div>
                </div>
                <div class="office-form-section">
                    <span class="office-section-label">RADIUS ABSENSI</span>
                    <div class="form-grid">
                        <label>Radius geofence
                            <div class="office-radius-input"><input name="radius_m" type="number" min="10" max="10000" value="{{ old('radius_m', $editingOffice?->radius_m ?? config('attendance.default_radius_m')) }}" required><span>meter</span></div>
                        </label>
                        <label class="check-row office-active-row">
                            <input name="active" type="checkbox" value="1" @checked(old('active', $editingOffice?->active ?? true))>
                            <span>Jadikan kantor aktif untuk absensi</span>
                        </label>
                    </div>
                </div>
                <button class="button button-primary button-wide" type="submit">{{ $editingOffice ? 'Simpan perubahan' : 'Simpan kantor' }}</button>
            </form>
        </section>
    </dialog>

    <div class="office-layout office-list-layout">
        <section class="admin-card office-list-card">
            <div class="admin-card-heading">
                <div>
                    <span class="eyebrow">DAFTAR LOKASI</span>
                    <h2>Kantor terdaftar</h2>
                </div>
                <div class="office-list-actions">
                    @if($editingOffice)
                        <a class="button button-secondary" href="{{ route('admin.offices', ['search' => request('search')]) }}">Tambah kantor</a>
                    @else
                        <button class="button button-primary" type="button" data-open-office>Tambah kantor</button>
                    @endif
                    <span class="date-chip">{{ $offices->total() }} lokasi</span>
                </div>
            </div>
            <form class="admin-office-search" method="get">
                <input name="search" value="{{ request('search') }}" placeholder="Cari kantor atau cabang..." aria-label="Cari kantor atau cabang">
                <button class="button button-secondary" type="submit">Cari</button>
            </form>
            <div class="admin-office-table-wrap">
                <table class="admin-office-table">
                    <thead>
                        <tr><th>Kantor</th><th>Koordinat</th><th>Radius</th><th>Status</th><th>Aksi</th></tr>
                    </thead>
                    <tbody>
                    @forelse($offices as $office)
                        <tr>
                            <td><strong>{{ $office->office_name }}</strong><small>{{ $office->branch_name ?: $office->branch_code ?: 'Cabang belum diisi' }}</small></td>
                            <td>
                                @if($office->latitude !== null && $office->longitude !== null)
                                    <div class="office-data-with-icon">
                                        <span class="office-data-icon" aria-hidden="true">
                                            <svg viewBox="0 0 24 24"><path d="M12 21s7-6.2 7-11.5a7 7 0 1 0-14 0C5 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                                        </span>
                                        <div>
                                            <span class="office-coordinates">{{ number_format((float) $office->latitude, 7, '.', '') }}, {{ number_format((float) $office->longitude, 7, '.', '') }}</span>
                                            <a class="location-link" href="https://www.google.com/maps/search/?api=1&amp;query={{ $office->latitude }},{{ $office->longitude }}" target="_blank" rel="noopener">Lihat peta</a>
                                        </div>
                                    </div>
                                @else
                                    <span class="muted">Belum diisi</span>
                                @endif
                            </td>
                            <td>
                                <div class="office-data-with-icon office-radius-value">
                                    <span class="office-data-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3 2"/></svg>
                                    </span>
                                    <span>{{ number_format($office->radius_m, 0, ',', '.') }} m</span>
                                </div>
                            </td>
                            <td><span class="status {{ $office->active ? 'status-ok' : 'status-rejected' }}">{{ $office->active ? 'Aktif' : 'Nonaktif' }}</span></td>
                            <td>
                                <a class="button button-ghost office-edit-button" href="{{ route('admin.offices', ['edit' => $office->id, 'search' => request('search')]) }}" aria-label="Edit {{ $office->office_name }}" title="Edit kantor">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16.5-.8 4.3 4.3-.8L18.8 8.7a2.1 2.1 0 0 0-3-3L4 16.5Z"/><path d="m14.5 7.5 2 2"/></svg>
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr><td class="empty-state" colspan="5">Belum ada kantor yang terdaftar.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @if($offices->hasPages())
                <div class="pagination">{{ $offices->links() }}</div>
            @endif
        </section>
    </div>
</section>

<script>
    const officeLocationButton = document.querySelector('#use-office-location');
    const officeLocationStatus = document.querySelector('#office-location-status');
    const officeDialog = document.querySelector('#office-dialog');
    if (officeDialog?.hasAttribute('open')) {
        officeDialog.removeAttribute('open');
        officeDialog.showModal();
    }
    document.querySelector('[data-open-office]')?.addEventListener('click', () => officeDialog?.showModal());
    document.querySelector('[data-close-office]')?.addEventListener('click', () => officeDialog?.close());
    officeDialog?.addEventListener('click', (event) => {
        if (event.target === officeDialog) officeDialog.close();
    });
    officeLocationButton?.addEventListener('click', () => {
        if (!navigator.geolocation) {
            officeLocationStatus.textContent = 'Browser ini tidak mendukung lokasi perangkat.';
            return;
        }
        officeLocationButton.disabled = true;
        officeLocationButton.textContent = 'Mengambil lokasi...';
        navigator.geolocation.getCurrentPosition((position) => {
            document.querySelector('#office-latitude').value = position.coords.latitude.toFixed(7);
            document.querySelector('#office-longitude').value = position.coords.longitude.toFixed(7);
            officeLocationStatus.textContent = 'Koordinat terisi dari lokasi perangkat.';
            officeLocationButton.disabled = false;
            officeLocationButton.textContent = 'Gunakan lokasi perangkat';
        }, () => {
            officeLocationStatus.textContent = 'Lokasi tidak tersedia. Pastikan izin lokasi browser aktif.';
            officeLocationButton.disabled = false;
            officeLocationButton.textContent = 'Gunakan lokasi perangkat';
        }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 });
    });
</script>
@endsection
