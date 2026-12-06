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
                            <select name="office_type" data-searchable aria-label="Jenis kantor">
                                <option value="">Pilih jenis kantor</option>
                                @foreach($officeTypes as $type)<option value="{{ $type }}" @selected(old('office_type', $editingOffice?->office_type) === $type)>{{ $type }}</option>@endforeach
                            </select>
                        </label>
                    </div>
                    <div class="form-grid">
                        <label>Kode cabang
                            <input name="branch_code" value="{{ old('branch_code', $editingOffice?->branch_code) }}" placeholder="Contoh: PUSAT">
                        </label>
                        <label>Cabang induk
                            <select name="branch_name" data-searchable aria-label="Cabang induk">
                                <option value="">Tanpa cabang induk</option>
                                @foreach($parentBranches as $branch)<option value="{{ $branch }}" @selected(old('branch_name', $editingOffice?->branch_name) === $branch)>{{ \App\Models\Office::displayName($branch) }}</option>@endforeach
                            </select>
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
                        <div class="office-active-field">
                            <span class="office-active-label">Status kantor</span>
                            <label class="check-row office-active-row">
                                <input name="active" type="checkbox" value="1" @checked(old('active', $editingOffice?->active ?? true))>
                                <span>Aktif untuk absensi</span>
                            </label>
                        </div>
                    </div>
                </div>
                <div class="office-map-preview">
                    <div class="office-map-heading"><strong>Preview lokasi</strong><span id="office-map-radius">—</span></div>
                    <div id="office-preview-map" class="office-preview-map" aria-label="Peta titik kantor dan radius absensi"></div>
                    <p id="office-map-status" class="office-map-help" role="status">Memuat peta...</p>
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
                            <td><strong>{{ $office->display_name }}</strong><small>{{ $office->branch_name ? \App\Models\Office::displayName($office->branch_name) : ($office->branch_code ?: 'Cabang belum diisi') }}</small></td>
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
                                <a class="button button-ghost office-edit-button" href="{{ route('admin.offices', ['edit' => $office->id, 'search' => request('search')]) }}" aria-label="Edit {{ $office->display_name }}" title="Edit kantor">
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

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="anonymous">
<script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="anonymous"></script>
<script>
(() => {
    const officeSearchForm = document.querySelector('.admin-office-search');
    const officeSearchInput = officeSearchForm?.querySelector('input[name="search"]');
    let officeSearchTimer;
    const officeSearchShouldRefocus = new URL(window.location.href).searchParams.get('office_focus') === '1';
    const submitOfficeSearch = () => {
        if (!officeSearchForm) return;
        let focusMarker = officeSearchForm.querySelector('input[name="office_focus"]');
        if (!focusMarker) {
            focusMarker = document.createElement('input');
            focusMarker.type = 'hidden';
            focusMarker.name = 'office_focus';
            officeSearchForm.appendChild(focusMarker);
        }
        focusMarker.value = '1';
        officeSearchForm.requestSubmit();
    };

    if (officeSearchShouldRefocus && officeSearchInput) {
        window.requestAnimationFrame(() => {
            officeSearchInput.focus({ preventScroll: true });
            officeSearchInput.setSelectionRange(officeSearchInput.value.length, officeSearchInput.value.length);
            const cleanUrl = new URL(window.location.href);
            cleanUrl.searchParams.delete('office_focus');
            window.history.replaceState({}, '', cleanUrl);
        });
    }

    officeSearchInput?.addEventListener('input', () => {
        window.clearTimeout(officeSearchTimer);
        officeSearchTimer = window.setTimeout(submitOfficeSearch, 400);
    });
    officeSearchInput?.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        window.clearTimeout(officeSearchTimer);
        submitOfficeSearch();
    });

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
            document.querySelector('#office-latitude').dispatchEvent(new Event('input', { bubbles: true }));
            officeLocationStatus.textContent = 'Koordinat terisi dari lokasi perangkat.';
            officeLocationButton.disabled = false;
            officeLocationButton.textContent = 'Gunakan lokasi perangkat';
        }, () => {
            officeLocationStatus.textContent = 'Lokasi tidak tersedia. Pastikan izin lokasi browser aktif.';
            officeLocationButton.disabled = false;
            officeLocationButton.textContent = 'Gunakan lokasi perangkat';
        }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 });
    });
    const latitude = document.querySelector('#office-latitude');
    const longitude = document.querySelector('#office-longitude');
    const radius = officeDialog?.querySelector('[name="radius_m"]');
    const mapElement = document.querySelector('#office-preview-map');
    const mapStatus = document.querySelector('#office-map-status');
    const radiusLabel = document.querySelector('#office-map-radius');
    let map, marker, circle;
    const coordinates = () => {
        if (!latitude.value.trim() || !longitude.value.trim()) return null;
        const lat = Number(latitude.value), lng = Number(longitude.value);
        return Number.isFinite(lat) && Number.isFinite(lng) && Math.abs(lat) <= 90 && Math.abs(lng) <= 180 ? [lat, lng] : null;
    };
    const updateMap = (fit = true) => {
        if (!map) return;
        const point = coordinates();
        const meters = Number(radius.value);
        const validRadius = Number.isFinite(meters) && meters >= 10 && meters <= 10000;
        radiusLabel.textContent = validRadius ? `Radius ${meters.toLocaleString('id-ID')} meter` : 'Periksa radius';
        if (!point) {
            if (marker) map.removeLayer(marker);
            if (circle) map.removeLayer(circle);
            mapStatus.textContent = 'Klik peta untuk menentukan titik atau isi koordinat yang valid.';
            return;
        }
        if (!marker) {
            marker = L.marker(point, { draggable: true, title: 'Geser titik kantor', alt: 'Titik kantor' });
            marker.on('drag', () => setCoordinates(marker.getLatLng(), false));
        }
        marker.setLatLng(point).addTo(map);
        if (!circle) circle = L.circle(point, { color: '#168588', fillColor: '#168588', fillOpacity: .15, weight: 2, interactive: false });
        if (validRadius) circle.setLatLng(point).setRadius(meters).addTo(map);
        else map.removeLayer(circle);
        if (fit) {
            if (validRadius) map.fitBounds(circle.getBounds(), { padding: [30, 30], maxZoom: 18, animate: false });
            else map.setView(point, 16);
        }
        mapStatus.textContent = 'Klik peta atau geser pin untuk mengubah titik. Simpan perubahan setelah lokasi sesuai.';
    };
    const setCoordinates = (point, fit = false) => {
        latitude.value = point.lat.toFixed(7);
        longitude.value = point.lng.toFixed(7);
        updateMap(fit);
    };
    const showMap = () => {
        if (!officeDialog?.open) return;
        if (!window.L) {
            mapStatus.textContent = 'Peta gagal dimuat. Periksa koneksi internet. Koordinat tetap dapat diisi manual.';
            return;
        }
        if (!map) {
            map = L.map(mapElement, { scrollWheelZoom: false }).setView([-6.9752, 110.4155], 13);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
            }).on('tileerror', () => { mapStatus.textContent = 'Latar peta gagal dimuat. Periksa koneksi internet.'; }).addTo(map);
            map.on('click', (event) => setCoordinates(event.latlng));
        }
        requestAnimationFrame(() => { map.invalidateSize(); updateMap(); });
    };
    [latitude, longitude, radius].forEach((input) => input?.addEventListener('input', () => updateMap()));
    new MutationObserver(showMap).observe(officeDialog, { attributes: true, attributeFilter: ['open'] });
    showMap();
})();
</script>
@endsection
