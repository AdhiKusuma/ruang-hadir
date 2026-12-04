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
                            <button type="button" class="admin-office-option" data-office-option role="option" data-value="{{ $office->office_name }}">{{ $office->office_name }}</button>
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
                        $officeName = $employee->assignedOffice?->office_name ?: ($employee->branch ?: 'Belum dipetakan');
                        $officeDetail = $employee->assignedOffice?->branch_name ?: ($employee->branch ?: 'Mengikuti cabang pegawai');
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
                            @if($employee->office_id)
                                <span class="admin-directory-status admin-directory-status-ok">Penempatan khusus</span>
                            @else
                                <span class="admin-directory-status admin-directory-status-none">Mengikuti cabang</span>
                            @endif
                        </td>
                        <td>
                            <button class="admin-employee-action-button" type="button" data-open-assignment data-employee-id="{{ $employee->employee_id }}" data-employee-name="{{ $employeeName }}" data-department="{{ $employee->department ?: '' }}" data-office-id="{{ $employee->office_id ?: '' }}" data-office-name="{{ $officeName }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s7-6.2 7-11.5a7 7 0 1 0-14 0C5 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                                <span>Atur kantor</span>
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
        <p class="admin-reset-description">Pilih kantor yang menjadi acuan absensi pegawai. Riwayat absensi yang sudah tersimpan tidak berubah.</p>
        <div class="admin-reset-employee">
            <span>Pegawai</span>
            <strong id="admin-assignment-employee-name">—</strong>
            <small id="admin-assignment-employee-id">—</small>
        </div>
        <div class="admin-reset-fields admin-assignment-fields">
            <label>Kantor penempatan
                <div class="admin-office-combobox admin-assignment-combobox" data-assignment-office-combobox>
                    <input class="admin-assignment-office-search" id="admin-assignment-office-search" type="search" value="Ikuti cabang pegawai (otomatis)" placeholder="Cari kantor..." aria-label="Cari kantor penempatan" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="admin-assignment-office-options">
                    <button class="admin-office-combobox-toggle" type="button" data-assignment-office-toggle aria-label="Buka daftar kantor" aria-expanded="false">⌄</button>
                    <div class="admin-office-options" id="admin-assignment-office-options" data-assignment-office-menu role="listbox" hidden>
                        <button type="button" class="admin-office-option" data-assignment-office-option data-value="" data-label="Ikuti cabang pegawai (otomatis)" role="option">Ikuti cabang pegawai (otomatis)</button>
                        @foreach($offices as $office)
                            <button type="button" class="admin-office-option" data-assignment-office-option data-value="{{ $office->id }}" data-label="{{ $office->office_name }} · {{ $office->branch_name ?: 'Cabang terkait' }}" role="option">{{ $office->office_name }}{{ $office->branch_name ? ' · ' . $office->branch_name : '' }}</button>
                        @endforeach
                    </div>
                </div>
            </label>
            <label>Unit / jabatan
                <input type="text" name="department" id="admin-assignment-department" maxlength="255" placeholder="Contoh: AO Kredit">
            </label>
        </div>
        <input type="hidden" name="employee_id" id="admin-assignment-employee-input">
        <input type="hidden" name="office_id" id="admin-assignment-office-value" value="">
        <div class="admin-reset-warning admin-assignment-note"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 2.8 20h18.4L12 3Zm0 6v5m0 3h.01"/></svg><span>Gunakan opsi otomatis jika pegawai kembali mengikuti kantor sesuai cabangnya.</span></div>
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

    const assignmentOfficeCombobox = document.querySelector('[data-assignment-office-combobox]');
    const assignmentOfficeInput = assignmentOfficeCombobox?.querySelector('.admin-assignment-office-search');
    const assignmentOfficeValue = document.querySelector('#admin-assignment-office-value');
    const assignmentOfficeMenu = assignmentOfficeCombobox?.querySelector('[data-assignment-office-menu]');
    const assignmentOfficeToggle = assignmentOfficeCombobox?.querySelector('[data-assignment-office-toggle]');
    const assignmentOfficeOptions = assignmentOfficeMenu ? [...assignmentOfficeMenu.querySelectorAll('[data-assignment-office-option]')] : [];
    const closeAssignmentOfficeMenu = () => {
        if (!assignmentOfficeMenu || !assignmentOfficeInput || !assignmentOfficeToggle) return;
        assignmentOfficeMenu.hidden = true;
        assignmentOfficeInput.setAttribute('aria-expanded', 'false');
        assignmentOfficeToggle.setAttribute('aria-expanded', 'false');
    };
    const renderAssignmentOfficeOptions = () => {
        if (!assignmentOfficeInput || !assignmentOfficeMenu) return 0;
        const query = assignmentOfficeInput.value.trim().toLowerCase();
        let visible = 0;
        assignmentOfficeOptions.forEach((option) => {
            const label = option.dataset.label?.toLowerCase() || '';
            const show = !query || label.includes(query);
            option.hidden = !show;
            if (show) visible += 1;
        });
        assignmentOfficeMenu.hidden = visible === 0;
        assignmentOfficeInput.setAttribute('aria-expanded', String(visible > 0));
        assignmentOfficeToggle?.setAttribute('aria-expanded', String(visible > 0));
        return visible;
    };
    const openAssignmentOfficeMenu = () => {
        if (renderAssignmentOfficeOptions() > 0 && assignmentOfficeMenu) assignmentOfficeMenu.hidden = false;
    };
    assignmentOfficeInput?.addEventListener('focus', openAssignmentOfficeMenu);
    assignmentOfficeInput?.addEventListener('input', openAssignmentOfficeMenu);
    assignmentOfficeToggle?.addEventListener('click', () => {
        if (assignmentOfficeMenu?.hidden) openAssignmentOfficeMenu();
        else closeAssignmentOfficeMenu();
        assignmentOfficeInput?.focus();
    });
    assignmentOfficeOptions.forEach((option) => option.addEventListener('click', () => {
        if (assignmentOfficeInput) assignmentOfficeInput.value = option.dataset.label || option.textContent.trim();
        if (assignmentOfficeValue) assignmentOfficeValue.value = option.dataset.value || '';
        closeAssignmentOfficeMenu();
    }));
    assignmentOfficeInput?.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closeAssignmentOfficeMenu();
        if (event.key === 'ArrowDown' && assignmentOfficeMenu?.hidden === false) {
            event.preventDefault();
            assignmentOfficeMenu.querySelector('[data-assignment-office-option]:not([hidden])')?.focus();
        }
    });
    assignmentOfficeMenu?.addEventListener('click', (event) => event.stopPropagation());
    document.addEventListener('click', (event) => {
        if (assignmentOfficeCombobox && !assignmentOfficeCombobox.contains(event.target)) closeAssignmentOfficeMenu();
    });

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
            const currentOfficeId = button.dataset.officeId || '';
            const currentOffice = assignmentOfficeOptions.find((option) => option.dataset.value === currentOfficeId) || assignmentOfficeOptions[0];
            if (currentOffice) {
                if (assignmentOfficeInput) assignmentOfficeInput.value = currentOffice.dataset.label || currentOffice.textContent.trim();
                if (assignmentOfficeValue) assignmentOfficeValue.value = currentOffice.dataset.value || '';
            }
            closeAssignmentOfficeMenu();
            dialog?.showModal();
        });
    });
    dialog?.querySelectorAll('[data-close-assignment]').forEach((button) => button.addEventListener('click', closeDialog));
    dialog?.addEventListener('click', (event) => { if (event.target === dialog) closeDialog(); });
    dialog?.addEventListener('cancel', (event) => { event.preventDefault(); closeDialog(); });
})();
</script>
@endsection
