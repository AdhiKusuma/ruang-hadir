@extends('layouts.app', ['title' => ($module === 'audit-logs' ? 'Audit Logs' : ucfirst(str_replace('-', ' ', $module))) . ' · Ruang Hadir'])

@section('content')
@php
    $copy = [
        'audit-logs' => ['Audit Logs', 'Telusuri aktivitas dan perubahan yang dilakukan dari dashboard admin.'],
        'users' => ['Manajemen Pengguna', 'Kelola akun admin dan pegawai yang dapat mengakses aplikasi.'],
        'settings' => ['Pengaturan', 'Kelola radius, verifikasi wajah, masa sesi, dan kontak bantuan.'],
        'schedules' => ['Jadwal kerja', 'Atur jam kerja mingguan dan kalender hari libur.'],
        'leave-types' => ['Master pengajuan cuti', 'Kelola jenis cuti yang tersedia untuk pegawai.'],
        'documents' => ['Dokumen & pengumuman', 'Bagikan informasi internal dan berkas kepada pegawai.'],
        'claims' => ['Klaim & reimbursement', 'Tinjau pengajuan penggantian biaya pegawai.'],
        'overtime' => ['Pengajuan lembur', 'Tinjau dan putuskan pengajuan jam lembur pegawai.'],
    ][$module] ?? ['Administrasi', 'Kelola kebutuhan administrasi Ruang Hadir.'];
    $statusLabel = static fn ($status) => match (strtoupper((string) $status)) {
        'PENDING' => 'Menunggu', 'APPROVED' => 'Disetujui', 'REJECTED' => 'Ditolak', default => $status,
    };
@endphp

<section class="admin-screen admin-management-screen admin-management-{{ $module }}">
    <div class="admin-hero">
        <div><p class="admin-date">Ruang administrasi</p><h1>{{ $copy[0] }}</h1></div>
    </div>

    @if($module === 'audit-logs')
        <article class="admin-card admin-management-card">
            <div class="admin-card-heading"><div><span class="eyebrow">JEJAK PERUBAHAN</span><h2>Aktivitas admin</h2></div><span>{{ number_format($logs->total(), 0, ',', '.') }} catatan</span></div>
            <p class="admin-card-description">Setiap perubahan admin dicatat otomatis beserta waktu, akun, route, dan alamat IP.</p>
            <form class="admin-management-toolbar" method="get"><input type="search" name="search" value="{{ $search }}" placeholder="Cari aktivitas atau admin..." aria-label="Cari audit log"><select name="action"><option value="">Semua aksi</option>@foreach(['post', 'put', 'patch', 'delete'] as $value)<option value="{{ $value }}" @selected($action === $value)>{{ strtoupper($value) }}</option>@endforeach</select><button class="admin-filter-button" type="submit">Terapkan</button></form>
            <div class="admin-management-table-wrap"><table class="admin-management-table"><thead><tr><th>Waktu</th><th>Admin</th><th>Aktivitas</th><th>Route</th><th>IP</th></tr></thead><tbody>@forelse($logs as $log)<tr><td class="tabular-nums">{{ $log->created_at?->timezone(config('attendance.timezone'))->format('d/m/Y H.i') }}</td><td><strong>{{ $log->user?->name ?: 'Sistem' }}</strong><small>{{ $log->user?->employee_id ?: '—' }}</small></td><td>{{ $log->description }}</td><td><code>{{ $log->route_name ?: '—' }}</code></td><td class="muted">{{ $log->ip_address ?: '—' }}</td></tr>@empty<tr><td colspan="5" class="admin-directory-empty">Belum ada aktivitas admin yang tercatat.</td></tr>@endforelse</tbody></table></div>
            @if($logs->hasPages())<div class="admin-management-pagination">{{ $logs->links() }}</div>@endif
        </article>
    @elseif($module === 'users')
        <div class="admin-management-grid admin-users-grid">
            <article class="admin-card admin-management-card admin-users-card"><div class="admin-card-heading"><div><span class="eyebrow">DAFTAR AKUN</span><h2>Pengguna dashboard</h2></div><button class="admin-filter-button admin-users-add-button" type="button" data-open-user-create><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg>Tambah akun</button></div><p class="admin-card-description">Kelola akun admin dan pegawai, lihat status akses, serta atur PIN dari satu daftar.</p>
                @if($role !== 'admin')
                <div class="admin-face-inline" aria-label="Status pendaftaran wajah">
                    <div class="admin-face-inline-heading"><div class="admin-face-inline-title"><span class="admin-face-inline-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8 4.5A3.5 3.5 0 0 1 12 3a3.5 3.5 0 0 1 4 1.5A3.5 3.5 0 0 1 19.5 8 3.5 3.5 0 0 1 21 12a3.5 3.5 0 0 1-1.5 4A3.5 3.5 0 0 1 16 19.5 3.5 3.5 0 0 1 12 21a3.5 3.5 0 0 1-4-1.5A3.5 3.5 0 0 1 4.5 16 3.5 3.5 0 0 1 3 12a3.5 3.5 0 0 1 1.5-4A3.5 3.5 0 0 1 8 4.5Z"></path><circle cx="12" cy="12" r="3"></circle></svg></span><span class="eyebrow">PENDAFTARAN WAJAH</span></div><span class="admin-face-status-total">{{ number_format(($faceCounts['registered'] ?? 0) + ($faceCounts['unregistered'] ?? 0), 0, ',', '.') }} pegawai</span></div>
                    <div class="admin-face-inline-content">
                        <div class="admin-face-status-summary">
                            <a class="admin-face-status-item is-registered" href="{{ route('admin.users', ['role' => 'employee', 'face' => 'registered', 'search' => $search ?: null]) }}"><span class="admin-face-status-dot" aria-hidden="true"></span><span><strong>{{ number_format($faceCounts['registered'] ?? 0, 0, ',', '.') }}</strong><small>Wajah terdaftar</small></span><span class="admin-face-status-arrow" aria-hidden="true">→</span></a>
                            <a class="admin-face-status-item is-unregistered" href="{{ route('admin.users', ['role' => 'employee', 'face' => 'unregistered', 'search' => $search ?: null]) }}"><span class="admin-face-status-dot" aria-hidden="true"></span><span><strong>{{ number_format($faceCounts['unregistered'] ?? 0, 0, ',', '.') }}</strong><small>Belum terdaftar</small></span><span class="admin-face-status-arrow" aria-hidden="true">→</span></a>
                        </div>
                    </div>
                </div>
                @endif
