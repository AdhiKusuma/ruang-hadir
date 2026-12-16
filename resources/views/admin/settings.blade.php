<form class="admin-settings-form" method="post" action="{{ route('admin.settings.update') }}" data-settings-form>
    @csrf
    @method('PUT')

    <section class="admin-card admin-management-card admin-settings-session-card">
        <div class="admin-card-heading">
            <div>
                <span class="admin-settings-kicker">AKSES AKUN</span>
                <h2>Masa berlaku sesi login</h2>
                <p>Atur berapa lama pengguna tetap masuk di aplikasi.</p>
            </div>
        </div>
        <div class="admin-settings-session-content">
            <label class="admin-settings-label">Masa berlaku (hari)
                <input type="number" name="token_days" min="1" max="3650" value="{{ old('token_days', $applicationSettings['token_days']) }}" required aria-describedby="session-help">
            </label>
            <p id="session-help">Dihitung sejak pengguna login. Setelah masa berlaku berakhir, pengguna perlu masuk kembali.</p>
            <fieldset class="admin-settings-rule">
                <legend>Halaman sambutan setelah login</legend>
                <div class="admin-settings-rule-body">
                    <p>Saat nonaktif, login berhasil langsung membuka dasbor. Verifikasi kode admin tetap diperlukan.</p>
                    <div class="admin-settings-state-picker">
                        <label><input type="radio" name="login_confirmation_enabled" value="1" @checked((bool) old('login_confirmation_enabled', $applicationSettings['login_confirmation_enabled']))><span>Aktif</span></label>
                        <label><input type="radio" name="login_confirmation_enabled" value="0" @checked(!(bool) old('login_confirmation_enabled', $applicationSettings['login_confirmation_enabled']))><span>Nonaktif</span></label>
                    </div>
                </div>
            </fieldset>
        </div>
    </section>

    <section class="admin-card admin-management-card admin-settings-support-card">
        <div class="admin-card-heading">
            <div>
                <span class="admin-settings-kicker">BANTUAN PENGGUNA</span>
                <h2>Call center WhatsApp</h2>
                <p>Kontak ini ditampilkan pada halaman masuk agar pengguna tahu ke mana harus meminta bantuan.</p>
            </div>
        </div>
        <div class="admin-settings-content">
            <div class="admin-support-list" data-support-list>
                @forelse(old('support_contacts', $applicationSettings['support_contacts']) as $index => $contact)
                    <div class="admin-support-row" data-support-row>
                        <label class="admin-settings-label">Nama layanan
                            <input type="text" name="support_contacts[{{ $index }}][name]" value="{{ $contact['name'] ?? '' }}" maxlength="80" placeholder="Contoh Admin SDM" required>
                        </label>
                        <label class="admin-settings-label">Nomor WhatsApp
                            <input type="tel" name="support_contacts[{{ $index }}][phone]" value="{{ $contact['phone'] ?? '' }}" maxlength="30" placeholder="08… atau +62…" required>
                        </label>
                        <button class="admin-icon-action danger" type="button" data-remove-support title="Hapus kontak" aria-label="Hapus kontak {{ $index + 1 }}">×</button>
                    </div>
                @empty
                    <p class="admin-settings-empty" data-support-empty>Belum ada kontak bantuan. Tambahkan kontak agar pengguna dapat menghubungi tim Anda.</p>
                @endforelse
            </div>
            <button class="admin-settings-secondary" type="button" data-add-support>＋ <span>Tambah kontak</span></button>
            <p class="admin-settings-field-note">Maksimal 10 kontak. Gunakan nomor aktif, misalnya 081234567890.</p>
        </div>
    </section>

    <section class="admin-card admin-management-card admin-settings-attendance-card">
        <div class="admin-card-heading">
            <div>
                <span class="admin-settings-kicker">KONFIGURASI ABSENSI</span>
                <h2>Aturan absensi dan verifikasi</h2>
                <p>Atur pemeriksaan yang digunakan saat pegawai mencatat kehadiran.</p>
            </div>
        </div>
        <div class="admin-settings-attendance-content">
        <p class="admin-card-description">Pengaturan ini dipakai saat pegawai melakukan absensi berikutnya. Jam masuk dan pulang diatur di <a href="{{ route('admin.schedules') }}">Jadwal kerja</a>.</p>
        <div class="admin-settings-rules">
            @foreach(['geofence_enabled' => ['Aktifkan radius kantor', 'Pegawai hanya dapat absen sesuai titik dan radius kantor.'], 'face_recognition_enabled' => ['Aktifkan verifikasi wajah', 'Saat nonaktif, kamera tidak diperlukan. Data wajah yang terdaftar tetap tersimpan.'], 'attendance_confirmation_enabled' => ['Konfirmasi sebelum absen', 'Saat nonaktif, absensi langsung dikirim setelah pemeriksaan lokasi dan wajah selesai. Lokasi bermasalah tetap ditampilkan untuk diperbaiki.']] as $key => $rule)
                <fieldset class="admin-settings-rule">
                    <legend>{{ $rule[0] }}</legend>
                    <div class="admin-settings-rule-body">
                        <p>{{ $rule[1] }}</p>
                        <div class="admin-settings-state-picker">
                            <label><input type="radio" name="{{ $key }}" value="1" @checked((bool) old($key, $settings[$key]))><span><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m3 8 3 3 7-7"/></svg>Aktif</span></label>
                            <label><input type="radio" name="{{ $key }}" value="0" @checked(!(bool) old($key, $settings[$key]))><span>Nonaktif</span></label>
                        </div>
                    </div>
                </fieldset>
            @endforeach
        </div>
        <div class="admin-settings-threshold">
            <label class="admin-settings-label">Minimal kecocokan wajah (%)<input type="number" name="face_match_threshold" value="{{ old('face_match_threshold', $settings['face_match_threshold']) }}" min="50" max="100" step="0.1" required aria-describedby="face-threshold-help"></label>
            <p id="face-threshold-help">Nilai antara 50–100%. Semakin tinggi nilainya, semakin ketat pencocokan wajah saat absensi.</p>
        </div>
        </div>
    </section>

    <div class="admin-settings-save">
        <p>Perubahan berlaku setelah pengaturan disimpan.</p>
        <button class="admin-filter-button" type="submit">Simpan pengaturan</button>
    </div>
