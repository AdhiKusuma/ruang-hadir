@extends('layouts.app', ['title' => ($module === 'audit-logs' ? 'Audit Logs' : ucfirst(str_replace('-', ' ', $module))) . ' · Ruang Hadir'])

@section('content')
@php
    $copy = [
        'audit-logs' => ['Audit Logs', 'Telusuri aktivitas dan perubahan yang dilakukan dari dashboard admin.'],
        'users' => ['Manajemen Pengguna', 'Kelola akun admin dan pegawai yang dapat mengakses aplikasi.'],
        'settings' => ['Pengaturan', 'Kelola radius, jam kerja default, dan ambang verifikasi wajah.'],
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

    @if(session('success'))
        <div class="admin-management-notice admin-management-notice-success">✓ {{ session('success') }}</div>
    @endif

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
            <article class="admin-card admin-management-card admin-users-card"><div class="admin-card-heading"><div><span class="eyebrow">DAFTAR AKUN</span><h2>Pengguna dashboard</h2></div><button class="admin-filter-button admin-users-add-button" type="button" data-open-user-create><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg><span>Tambah akun admin</span></button></div><p class="admin-card-description">Kelola akun admin dan pegawai, lihat status akses, serta atur PIN dari satu daftar.</p><div class="admin-user-filters" role="group" aria-label="Filter jenis akun"><a class="{{ $role === 'all' ? 'is-active' : '' }}" href="{{ route('admin.users', ['role' => 'all', 'search' => $search ?: null]) }}">Semua</a><a class="{{ $role === 'admin' ? 'is-active' : '' }}" href="{{ route('admin.users', ['role' => 'admin', 'search' => $search ?: null]) }}">Admin</a><a class="{{ $role === 'employee' ? 'is-active' : '' }}" href="{{ route('admin.users', ['role' => 'employee', 'search' => $search ?: null]) }}">Pegawai</a></div><form class="admin-management-toolbar" method="get"><input type="hidden" name="role" value="{{ $role }}"><input type="search" name="search" value="{{ $search }}" placeholder="Cari nama atau ID pegawai..." aria-label="Cari pengguna"><button class="admin-filter-button" type="submit">Cari</button></form><div class="admin-management-table-wrap"><table class="admin-management-table admin-users-table"><thead><tr><th>Pengguna</th><th>Peran</th><th>Status</th><th>Aksi</th></tr></thead><tbody>@forelse($users as $user)<tr><td><strong>{{ $user->name }}</strong><small>{{ $user->employee_id }}</small></td><td><span class="admin-user-role {{ $user->isAdmin() ? 'is-admin' : 'is-employee' }}">{{ $user->isAdmin() ? 'Admin' : 'Pegawai' }}</span></td><td><span class="admin-report-status {{ $user->active ? 'admin-report-status-ok' : 'admin-report-status-none' }}">{{ $user->active ? 'Aktif' : 'Nonaktif' }}</span></td><td><div class="admin-management-actions"><form method="post" action="{{ route('admin.users.toggle', $user) }}">@csrf @method('PATCH')<button class="admin-icon-action" type="submit" title="{{ $user->active ? 'Nonaktifkan akun' : 'Aktifkan akun' }}" aria-label="{{ $user->active ? 'Nonaktifkan akun' : 'Aktifkan akun' }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v8M7.2 5.8a8 8 0 1 0 9.6 0"></path></svg></button></form>@if($user->isAdmin())<button class="admin-icon-action" type="button" data-open-user-edit data-user-name="{{ $user->name }}" data-user-employee-id="{{ $user->employee_id }}" data-update-url="{{ route('admin.users.update', $user) }}" title="Edit akun" aria-label="Edit akun {{ $user->name }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16-.7 4.7L8 20l11-11a2.8 2.8 0 0 0-4-4L4 16zM13.5 6.5l4 4"></path></svg></button>@endif<button class="admin-icon-action" type="button" data-open-user-pin data-password-url="{{ route('admin.users.password', $user) }}" title="Reset PIN" aria-label="Reset PIN {{ $user->name }}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3M8 15h.01M12 15h.01M16 15h.01"></path></svg></button>@if($user->isAdmin())<button class="admin-icon-action danger" type="button" data-open-user-delete data-delete-url="{{ route('admin.users.delete', $user) }}" data-user-name="{{ $user->name }}" title="Hapus akun" aria-label="Hapus akun {{ $user->name }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 7V4h4v3m-7 0 1 13h10L18 7M10 11v5M14 11v5"></path></svg></button>@endif</div></td></tr>@empty<tr><td colspan="4" class="admin-directory-empty">Belum ada pengguna pada filter ini.</td></tr>@endforelse</tbody></table></div>@if($users->hasPages())<div class="admin-management-pagination">{{ $users->links() }}</div>@endif</article>
        </div>
        <dialog class="admin-reset-dialog admin-user-dialog" id="admin-user-dialog" aria-labelledby="admin-user-dialog-title">
            <form class="admin-reset-form" method="post" action="{{ route('admin.users.store') }}" data-user-form data-store-url="{{ route('admin.users.store') }}">
                @csrf
                <div class="admin-reset-heading">
                    <div><span class="eyebrow">AKUN ADMIN</span><h2 id="admin-user-dialog-title">Tambah akun admin</h2></div>
                    <button class="admin-reset-close" type="button" data-close-user-dialog aria-label="Tutup">×</button>
                </div>
                <p class="admin-reset-description" data-user-dialog-description>Buat akun admin baru untuk mengakses dashboard Ruang Hadir.</p>
                <div class="admin-user-profile-fields" data-user-profile-fields>
                    <label>Nama admin<input name="name" maxlength="255" placeholder="Nama lengkap" required data-user-name-input></label>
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
                    <div><span class="eyebrow">HAPUS AKUN</span><h2 id="admin-user-delete-title">Hapus akun admin?</h2></div>
                    <button class="admin-reset-close" type="button" data-close-user-delete aria-label="Tutup">×</button>
                </div>
                <p class="admin-reset-description">Akun <strong data-user-delete-name>—</strong> tidak dapat digunakan lagi untuk masuk ke dashboard.</p>
                <div class="admin-reset-warning"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 2.8 20h18.4L12 3zM12 9v5M12 17h.01"></path></svg><span>Pastikan akun ini memang sudah tidak diperlukan sebelum melanjutkan.</span></div>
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
                const profileFields = [...(dialog?.querySelectorAll('[data-user-profile-fields] input') || [])];
                const pinFields = [...(dialog?.querySelectorAll('[data-user-pin-fields] input') || [])];
                const submit = dialog?.querySelector('[data-user-submit]');
                const deleteDialog = document.querySelector('#admin-user-delete-dialog');
                const deleteForm = deleteDialog?.querySelector('[data-user-delete-form]');
                const deleteName = deleteDialog?.querySelector('[data-user-delete-name]');

                const setFields = (fields, visible) => {
                    const wrapper = fields[0]?.closest('[data-user-profile-fields], [data-user-pin-fields]');
                    if (wrapper) wrapper.hidden = !visible;
                    fields.forEach((field) => { field.disabled = !visible; });
                };
                const openUserDialog = (mode, trigger) => {
                    if (!dialog || !form) return;
                    form.reset();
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
                    if (mode === 'edit') {
                        title.textContent = 'Edit akun admin';
                        description.textContent = 'Perbarui nama atau ID pegawai akun admin.';
                        submit.textContent = 'Simpan perubahan';
                        dialog.querySelector('[data-user-name-input]').value = trigger.dataset.userName || '';
                        dialog.querySelector('[data-user-employee-input]').value = trigger.dataset.userEmployeeId || '';
                    } else if (mode === 'pin') {
                        title.textContent = 'Reset PIN admin';
                        description.textContent = 'Buat PIN baru untuk akun admin yang dipilih.';
                        submit.textContent = 'Simpan PIN baru';
                    } else {
                        title.textContent = 'Tambah akun admin';
                        description.textContent = 'Buat akun admin baru untuk mengakses dashboard Ruang Hadir.';
                        submit.textContent = 'Tambah akun';
                    }
                    dialog.showModal();
                };

                document.querySelector('[data-open-user-create]')?.addEventListener('click', () => openUserDialog('create'));
                document.querySelectorAll('[data-open-user-edit]').forEach((button) => button.addEventListener('click', () => openUserDialog('edit', button)));
                document.querySelectorAll('[data-open-user-pin]').forEach((button) => button.addEventListener('click', () => openUserDialog('pin', button)));
                document.querySelectorAll('[data-close-user-dialog]').forEach((button) => button.addEventListener('click', () => dialog?.close()));
                document.querySelectorAll('[data-open-user-delete]').forEach((button) => button.addEventListener('click', () => {
                    if (!deleteDialog || !deleteForm) return;
                    deleteForm.action = button.dataset.deleteUrl;
                    deleteName.textContent = button.dataset.userName || 'akun ini';
                    deleteDialog.showModal();
                }));
                document.querySelectorAll('[data-close-user-delete]').forEach((button) => button.addEventListener('click', () => deleteDialog?.close()));
            })();
        </script>
    @elseif($module === 'settings')
        @include('admin.settings')
    @elseif($module === 'schedules')
        <div class="admin-management-grid admin-schedule-grid">
            <article class="admin-card admin-management-card">
                <div class="admin-card-heading">
                    <div><span class="eyebrow">JAM KERJA</span><h2>Jadwal mingguan</h2></div>
                </div>
                <p class="admin-card-description">Jadwal ini dipakai untuk menentukan keterlambatan dan jam koreksi.</p>
                <div class="admin-schedule-list">
                    <div class="admin-schedule-head" aria-hidden="true"><span>Hari</span><span>Masuk</span><span></span><span>Pulang</span><span>Status</span><span>Aksi</span></div>
                    @foreach($weekdays as $day)
                        @php $stored = $day['schedule']; $fallback = $day['fallback'] ?? []; @endphp
                        <form class="admin-schedule-row" method="post" action="{{ route('admin.schedules.store') }}">
                            @csrf
                            <input type="hidden" name="weekday" value="{{ $day['weekday'] }}">
                            <input type="hidden" name="label" value="{{ $day['label'] }}">
                            <strong>{{ $day['label'] }}</strong>
                            <input class="admin-time-input admin-schedule-clock-in" type="text" inputmode="numeric" pattern="[0-9]{2}:[0-9]{2}" maxlength="5" name="clock_in" value="{{ $stored?->clock_in ? substr($stored->clock_in, 0, 5) : ($fallback['start'] ?? '') }}" placeholder="07:45" aria-label="Jam masuk {{ $day['label'] }}">
                            <span class="admin-schedule-separator">–</span>
                            <input class="admin-time-input admin-schedule-clock-out" type="text" inputmode="numeric" pattern="[0-9]{2}:[0-9]{2}" maxlength="5" name="clock_out" value="{{ $stored?->clock_out ? substr($stored->clock_out, 0, 5) : ($fallback['end'] ?? '') }}" placeholder="16:00" aria-label="Jam pulang {{ $day['label'] }}">
                            <label class="admin-mini-check"><input type="checkbox" name="active" value="1" @checked($stored ? $stored->active : !empty($fallback))> Aktif</label>
                            <button class="admin-icon-action" type="submit" title="Simpan jadwal {{ $day['label'] }}" aria-label="Simpan jadwal {{ $day['label'] }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg></button>
                        </form>
                    @endforeach
                </div>
            </article>
            <article class="admin-card admin-management-card">
                <div class="admin-card-heading">
                    <div><span class="eyebrow">KALENDER</span><h2>Hari libur</h2></div>
                </div>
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
                    <button class="admin-filter-button" type="submit">Tambah hari libur</button>
                </form>
                <div class="admin-holiday-list">
                    @forelse($holidays as $holiday)
                        <div><span><b>{{ $holiday->holiday_date->format('d/m/Y') }}</b><small>{{ $holiday->name }}</small></span><form method="post" action="{{ route('admin.holidays.delete', $holiday) }}">@csrf @method('DELETE')<button class="admin-icon-action danger" type="submit" title="Hapus hari libur" aria-label="Hapus hari libur"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 11v6M14 11v6M9 7V4h6v3m-9 0 1 13h10l1-13"/></svg></button></form></div>
                    @empty
                        <p class="muted">Belum ada hari libur tambahan.</p>
                    @endforelse
                </div>
                @if($holidays->hasPages())<div class="admin-management-pagination">{{ $holidays->links() }}</div>@endif
            </article>
        </div>
    @elseif($module === 'leave-types')
        <article class="admin-card admin-management-card"><div class="admin-card-heading"><div><span class="eyebrow">MASTER CUTI</span><h2>Jenis pengajuan cuti</h2></div></div><p class="admin-card-description">Kode dipakai sistem saat menyimpan pengajuan, sedangkan nama dipakai di layar pegawai.</p><form class="admin-management-inline-form admin-leave-create-form" method="post" action="{{ route('admin.leave-types.store') }}" novalidate data-inline-validation>@csrf
            <div class="admin-form-field"><input name="code" placeholder="Kode, mis. CUTI" aria-label="Kode jenis cuti" required pattern="[A-Za-z0-9_-]+"><small class="admin-field-error" aria-live="polite"></small></div>
            <div class="admin-form-field"><input name="name" placeholder="Nama jenis cuti" aria-label="Nama jenis cuti" required><small class="admin-field-error" aria-live="polite"></small></div>
            <div class="admin-form-field"><input name="annual_days" type="number" min="0" placeholder="Jatah hari (opsional)" aria-label="Jatah tahunan"><small class="admin-field-error" aria-live="polite"></small></div>
            <button class="admin-filter-button" type="submit">Tambah jenis</button>
        </form><div class="admin-management-table-wrap"><table class="admin-management-table"><thead><tr><th>Kode</th><th>Jenis cuti</th><th>Jatah tahunan</th><th>Status &amp; aksi</th></tr></thead><tbody>@forelse($leaveTypes as $leaveType)<tr><td><code>{{ $leaveType->code }}</code></td><td><strong>{{ $leaveType->name }}</strong></td><td>{{ $leaveType->annual_days !== null ? $leaveType->annual_days . ' hari' : 'Sesuai kebijakan' }}</td><td><form class="admin-management-inline-form compact" method="post" action="{{ route('admin.leave-types.update', $leaveType) }}">@csrf @method('PUT')<input type="hidden" name="code" value="{{ $leaveType->code }}"><input type="hidden" name="name" value="{{ $leaveType->name }}"><input type="hidden" name="annual_days" value="{{ $leaveType->annual_days }}"><label class="admin-mini-check"><input type="checkbox" name="active" value="1" @checked($leaveType->active)> Aktif</label><button class="admin-icon-action" type="submit" title="Simpan status {{ $leaveType->name }}" aria-label="Simpan status {{ $leaveType->name }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg></button></form></td></tr>@empty<tr><td colspan="4" class="admin-directory-empty">Belum ada jenis cuti.</td></tr>@endforelse</tbody></table></div>@if($leaveTypes->hasPages())<div class="admin-management-pagination">{{ $leaveTypes->links() }}</div>@endif</article>
    @elseif($module === 'documents')
        <div class="admin-management-grid"><article class="admin-card admin-management-card"><div class="admin-card-heading"><div><span class="eyebrow">BERKAS INTERNAL</span><h2>Unggah dokumen</h2></div></div><p class="admin-card-description">Dokumen disimpan privat dan hanya dapat diunduh melalui aplikasi.</p><form class="admin-management-form" method="post" action="{{ route('admin.documents.store') }}" enctype="multipart/form-data" novalidate data-document-upload>@csrf<label>Judul dokumen<input name="title" required placeholder="Panduan absensi"></label><label>Kantor <select name="office_id"><option value="">Semua kantor</option>@foreach($offices as $office)<option value="{{ $office->id }}">{{ $office->office_name }}</option>@endforeach</select></label><div class="admin-upload-field"><span>Berkas</span>
            <label class="admin-upload-zone" data-upload-zone><input type="file" name="file" required data-upload-input aria-label="Pilih berkas dokumen"><span class="admin-upload-plus" aria-hidden="true">+</span><strong>Tarik berkas ke sini atau klik untuk memilih</strong><small>Ukuran maksimal 10 MB</small></label>
            <div class="admin-upload-selection" data-upload-selection hidden><span class="admin-upload-file-icon" aria-hidden="true">▤</span><span class="admin-upload-file-copy"><strong data-upload-name></strong><small data-upload-size></small></span><button type="button" data-upload-remove aria-label="Hapus berkas yang dipilih">×</button></div>
            <small class="admin-field-error" data-upload-error aria-live="polite"></small></div><button class="admin-filter-button" type="submit">Unggah dokumen</button></form></article><article class="admin-card admin-management-card"><div class="admin-card-heading"><div><span class="eyebrow">INFORMASI PEGAWAI</span><h2>Buat pengumuman</h2></div></div><form class="admin-management-form" method="post" action="{{ route('admin.announcements.store') }}">@csrf<label>Judul<input name="title" required placeholder="Informasi terbaru"></label><label>Kantor <select name="office_id"><option value="">Semua kantor</option>@foreach($offices as $office)<option value="{{ $office->id }}">{{ $office->office_name }}</option>@endforeach</select></label><label>Isi pengumuman<textarea name="body" rows="5" required></textarea></label><button class="admin-filter-button" type="submit">Terbitkan</button></form></article></div><article class="admin-card admin-management-card"><div class="admin-card-heading"><div><span class="eyebrow">ARSIP</span><h2>Dokumen terbaru</h2></div></div><div class="admin-management-table-wrap"><table class="admin-management-table"><thead><tr><th>Dokumen</th><th>Cakupan</th><th>Ukuran</th><th>Aksi</th></tr></thead><tbody>@forelse($documents as $document)<tr><td><strong>{{ $document->title }}</strong><small>{{ $document->original_name }}</small></td><td>{{ $document->office?->office_name ?: 'Semua kantor' }}</td><td>{{ $document->file_size ? number_format($document->file_size / 1048576, 2, ',', '.') . ' MB' : '—' }}</td><td><a class="admin-text-button" href="{{ route('admin.documents.download', $document) }}">Unduh</a></td></tr>@empty<tr><td colspan="4" class="admin-directory-empty">Belum ada dokumen.</td></tr>@endforelse</tbody></table></div>@if($documents->hasPages())<div class="admin-management-pagination">{{ $documents->links() }}</div>@endif<h3 class="admin-management-subheading">Pengumuman aktif</h3>@forelse($announcements as $announcement)<div class="admin-announcement-row"><div class="admin-announcement-top"><div><strong>{{ $announcement->title }}</strong><small>{{ $announcement->office?->office_name ?: 'Semua kantor' }} · {{ $announcement->published_at?->format('d/m/Y H.i') }}</small></div><form method="post" action="{{ route('admin.announcements.delete', $announcement) }}">@csrf @method('DELETE')<button class="admin-icon-action danger" type="submit" title="Hapus pengumuman" aria-label="Hapus pengumuman {{ $announcement->title }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 7V4h4v3m-7 0 1 13h10L18 7M10 11v5M14 11v5"/></svg></button></form></div><p>{{ $announcement->body }}</p></div>@empty<p class="muted">Belum ada pengumuman.</p>@endforelse</article>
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