<div class="admin-user-filters" role="group" aria-label="Filter jenis akun"><a class="{{ $role === 'all' ? 'is-active' : '' }}" href="{{ route('admin.users', ['role' => 'all', 'search' => $search ?: null]) }}">Semua</a><a class="{{ $role === 'admin' ? 'is-active' : '' }}" href="{{ route('admin.users', ['role' => 'admin', 'search' => $search ?: null]) }}">Admin</a><a class="{{ $role === 'employee' ? 'is-active' : '' }}" href="{{ route('admin.users', ['role' => 'employee', 'search' => $search ?: null]) }}">Pegawai</a></div><form class="admin-management-toolbar" method="get"><input type="hidden" name="role" value="{{ $role }}"><input type="search" name="search" value="{{ $search }}" placeholder="Cari nama atau ID pegawai..." aria-label="Cari pengguna"><button class="admin-filter-button" type="submit">Cari</button></form><div class="admin-management-table-wrap"><table class="admin-management-table admin-users-table"><thead><tr><th>Pengguna</th><th>Peran</th><th>{{ $role === 'employee' ? 'Wajah' : ($role === 'admin' ? 'Cakupan' : 'Cakupan / wajah') }}</th><th>Status</th><th>Aksi</th></tr></thead><tbody>@forelse($users as $user)<tr><td><strong>{{ $user->name }}</strong><small>{{ $user->employee_id }}</small></td><td><span class="admin-user-role {{ $user->isAdmin() ? 'is-admin' : 'is-employee' }}">{{ $user->isAdmin() ? 'Admin' : 'Pegawai' }}</span></td><td>@if($user->isAdmin()){{ $user->hasGlobalAdminAccess() ? 'Semua data' : ($user->adminOffices->count() . ' kantor induk') }}@else<span class="admin-report-status {{ $user->faceProfile ? 'admin-report-status-ok' : 'admin-report-status-none' }}">{{ $user->faceProfile ? 'Wajah terdaftar' : 'Belum terdaftar' }}</span>@endif</td><td><span class="admin-report-status {{ $user->active ? 'admin-report-status-ok' : 'admin-report-status-none' }}">{{ $user->active ? 'Aktif' : 'Nonaktif' }}</span></td><td><div class="admin-management-actions"><form method="post" action="{{ route('admin.users.toggle', $user) }}">@csrf @method('PATCH')<button class="admin-icon-action" type="submit" title="{{ $user->active ? 'Nonaktifkan akun' : 'Aktifkan akun' }}" aria-label="{{ $user->active ? 'Nonaktifkan akun' : 'Aktifkan akun' }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v8M7.2 5.8a8 8 0 1 0 9.6 0"></path></svg></button></form><button class="admin-icon-action" type="button" data-open-user-edit data-user-name="{{ $user->name }}" data-user-employee-id="{{ $user->employee_id }}" data-user-role="{{ $user->isAdmin() ? 'admin' : 'pegawai' }}" data-user-scope="{{ $user->admin_scope ?: 'ALL' }}" data-user-office-ids='@json($user->adminOffices->pluck("id")->values())' data-update-url="{{ route('admin.users.update', $user) }}" title="Edit akun" aria-label="Edit akun {{ $user->name }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16-.7 4.7L8 20l11-11a2.8 2.8 0 0 0-4-4L4 16zM13.5 6.5l4 4"></path></svg></button><button class="admin-icon-action" type="button" data-open-user-pin data-user-role="{{ $user->isAdmin() ? 'admin' : 'pegawai' }}" data-password-url="{{ route('admin.users.password', $user) }}" title="Reset PIN" aria-label="Reset PIN {{ $user->name }}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3M8 15h.01M12 15h.01M16 15h.01"></path></svg></button><button class="admin-icon-action danger" type="button" data-open-user-delete data-delete-url="{{ route('admin.users.delete', $user) }}" data-user-name="{{ $user->name }}" data-user-role="{{ $user->isAdmin() ? 'admin' : 'pegawai' }}" title="Hapus akun" aria-label="Hapus akun {{ $user->name }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 7V4h4v3m-7 0 1 13h10L18 7M10 11v5M14 11v5"></path></svg></button></div></td></tr>@empty<tr><td colspan="5" class="admin-directory-empty">Belum ada pengguna pada filter ini.</td></tr>@endforelse</tbody></table></div>@if($users->hasPages())<div class="admin-management-pagination">{{ $users->links() }}</div>@endif</article>
        </div>
        <dialog class="admin-reset-dialog admin-user-dialog" id="admin-user-dialog" aria-labelledby="admin-user-dialog-title">
            <form class="admin-reset-form" method="post" action="{{ route('admin.users.store') }}" data-user-form data-store-url="{{ route('admin.users.store') }}">
                @csrf
                <div class="admin-reset-heading">
                    <div><span class="eyebrow">AKUN PENGGUNA</span><h2 id="admin-user-dialog-title">Tambah akun</h2></div>
                    <button class="admin-reset-close" type="button" data-close-user-dialog aria-label="Tutup">×</button>
                </div>
                <p class="admin-reset-description" data-user-dialog-description>Pilih jenis akun dan lengkapi data pengguna.</p>
                <label data-user-role-field>Jenis akun<select name="role" required data-user-role-input><option value="employee">Pegawai</option><option value="admin">Admin</option></select><small data-user-role-hint>Pegawai dapat mencatat kehadiran dan mengajukan izin melalui portal.</small></label>
                <div class="admin-user-scope-fields" data-user-scope-fields hidden>
                    <label>Cakupan data admin<select name="admin_scope" data-user-scope-input><option value="ALL">Semua data</option><option value="ASSIGNED">Kantor yang dipilih</option></select><small>Jika dibatasi, kantor kas di bawah cabang induk yang dipilih ikut terlihat.</small></label>
                    <fieldset class="admin-user-office-picker" data-user-offices-input>
                        <legend>Kantor/cabang yang dikelola</legend>
                        <input class="admin-user-office-search" type="search" placeholder="Cari kantor atau cabang..." aria-label="Cari kantor atau cabang" data-user-office-search>
                        <div class="admin-user-office-list">
                            @foreach($adminScopeOffices as $office)
                                <label data-user-office-option data-office-name="{{ mb_strtolower($office->display_name.' '.$office->office_type.' '.$office->branch_name) }}" data-office-code="{{ $office->office_code }}" data-office-parent-code="{{ $office->branch_code }}" data-office-type="{{ mb_strtolower((string) $office->office_type) }}"><input type="checkbox" name="admin_office_ids[]" value="{{ $office->id }}" data-user-office-input><span><strong>{{ $office->display_name }}</strong><small>{{ $office->office_type ?: 'Kantor' }}{{ $office->branch_name ? ' · '.$office->branch_name : '' }}</small></span></label>
                            @endforeach
                        </div>
                    </fieldset>
                </div>
                <div class="admin-user-profile-fields" data-user-profile-fields>
                    <label>Nama pengguna<input name="name" maxlength="255" placeholder="Nama lengkap" required data-user-name-input></label>
                    <label>ID pegawai<input name="employee_id" maxlength="80" placeholder="Contoh: ADMIN-002" required data-user-employee-input></label>
                </div>
                <div class="admin-user-pin-fields" data-user-pin-fields>
                    <label>PIN baru<input name="pin" type="password" minlength="4" maxlength="128" placeholder="Minimal 4 karakter" required></label>
                    <label>Ulangi PIN<input name="pin_confirmation" type="password" minlength="4" maxlength="128" placeholder="Ulangi PIN" required></label>
                </div>
                <div class="admin-reset-actions">
                    <button class="admin-reset-cancel" type="button" data-close-user-dialog>Batal</button>
                    <button class="admin-reset-submit" type="submit" data-user-submit>Tambah akun</button>
                </div>
            </form>
        </dialog>
        <dialog class="admin-reset-dialog admin-user-delete-dialog" id="admin-user-delete-dialog" aria-labelledby="admin-user-delete-title">
            <form class="admin-reset-form" method="post" action="" data-user-delete-form>
                @csrf
                @method('DELETE')
                <div class="admin-reset-heading">
                    <div><span class="eyebrow">HAPUS AKUN</span><h2 id="admin-user-delete-title">Hapus akun?</h2></div>
                    <button class="admin-reset-close" type="button" data-close-user-delete aria-label="Tutup">×</button>
                </div>
                <p class="admin-reset-description">Akun <strong data-user-delete-name>—</strong> tidak dapat digunakan lagi untuk masuk ke dashboard.</p>
                <div class="admin-reset-warning"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 2.8 20h18.4L12 3zM12 9v5M12 17h.01"></path></svg><span>Akun akan dihapus permanen. Jika memiliki data wajah, profil dan file referensinya juga akan ikut dihapus.</span></div>
                <div class="admin-reset-actions">
                    <button class="admin-reset-cancel" type="button" data-close-user-delete>Batal</button>
                    <button class="admin-reset-submit" type="submit">Hapus akun</button>
                </div>
            </form>
        </dialog>
        <script>
            (() => {
                const dialog = document.querySelector('#admin-user-dialog');
                const form = dialog?.querySelector('[data-user-form]');
                let methodInput = form?.querySelector('[data-user-method]');
                const title = dialog?.querySelector('#admin-user-dialog-title');
                const description = dialog?.querySelector('[data-user-dialog-description]');
                const roleField = dialog?.querySelector('[data-user-role-field]');
                const roleInput = dialog?.querySelector('[data-user-role-input]');
                const scopeWrapper = dialog?.querySelector('[data-user-scope-fields]');
                const scopeInput = dialog?.querySelector('[data-user-scope-input]');
                const officesWrapper = dialog?.querySelector('[data-user-offices-input]');
                const officeInputs = [...(dialog?.querySelectorAll('[data-user-office-input]') || [])];
                const officeOptions = [...(dialog?.querySelectorAll('[data-user-office-option]') || [])];
                const officeSearch = dialog?.querySelector('[data-user-office-search]');
                const syncSelectedOfficeStyles = () => officeOptions.forEach((option) => option.classList.toggle('is-selected', option.querySelector('input')?.checked));
                const syncBranchChildren = (input) => {
                    const option = input.closest('[data-user-office-option]');
                    if (option?.dataset.officeType !== 'kantor cabang') return;
                    const code = option.dataset.officeCode?.trim();
                    if (!/^\d{6}$/.test(code || '')) return;
                    officeOptions.forEach((child) => {
                        if (child.dataset.officeType === 'kantor kas' && child.dataset.officeParentCode === code) {
                            const childInput = child.querySelector('input');
                            childInput.checked = input.checked;
                        }
                    });
                };
                officeInputs.forEach((input) => input.addEventListener('change', () => {
                    syncBranchChildren(input);
                    syncSelectedOfficeStyles();
                }));
                officeSearch?.addEventListener('input', () => {
                    const search = officeSearch.value.trim().toLowerCase();
                    officeOptions.forEach((option) => { option.hidden = search !== '' && !option.dataset.officeName.includes(search); });
                });
                officeSearch?.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter') event.preventDefault();
                });
                const syncScopeFields = (visible) => {
                    const assigned = visible && scopeInput.value === 'ASSIGNED';
                    scopeWrapper.hidden = !visible;
                    scopeInput.disabled = !visible;
                    officeInputs.forEach((input) => {
                        input.disabled = !assigned;
                        input.required = false;
                    });
                    officesWrapper.setAttribute('aria-disabled', assigned ? 'false' : 'true');
                    scopeWrapper.setAttribute('aria-hidden', visible ? 'false' : 'true');
                };
                const syncCreateRole = () => {
                    const isAdmin = roleInput.value === 'admin';
                    title.textContent = isAdmin ? 'Tambah akun admin' : 'Tambah akun pegawai';
                    description.textContent = isAdmin ? 'Buat akun admin untuk mengelola Ruang Hadir.' : 'Buat akun pegawai untuk menggunakan portal kehadiran.';
                    dialog.querySelector('[data-user-role-hint]').textContent = isAdmin ? 'Admin dapat mengelola pegawai, persetujuan, laporan, dan pengaturan aplikasi.' : 'Pegawai dapat mencatat kehadiran dan mengajukan izin melalui portal.';
                    dialog.querySelector('[data-user-employee-input]').placeholder = isAdmin ? 'Contoh: ADMIN-002' : 'Contoh: 131-068';
                    syncScopeFields(isAdmin);
                };
                roleInput?.addEventListener('change', syncCreateRole);
                scopeInput?.addEventListener('change', () => syncScopeFields(roleInput.value === 'admin'));
                const profileFields = [...(dialog?.querySelectorAll('[data-user-profile-fields] input') || [])];
                const pinFields = [...(dialog?.querySelectorAll('[data-user-pin-fields] input') || [])];
                const submit = dialog?.querySelector('[data-user-submit]');
                const deleteDialog = document.querySelector('#admin-user-delete-dialog');
                const deleteForm = deleteDialog?.querySelector('[data-user-delete-form]');
                const deleteName = deleteDialog?.querySelector('[data-user-delete-name]');
                const deleteTitle = deleteDialog?.querySelector('#admin-user-delete-title');

                const setFields = (fields, visible) => {
                    const wrapper = fields[0]?.closest('[data-user-profile-fields], [data-user-pin-fields]');
                    if (wrapper) {
                        wrapper.hidden = !visible;
                        wrapper.setAttribute('aria-hidden', visible ? 'false' : 'true');
                    }
                    fields.forEach((field) => {
                        field.disabled = !visible;
                        field.tabIndex = visible ? 0 : -1;
                        if (visible) field.removeAttribute('readonly');
                    });
                };
                const openUserDialog = (mode, trigger) => {
                    if (!dialog || !form) return;
                    form.reset();
                    officeOptions.forEach((option) => { option.hidden = false; });
                    syncSelectedOfficeStyles();
                    roleField.hidden = mode !== 'create';
                    roleInput.disabled = mode !== 'create';
                    form.action = mode === 'create' ? form.dataset.storeUrl : (trigger?.dataset.updateUrl || trigger?.dataset.passwordUrl || form.dataset.storeUrl);
                    if (mode === 'edit') {
                        if (!methodInput) {
                            methodInput = document.createElement('input');
                            methodInput.type = 'hidden';
                            methodInput.name = '_method';
                            methodInput.dataset.userMethod = '';
                            form.append(methodInput);
                        }
                        methodInput.value = 'PATCH';
                    } else {
                        methodInput?.remove();
                        methodInput = null;
                    }
                    setFields(profileFields, mode !== 'pin');
                    setFields(pinFields, mode !== 'edit');
                    const roleLabel = trigger?.dataset.userRole === 'pegawai' ? 'pegawai' : 'admin';
                    roleInput.value = roleLabel === 'pegawai' ? 'employee' : 'admin';
                    if (mode === 'edit') {
                        title.textContent = `Edit akun ${roleLabel}`;
                        description.textContent = `Perbarui nama atau ID pegawai akun ${roleLabel}.`;
                        submit.textContent = 'Simpan perubahan';
                        dialog.querySelector('[data-user-name-input]').value = trigger.dataset.userName || '';
                        dialog.querySelector('[data-user-employee-input]').value = trigger.dataset.userEmployeeId || '';
                        scopeInput.value = trigger.dataset.userScope || 'ALL';
                        const selectedOfficeIds = JSON.parse(trigger.dataset.userOfficeIds || '[]').map(String);
                        officeInputs.forEach((input) => { input.checked = selectedOfficeIds.includes(input.value); });
                        officeInputs.filter((input) => input.checked).forEach(syncBranchChildren);
                        syncSelectedOfficeStyles();
                        syncScopeFields(roleLabel === 'admin');
                    } else if (mode === 'pin') {
                        title.textContent = `Reset PIN ${roleLabel}`;
                        description.textContent = `Buat PIN baru untuk akun ${roleLabel} yang dipilih.`;
                        submit.textContent = 'Simpan PIN baru';
                        syncScopeFields(false);
                    } else {
                        syncCreateRole();
                        submit.textContent = 'Tambah akun';
                    }
                    dialog.showModal();
                    requestAnimationFrame(() => {
                        const firstVisibleField = (mode === 'pin' ? pinFields : profileFields).find((field) => !field.disabled);
                        firstVisibleField?.focus();
                    });
                };

                document.querySelector('[data-open-user-create]')?.addEventListener('click', () => openUserDialog('create'));
                document.querySelectorAll('[data-open-user-edit]').forEach((button) => button.addEventListener('click', () => openUserDialog('edit', button)));
                document.querySelectorAll('[data-open-user-pin]').forEach((button) => button.addEventListener('click', () => openUserDialog('pin', button)));
                document.querySelectorAll('[data-close-user-dialog]').forEach((button) => button.addEventListener('click', () => dialog?.close()));
                document.querySelectorAll('[data-open-user-delete]').forEach((button) => button.addEventListener('click', () => {
                    if (!deleteDialog || !deleteForm) return;
                    deleteForm.action = button.dataset.deleteUrl;
                    deleteName.textContent = button.dataset.userName || 'akun ini';
                    deleteTitle.textContent = `Hapus akun ${button.dataset.userRole === 'pegawai' ? 'pegawai' : 'admin'}?`;
                    deleteDialog.showModal();
                }));
                document.querySelectorAll('[data-close-user-delete]').forEach((button) => button.addEventListener('click', () => deleteDialog?.close()));
            })();
        </script>
    @elseif($module === 'settings')
        @include('admin.settings')
    @elseif($module === 'schedules')
        <div class="admin-management-grid admin-schedule-grid schedule-workspace">
            <article class="admin-card admin-management-card">
                <div class="admin-card-heading">
                    <div><span class="eyebrow">JAM KERJA</span><h2>Jadwal mingguan</h2></div>
                </div>
                <p class="admin-card-description">Perubahan jam dan hari kerja tersimpan otomatis.</p>
                <div class="admin-schedule-list">
                    <div class="admin-schedule-head" aria-hidden="true"><span>Hari</span><span>Masuk</span><span>Pulang</span><span>Hari kerja</span></div>
                    @foreach($weekdays as $day)
                        @php $stored = $day['schedule']; $fallback = $day['fallback'] ?? []; @endphp
                        <form class="admin-schedule-row" method="post" action="{{ route('admin.schedules.store') }}">
                            @csrf
                            <input type="hidden" name="weekday" value="{{ $day['weekday'] }}">
                            <input type="hidden" name="label" value="{{ $day['label'] }}">
                            <strong>{{ $day['label'] }}</strong>
                            <label class="schedule-clock-field"><span>Masuk</span><input class="admin-time-input" type="text" inputmode="numeric" pattern="[0-9]{2}:[0-9]{2}" maxlength="5" name="clock_in" value="{{ $stored?->clock_in ? substr($stored->clock_in, 0, 5) : ($fallback['start'] ?? '') }}" placeholder="07:45" aria-label="Jam masuk {{ $day['label'] }}"></label>
                            <label class="schedule-clock-field"><span>Pulang</span><input class="admin-time-input" type="text" inputmode="numeric" pattern="[0-9]{2}:[0-9]{2}" maxlength="5" name="clock_out" value="{{ $stored?->clock_out ? substr($stored->clock_out, 0, 5) : ($fallback['end'] ?? '') }}" placeholder="16:00" aria-label="Jam pulang {{ $day['label'] }}"></label>
                            <label class="admin-mini-check"><input type="checkbox" name="active" value="1" @checked($stored ? $stored->active : !empty($fallback)) aria-label="Hari kerja {{ $day['label'] }}"> Kerja</label>
                            <span class="schedule-save-status" role="status" aria-live="polite"></span>
                            <button class="schedule-retry" type="button" hidden>Coba lagi</button>
                        </form>
                    @endforeach
                </div>
            </article>
            <article class="admin-card admin-management-card">
                <div class="admin-card-heading">
                    <div><span class="eyebrow">KALENDER</span><h2>Hari libur</h2></div>
                    <button class="admin-filter-button" type="button" data-holiday-open>Tambah libur</button>
                </div>
                <p class="admin-card-description">Tanggal libur menggantikan jadwal kerja mingguan.</p>
                <dialog class="admin-reset-dialog" id="schedule-holiday-dialog" aria-labelledby="schedule-holiday-title">
                <div class="admin-reset-form">
                <div class="admin-reset-heading"><h2 id="schedule-holiday-title">Tambah hari libur</h2><button class="admin-reset-close" type="button" data-holiday-close aria-label="Tutup">×</button></div>
                <form class="admin-management-form" method="post" action="{{ route('admin.holidays.store') }}">
                    @csrf
                    <label>Tanggal
                        <input type="hidden" name="holiday_date" value="">
                        <span class="ui-date-field">
                            <input class="ui-date-input admin-date-input" type="text" name="holiday_date_display" value="" data-date-display data-date-target="holiday_date" inputmode="numeric" maxlength="10" placeholder="dd/mm/yyyy" autocomplete="off" aria-label="Tanggal hari libur" required>
                            <button class="ui-date-picker-button" type="button" data-date-open aria-label="Buka kalender hari libur"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="5" width="16" height="15" rx="2"></rect><path d="M8 3v4M16 3v4M4 10h16"></path></svg></button>
                            <input class="ui-date-picker-native" type="date" value="" data-date-picker data-date-target="holiday_date" tabindex="-1" aria-hidden="true">
                        </span>
                    </label>
                    <label>Nama hari libur<input name="name" required placeholder="Cuti bersama"></label>
                    <div class="admin-reset-actions"><button class="admin-reset-cancel" type="button" data-holiday-close>Batal</button><button class="admin-filter-button" type="submit">Simpan hari libur</button></div>
                </form>
                </div>
                </dialog>
                <div class="admin-holiday-list">
                    @forelse($holidays as $holiday)
                        <div><span><b>{{ $holiday->holiday_date->format('d/m/Y') }}</b><small>{{ $holiday->name }}</small></span><form method="post" action="{{ route('admin.holidays.delete', $holiday) }}">@csrf @method('DELETE')<button class="admin-icon-action danger" type="submit" title="Hapus hari libur" aria-label="Hapus hari libur"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 11v6M14 11v6M9 7V4h6v3m-9 0 1 13h10l1-13"/></svg></button></form></div>
                    @empty
                        <div class="schedule-empty"><strong>Belum ada hari libur tambahan</strong><p>Tambahkan tanggal merah atau cuti bersama melalui tombol di atas.</p></div>
                    @endforelse
                </div>
                @if($holidays->hasPages())<div class="admin-management-pagination">{{ $holidays->links() }}</div>@endif
            </article>
        </div>
        <script>
        (() => {
            const dialog = document.querySelector('#schedule-holiday-dialog');
            document.querySelectorAll('.schedule-workspace .admin-schedule-row').forEach(form => {
                const status = form.querySelector('.schedule-save-status');
                const retry = form.querySelector('.schedule-retry');
                const active = form.elements.active;
                let savedActive = active.checked;
                let saving = false;
                let queued = false;
                const save = async () => {
                    if (saving) { queued = true; return; }
                    const times = [form.elements.clock_in, form.elements.clock_out];
                    if (times.some(input => input.value && !/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(input.value)) || (active.checked && times.some(input => !input.value))) {
                        status.textContent = 'Periksa jam: gunakan HH:MM.';
                        status.dataset.state = 'error';
                        active.checked = savedActive;
                        return;
                    }
                    saving = true;
                    const sentActive = active.checked;
                    status.textContent = 'Menyimpan…';
                    status.dataset.state = 'saving';
                    retry.hidden = true;
                    try {
                        const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' } });
                        const result = await response.json();
                        if (!response.ok) throw new Error(Object.values(result.errors || {}).flat()[0] || 'Gagal menyimpan.');
                        savedActive = sentActive;
                        status.textContent = 'Tersimpan';
                        status.dataset.state = 'saved';
                    } catch (error) {
                        if (!queued) active.checked = savedActive;
                        status.textContent = error.message === 'Failed to fetch' ? 'Koneksi terputus. Coba lagi.' : (error.message || 'Gagal menyimpan.');
                        status.dataset.state = 'error';
                        retry.hidden = false;
                    } finally {
                        saving = false;
                        if (queued) { queued = false; save(); }
                    }
                };
                form.addEventListener('change', save);
                form.addEventListener('submit', event => { event.preventDefault(); save(); });
                retry.addEventListener('click', save);
            });
            document.querySelector('[data-holiday-open]').addEventListener('click', () => dialog.showModal());
            dialog.querySelectorAll('[data-holiday-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
        })();
        </script>
    @elseif($module === 'leave-types')
        <article class="admin-card admin-management-card">
            <div class="admin-card-heading"><div><span class="eyebrow">MASTER CUTI</span><h2>Jenis pengajuan cuti</h2></div><button type="button" class="admin-filter-button" data-leave-create>Tambah jenis cuti</button></div>
            <p class="admin-card-description">Kelola pilihan cuti yang tersedia di dashboard pegawai.</p>
            <p class="muted" data-leave-status-message role="status" aria-live="polite"></p>
            <div class="admin-management-table-wrap"><table class="admin-management-table"><thead><tr><th>Jenis cuti</th><th>Jatah tahunan</th><th class="leave-actions-column">Status &amp; aksi</th></tr></thead><tbody>
            @forelse($leaveTypes as $leaveType)
                <tr><td><strong>{{ $leaveType->name }}</strong></td><td>{{ $leaveType->annual_days !== null ? $leaveType->annual_days . ' hari' : 'Sesuai kebijakan' }}</td>
                    <td><div class="leave-row-actions">
                        <label class="admin-mini-check"><input type="checkbox" data-leave-status data-url="{{ route('admin.leave-types.status', $leaveType) }}" @checked($leaveType->active) aria-label="Aktifkan {{ $leaveType->name }}"><span>{{ $leaveType->active ? 'Aktif' : 'Nonaktif' }}</span></label>
                        <button type="button" class="admin-icon-action" data-leave-edit data-url="{{ route('admin.leave-types.update', $leaveType) }}" data-name="{{ $leaveType->name }}" data-days="{{ $leaveType->annual_days }}" title="Edit jenis cuti" aria-label="Edit {{ $leaveType->name }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16-.5 4.5L8 20 20 8l-4-4L4 16Z"/><path d="m14 6 4 4"/></svg></button>
                        <button type="button" class="admin-icon-action danger" data-leave-delete data-url="{{ route('admin.leave-types.delete', $leaveType) }}" data-name="{{ $leaveType->name }}" title="Hapus jenis cuti" aria-label="Hapus {{ $leaveType->name }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M9 7V4h6v3M7 7l1 13h8l1-13M10 11v5m4-5v5"/></svg></button>
                    </div></td></tr>
            @empty<tr><td colspan="3" class="admin-directory-empty">Belum ada jenis cuti.</td></tr>@endforelse
            </tbody></table></div>
            @if($leaveTypes->hasPages())<div class="admin-management-pagination">{{ $leaveTypes->links() }}</div>@endif
        </article>
        <dialog class="admin-reset-dialog" id="leave-type-dialog" aria-labelledby="leave-dialog-title">
            <form class="admin-reset-form" method="post" action="{{ route('admin.leave-types.store') }}" data-leave-form>@csrf
                <input type="hidden" name="_method" value="POST">
                <div class="admin-reset-heading"><div><span class="eyebrow">JENIS CUTI</span><h2 id="leave-dialog-title">Tambah jenis cuti</h2></div><button type="button" class="admin-reset-close" data-leave-close aria-label="Tutup">×</button></div>
                <div class="admin-reset-fields">
                    <label>Nama jenis cuti<input name="name" value="{{ old('name') }}" maxlength="100" required placeholder="Contoh: Cuti melahirkan"></label>
                    <label>Jatah tahunan (opsional)<input name="annual_days" value="{{ old('annual_days') }}" type="number" min="0" max="366" placeholder="Sesuai kebijakan"></label>
                </div>
                <div class="admin-reset-actions"><button type="button" class="admin-reset-cancel" data-leave-close>Batal</button><button type="submit" class="admin-filter-button">Simpan jenis cuti</button></div>
            </form>
        </dialog>
        <dialog class="admin-reset-dialog" id="leave-delete-dialog" aria-labelledby="leave-delete-title">
            <form class="admin-reset-form" method="post">@csrf @method('DELETE')
                <div class="admin-reset-heading"><h2 id="leave-delete-title">Hapus jenis cuti?</h2></div><p data-leave-delete-copy></p>
                <p class="muted">Jenis cuti yang sudah digunakan hanya dapat dinonaktifkan untuk menjaga riwayat pengajuan.</p>
                <div class="admin-reset-actions"><button type="button" class="admin-reset-cancel" data-leave-delete-close>Batal</button><button type="submit" class="admin-reset-submit">Hapus jenis cuti</button></div>
            </form>
        </dialog>
        <script>
        (() => {
            const dialog = document.querySelector('#leave-type-dialog');
            const form = dialog.querySelector('form');
            const deleteDialog = document.querySelector('#leave-delete-dialog');
            const message = document.querySelector('[data-leave-status-message]');
            const open = (button) => {
                form.reset();
                form.action = button?.dataset.url || @json(route('admin.leave-types.store'));
                form.elements._method.value = button ? 'PUT' : 'POST';
                form.elements.name.value = button?.dataset.name || '';
                form.elements.annual_days.value = button?.dataset.days || '';
                document.querySelector('#leave-dialog-title').textContent = button ? 'Edit jenis cuti' : 'Tambah jenis cuti';
                dialog.showModal();
            };
            document.querySelector('[data-leave-create]').addEventListener('click', () => open());
            document.querySelectorAll('[data-leave-edit]').forEach(button => button.addEventListener('click', () => open(button)));
            dialog.querySelectorAll('[data-leave-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
            document.querySelectorAll('[data-leave-delete]').forEach(button => button.addEventListener('click', () => {
                deleteDialog.querySelector('form').action = button.dataset.url;
                deleteDialog.querySelector('[data-leave-delete-copy]').textContent = 'Hapus jenis cuti “' + button.dataset.name + '”?';
                deleteDialog.showModal();
            }));
            deleteDialog.querySelector('[data-leave-delete-close]').addEventListener('click', () => deleteDialog.close());
            document.querySelectorAll('[data-leave-status]').forEach(input => input.addEventListener('change', async () => {
                const next = input.checked;
                input.disabled = true;
                message.textContent = 'Menyimpan status…';
                try {
                    const response = await fetch(input.dataset.url, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': form.querySelector('[name="_token"]').value },
                        body: JSON.stringify({ active: next })
                    });
                    if (!response.ok) throw new Error();
                    const result = await response.json();
                    input.checked = result.active;
                    input.nextElementSibling.textContent = result.active ? 'Aktif' : 'Nonaktif';
                    message.textContent = result.message;
                } catch {
                    input.checked = !next;
                    message.textContent = 'Status gagal disimpan. Silakan coba lagi.';
                } finally { input.disabled = false; }
            }));
        })();
        </script>
    @elseif($module === 'documents')
        <div class="admin-management-grid"><article class="admin-card admin-management-card"><div class="admin-card-heading"><div><span class="eyebrow">BERKAS INTERNAL</span><h2>Unggah dokumen</h2></div></div><p class="admin-card-description">Dokumen disimpan privat dan hanya dapat diunduh melalui aplikasi.</p><form class="admin-management-form" method="post" action="{{ route('admin.documents.store') }}" enctype="multipart/form-data" novalidate data-document-upload>@csrf<label>Judul dokumen<input name="title" required placeholder="Panduan absensi"></label><label>Kantor <select name="office_id"><option value="">Semua kantor</option>@foreach($offices as $office)<option value="{{ $office->id }}">{{ $office->display_name }}</option>@endforeach</select></label><div class="admin-upload-field"><span>Berkas</span>
            <label class="admin-upload-zone" data-upload-zone><input type="file" name="file" required data-upload-input aria-label="Pilih berkas dokumen"><span class="admin-upload-plus" aria-hidden="true">+</span><strong>Tarik berkas ke sini atau klik untuk memilih</strong><small>Ukuran maksimal 10 MB</small></label>
            <div class="admin-upload-selection" data-upload-selection hidden><span class="admin-upload-file-icon" aria-hidden="true">▤</span><span class="admin-upload-file-copy"><strong data-upload-name></strong><small data-upload-size></small></span><button type="button" data-upload-remove aria-label="Hapus berkas yang dipilih">×</button></div>
            <small class="admin-field-error" data-upload-error aria-live="polite"></small></div><button class="admin-filter-button" type="submit">Unggah dokumen</button></form></article><article class="admin-card admin-management-card"><div class="admin-card-heading"><div><span class="eyebrow">INFORMASI PEGAWAI</span><h2>Buat pengumuman</h2></div></div><form class="admin-management-form" method="post" action="{{ route('admin.announcements.store') }}">@csrf<label>Judul<input name="title" required placeholder="Informasi terbaru"></label><label>Kantor <select name="office_id"><option value="">Semua kantor</option>@foreach($offices as $office)<option value="{{ $office->id }}">{{ $office->display_name }}</option>@endforeach</select></label><label>Isi pengumuman<textarea name="body" rows="5" required></textarea></label><button class="admin-filter-button" type="submit">Terbitkan</button></form></article></div><article class="admin-card admin-management-card"><div class="admin-card-heading"><div><span class="eyebrow">ARSIP</span><h2>Dokumen terbaru</h2></div></div><div class="admin-management-table-wrap"><table class="admin-management-table"><thead><tr><th>Dokumen</th><th>Cakupan</th><th>Ukuran</th><th>Aksi</th></tr></thead><tbody>@forelse($documents as $document)<tr><td><strong>{{ $document->title }}</strong><small>{{ $document->original_name }}</small></td><td>{{ $document->office?->display_name ?: 'Semua kantor' }}</td><td>{{ $document->file_size ? number_format($document->file_size / 1048576, 2, ',', '.') . ' MB' : '—' }}</td><td><a class="admin-text-button" href="{{ route('admin.documents.download', $document) }}">Unduh</a></td></tr>@empty<tr><td colspan="4" class="admin-directory-empty">Belum ada dokumen.</td></tr>@endforelse</tbody></table></div>@if($documents->hasPages())<div class="admin-management-pagination">{{ $documents->links() }}</div>@endif<h3 class="admin-management-subheading">Pengumuman aktif</h3>@forelse($announcements as $announcement)<div class="admin-announcement-row"><div class="admin-announcement-top"><div><strong>{{ $announcement->title }}</strong><small>{{ $announcement->office?->display_name ?: 'Semua kantor' }} · {{ $announcement->published_at?->format('d/m/Y H.i') }}</small></div><form method="post" action="{{ route('admin.announcements.delete', $announcement) }}">@csrf @method('DELETE')<button class="admin-icon-action danger" type="submit" title="Hapus pengumuman" aria-label="Hapus pengumuman {{ $announcement->title }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 7V4h4v3m-7 0 1 13h10L18 7M10 11v5M14 11v5"/></svg></button></form></div><p>{{ $announcement->body }}</p><details class="admin-announcement-edit"><summary>Edit pengumuman</summary><form class="admin-management-form" method="post" action="{{ route('admin.announcements.update', $announcement) }}">@csrf @method('PATCH')<label>Judul<input name="title" value="{{ $announcement->title }}" maxlength="255" required></label><label>Kantor<select name="office_id"><option value="">Semua kantor</option>@foreach($offices as $office)<option value="{{ $office->id }}" @selected((string) $announcement->office_id === (string) $office->id)>{{ $office->display_name }}</option>@endforeach</select></label><label>Isi pengumuman<textarea name="body" rows="6" maxlength="10000" required>{{ $announcement->body }}</textarea></label><button class="admin-filter-button" type="submit">Simpan perubahan</button></form></details></div>@empty<p class="muted">Belum ada pengumuman.</p>@endforelse</article>
    @elseif(in_array($module, ['claims', 'overtime'], true))
        <article class="admin-card admin-management-card"><div class="admin-card-heading"><div><span class="eyebrow">{{ $module === 'claims' ? 'REIMBURSEMENT' : 'JAM TAMBAHAN' }}</span><h2>{{ $copy[0] }}</h2></div><span>{{ number_format($specialRequests->total(), 0, ',', '.') }} pengajuan</span></div><p class="admin-card-description">{{ $copy[1] }}</p><form class="admin-management-toolbar" method="get"><select name="status"><option value="">Semua status</option><option value="PENDING" @selected($status === 'PENDING')>Menunggu</option><option value="APPROVED" @selected($status === 'APPROVED')>Disetujui</option><option value="REJECTED" @selected($status === 'REJECTED')>Ditolak</option></select><button class="admin-filter-button" type="submit">Terapkan</button></form><div class="admin-management-table-wrap"><table class="admin-management-table"><thead><tr><th>Pegawai</th><th>Tanggal</th><th>Detail</th><th>Bukti</th><th>Status</th><th>Aksi</th></tr></thead><tbody>@forelse($specialRequests as $item)<tr><td><strong>{{ $item->employee_name }}</strong><small>{{ $item->employee_id }}</small></td><td>{{ $item->attendance_date?->format('d/m/Y') }}</td><td>{{ $item->reason ?: '—' }}</td><td>@if($item->attachment_path)<a class="admin-text-button" href="{{ route('admin.requests.attachment', $item) }}">Lihat lampiran</a>@else<span class="muted">—</span>@endif</td><td><span class="admin-report-status {{ $item->status === 'APPROVED' ? 'admin-report-status-ok' : ($item->status === 'REJECTED' ? 'admin-report-status-none' : 'admin-report-status-info') }}">{{ $statusLabel($item->status) }}</span></td><td>@if($item->status === 'PENDING')<div class="admin-management-actions"><form method="post" action="{{ route('admin.requests.approve', $item) }}">@csrf<button class="admin-text-button" type="submit">Setujui</button></form><form method="post" action="{{ route('admin.requests.reject', $item) }}">@csrf<textarea name="admin_note" required placeholder="Alasan penolakan"></textarea><button class="admin-text-button danger" type="submit">Tolak</button></form></div>@else<span class="muted">{{ $item->admin_note ?: 'Sudah diproses' }}</span>@endif</td></tr>@empty<tr><td colspan="6" class="admin-directory-empty">Belum ada pengajuan {{ strtolower($copy[0]) }}.</td></tr>@endforelse</tbody></table></div>@if($specialRequests->hasPages())<div class="admin-management-pagination">{{ $specialRequests->links() }}</div>@endif</article>
    @endif
</section>
@endsection

@section('page-scripts')
<script>
(() => {
    const setError = (field, message) => {
        const container = field.closest('.admin-form-field, .admin-upload-field, label');
        let error = container?.querySelector('.admin-field-error');
        if (!error && container) {
            error = document.createElement('small');
            error.className = 'admin-field-error';
            error.setAttribute('aria-live', 'polite');
            container.append(error);
        }
        if (error) error.textContent = message;
        field.setAttribute('aria-invalid', message ? 'true' : 'false');
    };
    document.querySelectorAll('[data-inline-validation], [data-document-upload]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            let firstInvalid = null;
            form.querySelectorAll('input, textarea, select').forEach((field) => {
                if (field.type === 'hidden') return;
                let message = '';
                if (field.required && (field.type === 'file' ? !field.files.length : !field.value.trim())) message = 'Kolom ini wajib diisi.';
                else if (field.name === 'code' && !/^[A-Za-z0-9_-]+$/.test(field.value)) message = 'Gunakan huruf, angka, garis bawah, atau tanda hubung.';
                else if (field.name === 'annual_days' && field.value && (!Number.isInteger(Number(field.value)) || Number(field.value) < 0)) message = 'Masukkan jumlah hari yang valid.';
                else if (field.type === 'file' && field.files[0]?.size > 10 * 1024 * 1024) message = 'Ukuran berkas maksimal 10 MB.';
                setError(field, message);
                if (message && !firstInvalid) firstInvalid = field;
            });
            if (firstInvalid) { event.preventDefault(); firstInvalid.focus(); }
        }, true);
        form.querySelectorAll('input, textarea, select').forEach((field) => {
            field.addEventListener('input', () => setError(field, ''));
            field.addEventListener('change', () => setError(field, ''));
        });
    });
    const uploadForm = document.querySelector('[data-document-upload]');
    if (!uploadForm) return;
    const input = uploadForm.querySelector('[data-upload-input]');
    const zone = uploadForm.querySelector('[data-upload-zone]');
    const selected = uploadForm.querySelector('[data-upload-selection]');
    const update = () => {
        const file = input.files[0];
        selected.hidden = !file;
        if (!file) return;
        selected.querySelector('[data-upload-name]').textContent = file.name;
        selected.querySelector('[data-upload-size]').textContent = `${(file.size / 1048576).toFixed(2)} MB`;
        setError(input, file.size > 10 * 1024 * 1024 ? 'Ukuran berkas maksimal 10 MB.' : '');
    };
    input.addEventListener('change', update);
    ['dragenter', 'dragover'].forEach((name) => zone.addEventListener(name, (event) => {
        event.preventDefault();
        zone.classList.add('is-dragging');
    }));
    ['dragleave', 'drop'].forEach((name) => zone.addEventListener(name, (event) => {
        event.preventDefault();
        zone.classList.remove('is-dragging');
    }));
    zone.addEventListener('drop', (event) => {
        if (!event.dataTransfer?.files.length) return;
        input.files = event.dataTransfer.files;
        update();
    });
    uploadForm.querySelector('[data-upload-remove]').addEventListener('click', () => {
        input.value = '';
        update();
        setError(input, '');
    });
})();
</script>
@endsection
