@extends('layouts.app', ['title' => 'Kantor & radius · Ruang Hadir'])

@section('content')
<section class="admin-screen office-screen">
    <div class="admin-hero">
        <div>
            <p class="admin-date">{{ $offices->total() }} kantor terdaftar · Pengaturan lokasi absensi</p>
            <h1>Kantor &amp; radius</h1>
        </div>
    </div>

    <div class="office-layout">
        <section class="admin-card office-form-card">
            <div class="admin-card-heading">
                <div>
                    <span class="eyebrow">{{ $editingOffice ? 'EDIT KANTOR' : 'KANTOR BARU' }}</span>
                    <h2>{{ $editingOffice ? 'Perbarui titik kantor' : 'Tambah titik kantor' }}</h2>
                </div>
                @if($editingOffice)
                    <a class="button button-ghost" href="{{ route('admin.offices') }}">Batal</a>
                @endif
            </div>
            <p class="muted office-form-note">Pastikan titik berada di area kantor sebenarnya. Radius dapat diatur berbeda untuk setiap lokasi.</p>

            <form method="post" action="{{ $editingOffice ? route('admin.offices.update', $editingOffice) : route('admin.offices.store') }}" class="stack-md">
                @csrf
                @if($editingOffice)
                    @method('PUT')
                @endif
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
                <div class="form-grid">
                    <label>Radius geofence
                        <div class="office-radius-input"><input name="radius_m" type="number" min="10" max="10000" value="{{ old('radius_m', $editingOffice?->radius_m ?? config('attendance.default_radius_m')) }}" required><span>meter</span></div>
                    </label>
                    <label class="check-row office-active-row">
                        <input name="active" type="checkbox" value="1" @checked(old('active', $editingOffice?->active ?? true))>
                        <span>Jadikan kantor aktif untuk absensi</span>
                    </label>
                </div>
                <button class="button button-primary button-wide" type="submit">{{ $editingOffice ? 'Simpan perubahan' : 'Simpan kantor' }}</button>
            </form>
        </section>

        <section class="admin-card office-list-card">
            <div class="admin-card-heading">
                <div>
                    <span class="eyebrow">DAFTAR LOKASI</span>
                    <h2>Kantor terdaftar</h2>
                </div>
                <span class="date-chip">{{ $offices->total() }} lokasi</span>
            </div>
            <form class="admin-office-search" method="get">
                <input name="search" value="{{ request('search') }}" placeholder="Cari kantor atau cabang..." aria-label="Cari kantor atau cabang">
                <button class="button button-secondary" type="submit">Cari</button>
            </form>
            <div class="admin-office-table-wrap">
                <table class="admin-office-table">
                    <thead>
                        <tr><th>Kantor</th><th>Koordinat</th><th>Radius</th><th>Status</th><th></th></tr>
                    </thead>
                    <tbody>
                    @forelse($offices as $office)
                        <tr>
                            <td><strong>{{ $office->office_name }}</strong><small>{{ $office->branch_name ?: $office->branch_code ?: 'Cabang belum diisi' }}</small></td>
                            <td>
                                @if($office->latitude !== null && $office->longitude !== null)
                                    <span class="office-coordinates">{{ number_format((float) $office->latitude, 7, '.', '') }}, {{ number_format((float) $office->longitude, 7, '.', '') }}</span>
                                    <a class="location-link" href="https://www.openstreetmap.org/?mlat={{ $office->latitude }}&amp;mlon={{ $office->longitude }}#map=18/{{ $office->latitude }}/{{ $office->longitude }}" target="_blank" rel="noopener">Lihat peta</a>
                                @else
                                    <span class="muted">Belum diisi</span>
                                @endif
                            </td>
                            <td>{{ number_format($office->radius_m, 0, ',', '.') }} m</td>
                            <td><span class="status {{ $office->active ? 'status-ok' : 'status-rejected' }}">{{ $office->active ? 'Aktif' : 'Nonaktif' }}</span></td>
                            <td><a class="button button-ghost" href="{{ route('admin.offices', ['edit' => $office->id, 'search' => request('search')]) }}">Edit</a></td>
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
