@extends('layouts.app', ['title' => 'Penempatan pegawai · Ruang Hadir'])

@section('content')
<section class="admin-screen assignment-screen">
    <div class="admin-hero">
        <div>
            <p class="admin-date">{{ number_format($employees->total(), 0, ',', '.') }} pegawai · Kelola kantor dan penempatan</p>
            <h1>Penempatan</h1>
        </div>
        <div class="admin-hero-actions">
            <span class="date-chip">Kantor aktif</span>
        </div>
    </div>

    <article class="admin-card admin-directory-card">
        <div class="admin-card-heading assignment-heading">
            <div>
                <span class="eyebrow">PENEMPATAN PEGAWAI</span>
                <h2>Kantor dan jabatan</h2>
                <p class="admin-card-description">Atur kantor yang menjadi acuan koordinat dan radius absensi. Pengelolaan jabatan dapat ditambahkan di menu ini.</p>
            </div>
        </div>

        <form class="admin-directory-toolbar assignment-toolbar" method="get" action="{{ route('admin.assignments') }}">
            <div class="admin-directory-toolbar-main">
                <input class="admin-directory-search" name="search" type="search" value="{{ $employeeSearch }}" placeholder="Cari nama, NIP, atau unit" aria-label="Cari pegawai" autocomplete="off">
                <div class="admin-office-combobox" data-office-combobox>
                    <input class="admin-directory-office-search" name="office" type="search" value="{{ $officeSearch }}" placeholder="Cari kantor" aria-label="Cari kantor" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="assignment-office-options">
                    <button class="admin-office-combobox-toggle" type="button" data-office-combobox-toggle aria-label="Buka daftar kantor" aria-expanded="false">⌄</button>
                    <div class="admin-office-options" id="assignment-office-options" data-office-combobox-menu role="listbox" hidden>
                    @foreach($offices as $office)
                        @if($office->office_code)
                            <button type="button" class="admin-office-option" data-office-option role="option" data-value="{{ $office->office_name }}">{{ $office->display_name }}</button>
                        @endif
                    @endforeach
                    </div>
                </div>
            </div>
            <div class="admin-directory-toolbar-actions">
                <label class="admin-page-size"><span>Tampilkan</span>
                    <select name="per_page" aria-label="Jumlah pegawai per halaman">
                        @foreach([25, 50, 100, 200] as $pageSize)
                            <option value="{{ $pageSize }}" @selected($perPage === $pageSize)>{{ $pageSize }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="admin-filter-button" type="submit">Terapkan</button>
            </div>
        </form>

        <p class="admin-directory-count">
            @if($employees->total() > 0)
                Menampilkan {{ $employees->firstItem() }}–{{ $employees->lastItem() }} dari {{ number_format($employees->total(), 0, ',', '.') }} pegawai
            @else
                Menampilkan 0 dari 0 pegawai
            @endif
        </p>

        <div class="admin-directory-table-wrap">
            <table class="admin-directory-table assignment-table">
                <thead>
                    <tr><th>Pegawai</th><th>Unit / jabatan</th><th>Kantor saat ini</th><th>Status penempatan</th><th>Aksi</th></tr>
                </thead>
                <tbody>
                @forelse($employees as $employee)
                    @php
                        $employeeName = trim((string) $employee->name);
                        $nameParts = preg_split('/\s+/', $employeeName, -1, PREG_SPLIT_NO_EMPTY);
                        $initials = collect($nameParts)->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
                        $officeName = $employee->assignedOffice?->display_name ?: ($employee->branch ? \App\Models\Office::displayName($employee->branch) : 'Belum dipetakan');
                        $officeDetail = $employee->assignedOffice?->branch_name ? \App\Models\Office::displayName($employee->assignedOffice->branch_name) : ($employee->branch ? \App\Models\Office::displayName($employee->branch) : 'Mengikuti cabang pegawai');
                        $allowedOfficeIds = $employee->allowedOffices->pluck('id');
                        if ($allowedOfficeIds->isEmpty() && $employee->office_id) {
                            $allowedOfficeIds = collect([$employee->office_id]);
                        }
                    @endphp
                    <tr>
                        <td>
                            <div class="admin-person">
                                <span class="admin-avatar" aria-hidden="true">{{ strtoupper($initials ?: '—') }}</span>
                                <div><b>{{ $employeeName }}</b><span>{{ $employee->employee_id }}</span></div>
                            </div>
                        </td>
                        <td class="muted">{{ $employee->department ?: 'Belum diisi' }}</td>
                        <td><strong class="assignment-office-name">{{ $officeName }}</strong><small>{{ $officeDetail }}</small></td>
                        <td>
                            @if($allowedOfficeIds->isNotEmpty())
                                <span class="admin-directory-status admin-directory-status-ok">{{ $allowedOfficeIds->count() }} lokasi diizinkan</span>
                            @else
                                <span class="admin-directory-status admin-directory-status-none">Mengikuti cabang</span>
                            @endif
                        </td>
                        <td>
                            <button class="admin-employee-action-button" type="button" data-open-assignment data-employee-id="{{ $employee->employee_id }}" data-employee-name="{{ $employeeName }}" data-department="{{ $employee->department ?: '' }}" data-office-ids="{{ $allowedOfficeIds->implode(',') }}" data-primary-office-id="{{ $employee->office_id }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s7-6.2 7-11.5a7 7 0 1 0-14 0C5 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                                <span>Atur lokasi</span>
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="admin-directory-empty">Tidak ada pegawai yang cocok.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($employees->hasPages())<div class="pagination assignment-pagination">{{ $employees->links() }}</div>@endif
    </article>
</section>

<dialog class="admin-reset-dialog admin-assignment-dialog" id="admin-assignment-dialog" aria-labelledby="admin-assignment-title">
    <form method="post" action="{{ route('admin.assignments.office') }}" class="admin-reset-form">
        @csrf
        <div class="admin-reset-heading">
            <div><span class="eyebrow">PENEMPATAN PEGAWAI</span><h2 id="admin-assignment-title">Atur kantor pegawai</h2></div>
            <button class="admin-reset-close" type="button" data-close-assignment aria-label="Tutup">×</button>
        </div>
        <p class="admin-reset-description">Pilih kantor utama yang tampil di dashboard dan lokasi yang boleh dipakai untuk absen. Riwayat lama tidak berubah.</p>
        <div class="admin-reset-employee">
            <span>Pegawai</span>
            <strong id="admin-assignment-employee-name">—</strong>
            <small id="admin-assignment-employee-id">—</small>
        </div>
        <div class="admin-reset-fields admin-assignment-fields">
            <div class="admin-location-field"><span class="admin-location-field-label">Lokasi yang diizinkan</span>
                <div class="admin-location-picker" data-location-picker>
                    <button class="admin-location-summary" type="button" data-location-toggle aria-expanded="false">
                        <span data-location-summary>Pilih lokasi absensi</span><span aria-hidden="true">⌄</span>
                    </button>
                    <div class="admin-location-menu" data-location-menu hidden>
                        <div class="admin-location-search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/></svg><input type="search" data-location-search placeholder="Cari lokasi yang diizinkan..." aria-label="Cari lokasi yang diizinkan" autocomplete="off"></div>
                        <button type="button" class="admin-location-reset" data-location-reset>Ikuti kantor sesuai cabang pegawai</button>
                        <div class="admin-location-options" role="group" aria-label="Daftar lokasi absensi">
                            @foreach($offices as $office)
                                <label class="admin-location-option" data-location-option data-legacy-office="{{ $office->office_code ? 'false' : 'true' }}" data-label="{{ strtolower($office->office_name . ' ' . ($office->branch_name ?: '')) }}" @if(!$office->office_code) hidden @endif>
                                    <input type="checkbox" name="office_ids[]" value="{{ $office->id }}" data-location-checkbox data-label="{{ $office->office_name }}">
                                    <span class="admin-location-check" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m5 12 4 4L19 6"/></svg></span>
                                    <span><b>{{ $office->display_name }}</b><small>{{ $office->office_code ? ($office->branch_name ? \App\Models\Office::displayName($office->branch_name) : 'Lokasi kantor aktif') : 'Lokasi lama yang masih dipilih' }}</small></span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
            <label>Kantor utama
                <select name="primary_office_id" data-location-primary aria-label="Kantor utama"><option value="">Pilih kantor utama</option></select>
                <small>Kantor utama tidak membatasi titik absensi lain yang dipilih.</small>
            </label>
            <label>Unit / jabatan
                <input type="text" name="department" id="admin-assignment-department" maxlength="255" placeholder="Contoh: AO Kredit">
            </label>
        </div>
        <input type="hidden" name="employee_id" id="admin-assignment-employee-input">
        <div class="admin-reset-warning admin-assignment-note"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 2.8 20h18.4L12 3Zm0 6v5m0 3h.01"/></svg><span>Jika semua lokasi dikosongkan, sistem kembali mengikuti kantor sesuai cabang pegawai.</span></div>
        <div class="admin-reset-actions">
            <button class="admin-reset-cancel" type="button" data-close-assignment>Batal</button>
            <button class="admin-reset-submit admin-assignment-submit" type="submit">Simpan penempatan</button>
        </div>
    </form>
</dialog>

<script>
(() => {
    const officeCombobox = document.querySelector('[data-office-combobox]');
    const officeInput = officeCombobox?.querySelector('.admin-directory-office-search');
    const officeMenu = officeCombobox?.querySelector('[data-office-combobox-menu]');
    const officeToggle = officeCombobox?.querySelector('[data-office-combobox-toggle]');
    const officeOptions = officeMenu ? [...officeMenu.querySelectorAll('[data-office-option]')] : [];
    const closeOfficeMenu = () => {
        if (!officeMenu || !officeInput || !officeToggle) return;
        officeMenu.hidden = true;
        officeInput.setAttribute('aria-expanded', 'false');
        officeToggle.setAttribute('aria-expanded', 'false');
    };
    const renderOfficeOptions = () => {
        if (!officeInput || !officeMenu) return 0;
        const query = officeInput.value.trim().toLowerCase();
        let visible = 0;
        officeOptions.forEach((option) => {
            const show = !query || option.dataset.value.toLowerCase().includes(query);
            option.hidden = !show;
            if (show) visible += 1;
        });
        officeMenu.hidden = visible === 0;
        officeInput.setAttribute('aria-expanded', String(visible > 0));
        officeToggle?.setAttribute('aria-expanded', String(visible > 0));
        return visible;
    };
    const openOfficeMenu = () => {
        if (renderOfficeOptions() > 0 && officeMenu) officeMenu.hidden = false;
    };
    officeInput?.addEventListener('focus', openOfficeMenu);
    officeInput?.addEventListener('input', openOfficeMenu);
    officeToggle?.addEventListener('click', () => {
        if (officeMenu?.hidden) openOfficeMenu();
        else closeOfficeMenu();
        officeInput?.focus();
    });
    officeOptions.forEach((option) => option.addEventListener('click', () => {
        if (officeInput) officeInput.value = option.dataset.value || option.textContent.trim();
        closeOfficeMenu();
    }));
    officeInput?.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closeOfficeMenu();
        if (event.key === 'ArrowDown' && officeMenu?.hidden === false) {
            event.preventDefault();
            officeMenu.querySelector('[data-office-option]:not([hidden])')?.focus();
        }
    });
    document.addEventListener('click', (event) => {
        if (officeCombobox && !officeCombobox.contains(event.target)) closeOfficeMenu();
    });

    const locationPicker = document.querySelector('[data-location-picker]');
    const locationMenu = locationPicker?.querySelector('[data-location-menu]');
    const locationToggle = locationPicker?.querySelector('[data-location-toggle]');
    const locationSummary = locationPicker?.querySelector('[data-location-summary]');
    const locationSearch = locationPicker?.querySelector('[data-location-search]');
    const locationOptions = locationPicker ? [...locationPicker.querySelectorAll('[data-location-option]')] : [];
    const locationCheckboxes = locationPicker ? [...locationPicker.querySelectorAll('[data-location-checkbox]')] : [];
    const primaryOffice = document.querySelector('[data-location-primary]');
    const updatePrimaryOffice = (preferredId = primaryOffice?.value || '') => {
        if (!primaryOffice) return;
        const selected = locationCheckboxes.filter((checkbox) => checkbox.checked);
        primaryOffice.replaceChildren(new Option('Pilih kantor utama', ''), ...selected.map((checkbox) => new Option(checkbox.dataset.label, checkbox.value)));
        primaryOffice.value = selected.some((checkbox) => checkbox.value === preferredId) ? preferredId : (selected.length === 1 ? selected[0].value : '');
        primaryOffice.disabled = selected.length === 0;
        primaryOffice.required = selected.length > 0;
    };
    const closeLocationMenu = () => { if (locationMenu) locationMenu.hidden = true; locationToggle?.setAttribute('aria-expanded', 'false'); };
    const updateLocationSummary = () => {
        const selected = locationCheckboxes.filter((checkbox) => checkbox.checked).map((checkbox) => checkbox.dataset.label);
        if (locationSummary) locationSummary.textContent = selected.length ? `${selected.length} lokasi dipilih` : 'Ikuti kantor sesuai cabang pegawai';
    };
    const filterLocationOptions = () => {
        const query = (locationSearch?.value || '').trim().toLowerCase();
        locationOptions.forEach((option) => {
            const selected = option.querySelector('[data-location-checkbox]')?.checked;
            option.hidden = (option.dataset.legacyOffice === 'true' && !selected) || (Boolean(query) && !option.dataset.label.includes(query));
        });
    };
    locationToggle?.addEventListener('click', () => { locationMenu.hidden = !locationMenu.hidden; locationToggle.setAttribute('aria-expanded', String(!locationMenu.hidden)); if (!locationMenu.hidden) locationSearch?.focus(); });
    locationSearch?.addEventListener('input', filterLocationOptions);
    locationCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', () => { updateLocationSummary(); updatePrimaryOffice(); filterLocationOptions(); }));
    locationPicker?.querySelector('[data-location-reset]')?.addEventListener('click', () => { locationCheckboxes.forEach((checkbox) => { checkbox.checked = false; }); updateLocationSummary(); updatePrimaryOffice(); filterLocationOptions(); });
    locationMenu?.addEventListener('click', (event) => event.stopPropagation());
    document.addEventListener('click', (event) => { if (locationPicker && !locationPicker.contains(event.target)) closeLocationMenu(); });

    const dialog = document.querySelector('#admin-assignment-dialog');
    const employeeName = document.querySelector('#admin-assignment-employee-name');
    const employeeId = document.querySelector('#admin-assignment-employee-id');
    const employeeInput = document.querySelector('#admin-assignment-employee-input');
    const departmentInput = document.querySelector('#admin-assignment-department');
    const closeDialog = () => dialog?.close();

    document.querySelectorAll('[data-open-assignment]').forEach((button) => {
        button.addEventListener('click', () => {
            if (employeeName) employeeName.textContent = button.dataset.employeeName || 'Pegawai';
            if (employeeId) employeeId.textContent = button.dataset.employeeId || '—';
            if (employeeInput) employeeInput.value = button.dataset.employeeId || '';
            if (departmentInput) departmentInput.value = button.dataset.department || '';
            const currentOfficeIds = new Set((button.dataset.officeIds || '').split(',').filter(Boolean));
            locationCheckboxes.forEach((checkbox) => { checkbox.checked = currentOfficeIds.has(checkbox.value); });
            updatePrimaryOffice(button.dataset.primaryOfficeId || '');
            if (locationSearch) locationSearch.value = '';
            filterLocationOptions();
            updateLocationSummary();
            closeLocationMenu();
            dialog?.showModal();
        });
    });
    dialog?.querySelectorAll('[data-close-assignment]').forEach((button) => button.addEventListener('click', closeDialog));
    dialog?.addEventListener('click', (event) => { if (event.target === dialog) closeDialog(); });
    dialog?.addEventListener('cancel', (event) => { event.preventDefault(); closeDialog(); });
})();
</script>
@endsection