</form>

<template id="admin-support-template">
    <div class="admin-support-row" data-support-row>
        <label class="admin-settings-label">Nama layanan
            <input type="text" name="support_contacts[__INDEX__][name]" maxlength="80" placeholder="Contoh Admin SDM" required>
        </label>
        <label class="admin-settings-label">Nomor WhatsApp
            <input type="tel" name="support_contacts[__INDEX__][phone]" maxlength="30" placeholder="08… atau +62…" required>
        </label>
        <button class="admin-icon-action danger" type="button" data-remove-support title="Hapus kontak" aria-label="Hapus kontak">×</button>
    </div>
</template>

<script>
(() => {
    const form = document.querySelector('[data-settings-form]');
    if (!form) return;

    const list = form.querySelector('[data-support-list]');
    let empty = list?.querySelector('[data-support-empty]');
    const template = document.querySelector('#admin-support-template');
    const renumberContacts = () => {
        const rows = [...(list?.querySelectorAll('[data-support-row]') || [])];
        rows.forEach((row, index) => {
            row.querySelectorAll('input').forEach((input) => { input.name = input.name.replace(/support_contacts\[\d+\]/, `support_contacts[${index}]`); });
            row.querySelector('[data-remove-support]')?.setAttribute('aria-label', `Hapus kontak ${index + 1}`);
        });
        if (!empty && rows.length === 0) {
            empty = document.createElement('p');
            empty.className = 'admin-settings-empty';
            empty.textContent = 'Belum ada kontak bantuan. Tambahkan kontak agar pengguna dapat menghubungi tim Anda.';
            list?.append(empty);
        }
        if (empty) empty.hidden = rows.length > 0;
        const add = form.querySelector('[data-add-support]');
        if (add) add.disabled = rows.length >= 10;
    };
    form.querySelector('[data-add-support]')?.addEventListener('click', () => {
        if (!list || !template || list.querySelectorAll('[data-support-row]').length >= 10) return;
        const index = list.querySelectorAll('[data-support-row]').length;
        list.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__INDEX__', String(index)));
        renumberContacts();
        list.lastElementChild?.querySelector('input')?.focus();
    });
    list?.addEventListener('click', (event) => {
        if (event.target.closest('[data-remove-support]')) {
            event.target.closest('[data-support-row]')?.remove();
            renumberContacts();
        }
    });
    renumberContacts();
})();
</script>
