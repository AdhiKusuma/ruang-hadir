<div class="office-tree-item">
    <span class="office-tree-icon office-tree-child-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 21V7l8-4 8 4v14M2 21h20M9 21v-5h6v5M8 9h1m6 0h1M8 12h1m6 0h1"/></svg></span>
    <div class="office-tree-item-name">
        <strong>{{ $office->display_name }}</strong>
        <small>{{ $office->office_code ?: 'Tanpa kode' }} · {{ $office->office_type ?: 'Jenis belum diisi' }}</small>
    </div>
    <div class="office-tree-location">
        @if($office->latitude !== null && $office->longitude !== null)
            <span>{{ number_format((float) $office->latitude, 7, '.', '') }}, {{ number_format((float) $office->longitude, 7, '.', '') }}</span>
            <a href="https://www.google.com/maps/search/?api=1&amp;query={{ $office->latitude }},{{ $office->longitude }}" target="_blank" rel="noopener">Lihat peta</a>
        @else
            <span>Koordinat belum diisi</span>
        @endif
    </div>
    <span class="office-tree-radius">{{ number_format($office->radius_m, 0, ',', '.') }} m</span>
    <span class="status {{ $office->active ? 'status-ok' : 'status-rejected' }}">{{ $office->active ? 'Aktif' : 'Nonaktif' }}</span>
    <a class="button button-ghost office-edit-button" href="{{ route('admin.offices', ['edit' => $office->id, 'search' => request('search'), 'type' => request('type'), 'branch' => request('branch')]) }}" aria-label="Edit {{ $office->display_name }}" title="Edit kantor">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16.5-.8 4.3 4.3-.8L18.8 8.7a2.1 2.1 0 0 0-3-3L4 16.5Z"/><path d="m14.5 7.5 2 2"/></svg>
    </a>
</div>
