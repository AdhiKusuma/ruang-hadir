@php
    $paletteFields = [
        'theme_colors' => ['Tema aplikasi web', 'Pilih warna utama dashboard, satu hingga tiga warna.', 'Ruang Hadir', ['#202022', '#3A3A3F', '#5A5A62'], 'theme'],
        'sidebar_colors' => ['Warna menu admin', 'Atur warna menu navigasi dan panel menu mobile.', 'Menu administrasi', ['#FFFFFF', '#F5F5F7', '#E8E8ED'], 'sidebar'],
        'login_colors' => ['Latar halaman login', 'Atur latar halaman masuk Ruang Hadir.', 'Kehadiran tercatat. Layanan tetap dekat.', ['#F5F5F7', '#FFFFFF', '#EEF4F7'], 'login'],
    ];
@endphp

<form class="admin-settings-form" method="post" action="{{ route('admin.settings.update') }}" data-settings-form>
    @csrf
    @method('PUT')

    <section class="admin-card admin-management-card admin-settings-session-card">
        <div class="admin-card-heading">
            <div>
                <h2><span class="admin-settings-heading-icon" aria-hidden="true">◷</span>Masa berlaku sesi login</h2>
                <p>Sesi akun web dan mobile browser</p>
            </div>
        </div>
        <div class="admin-settings-session-content">
            <label class="admin-settings-label">Masa berlaku (hari)
                <input type="number" name="token_days" min="1" max="3650" value="{{ $applicationSettings['token_days'] }}" required>
            </label>
            <p>Dihitung sejak pegawai login. Setelah masa berlaku berakhir, pengguna akan diminta masuk kembali untuk melanjutkan.</p>
        </div>
    </section>

    <div class="admin-settings-appearance-grid">
        @foreach($paletteFields as $field => [$title, $description, $previewTitle, $defaults, $previewClass])
            @php
                $colors = array_values(array_filter((array) ($applicationSettings[$field] ?? []), static fn ($color) => is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color)));
                $colors = $colors ?: [$defaults[0]];
                $colorCount = min(3, max(1, count($colors)));
                $previewColors = array_pad($colors, $colorCount, $defaults[0]);
                $previewBackground = count($previewColors) > 1 ? 'linear-gradient(135deg, '.implode(', ', $previewColors).')' : $previewColors[0];
            @endphp
            <section class="admin-card admin-management-card admin-settings-appearance-card" data-appearance-card data-appearance-field="{{ $field }}">
                <div class="admin-card-heading">
                    <div>
                        <h2><span class="admin-settings-heading-icon" aria-hidden="true">◈</span>{{ $title }}</h2>
                        <p>{{ $description }}</p>
                    </div>
                    <button class="admin-settings-reset" type="button" data-reset-palette title="Reset {{ $title }} ke default" aria-label="Reset {{ $title }} ke default">↶ <span>Default</span></button>
                </div>
                <div class="admin-settings-content">
                    <label class="admin-settings-label">Jumlah warna
                        <select data-color-count aria-label="Jumlah warna {{ $title }}">
                            @for($count = 1; $count <= 3; $count++)
                                <option value="{{ $count }}" @selected($colorCount === $count)>{{ $count }} warna{{ $count > 1 ? ' - gradasi' : ' - solid' }}</option>
                            @endfor
                        </select>
                    </label>
                    <div class="admin-settings-color-grid">
                        @for($index = 0; $index < 3; $index++)
                            @php $color = $colors[$index] ?? $defaults[$index] ?? $defaults[0]; @endphp
                            <label class="admin-settings-label admin-settings-color-slot" data-color-slot @if($index >= $colorCount) hidden @endif>Warna {{ $index + 1 }}
                                <span class="admin-settings-color-input">
                                    <input type="color" value="{{ $color }}" data-color-picker aria-label="{{ $title }} warna {{ $index + 1 }}" @disabled($index >= $colorCount)>
                                    <input type="text" name="{{ $field }}[]" value="{{ $color }}" maxlength="7" pattern="#[0-9a-fA-F]{6}" data-color-value aria-label="Kode {{ $title }} warna {{ $index + 1 }}" @disabled($index >= $colorCount)>
                                </span>
                            </label>
                        @endfor
                    </div>
                    <div class="admin-settings-preview {{ $previewClass }}" data-color-preview style="background: {{ $previewBackground }};">
                        <span>PRATINJAU</span>
                        <strong>{{ $previewClass === 'theme' ? 'Ruang Hadir' : $previewTitle }}</strong>
                        <small>{{ $previewClass === 'theme' ? 'Warna utama tombol dan aksen dashboard' : ($previewClass === 'sidebar' ? 'Latar menu sidebar' : 'Panel kiri halaman login') }}</small>
                        @if($previewClass === 'sidebar')
                            <div class="admin-settings-sidebar-preview"><span>▦ &nbsp; Dashboard</span><span>▣ &nbsp; Pegawai</span></div>
                        @endif
                    </div>
                </div>
                <div class="admin-settings-defaults" data-default-colors="{{ implode(',', $defaults) }}" hidden></div>
            </section>
        @endforeach
    </div>

    <section class="admin-card admin-management-card admin-settings-support-card">
        <div class="admin-card-heading">
            <div>
                <h2><span class="admin-settings-heading-icon" aria-hidden="true">◉</span>Call center WhatsApp</h2>
                <p>Kontak ini ditampilkan pada halaman masuk agar pengguna tahu ke mana harus meminta bantuan.</p>
            </div>
        </div>
        <div class="admin-settings-content">
            <div class="admin-support-list" data-support-list>
                @forelse($applicationSettings['support_contacts'] as $index => $contact)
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
                    <p class="admin-settings-empty" data-support-empty>Belum ada kontak yang ditampilkan.</p>
                @endforelse
            </div>
            <button class="admin-settings-secondary" type="button" data-add-support>＋ <span>Tambah kontak</span></button>
        </div>
    </section>

    <section class="admin-card admin-management-card admin-settings-attendance-card">
        <div class="admin-card-heading">
            <div>
                <span class="eyebrow">KONFIGURASI ABSENSI</span>
                <h2>Aturan absensi dan verifikasi</h2>
            </div>
        </div>
        <p class="admin-card-description">Pengaturan ini dipakai saat pegawai melakukan absensi berikutnya.</p>
        <label class="admin-setting-toggle"><input type="checkbox" name="geofence_enabled" value="1" @checked($settings['geofence_enabled'])><span><b>Aktifkan radius kantor</b><small>Pegawai hanya dapat absen sesuai titik dan radius kantor.</small></span></label>
        <label class="admin-setting-toggle"><input type="checkbox" name="face_recognition_enabled" value="1" @checked($settings['face_recognition_enabled'])><span><b>Aktifkan verifikasi wajah</b><small>Jika dimatikan, absensi tidak meminta kamera. Data wajah yang sudah terdaftar tetap tersimpan.</small></span></label>
        <div class="admin-management-fields">
            <label>Jam masuk default<input class="admin-time-input" type="text" inputmode="numeric" pattern="[0-9]{2}:[0-9]{2}" maxlength="5" name="default_clock_in" value="{{ $settings['default_clock_in'] }}" placeholder="07:45" required></label>
            <label>Jam pulang default<input class="admin-time-input" type="text" inputmode="numeric" pattern="[0-9]{2}:[0-9]{2}" maxlength="5" name="default_clock_out" value="{{ $settings['default_clock_out'] }}" placeholder="16:00" required></label>
            <label>Minimal kecocokan wajah (%)<input type="number" name="face_match_threshold" value="{{ $settings['face_match_threshold'] }}" min="50" max="100" step="0.1" required></label>
        </div>
    </section>

    <p class="admin-settings-reset-note" data-settings-reset-note hidden>Warna dikembalikan ke default. Klik Simpan pengaturan untuk menerapkannya.</p>
    <div class="admin-settings-save">
        <button class="admin-settings-secondary" type="button" data-reset-all>↶ <span>Reset semua warna</span></button>
        <button class="admin-filter-button" type="submit">▣ &nbsp; Simpan pengaturan</button>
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

    const defaults = {
        theme_colors: ['#202022', '#3A3A3F', '#5A5A62'],
        sidebar_colors: ['#FFFFFF', '#F5F5F7', '#E8E8ED'],
        login_colors: ['#F5F5F7', '#FFFFFF', '#EEF4F7'],
    };
    const validColor = (value) => /^#[0-9a-f]{6}$/i.test(value);
    const foreground = (value) => {
        const hex = value.replace('#', '');
        const [r, g, b] = [0, 2, 4].map((index) => Number.parseInt(hex.slice(index, index + 2), 16));
        return ((r * 299 + g * 587 + b * 114) / 1000) > 155 ? '#17233d' : '#fff';
    };
    const updatePalette = (card, colors) => {
        const field = card.dataset.appearanceField;
        const count = Math.max(1, Math.min(3, Number(card.querySelector('[data-color-count]')?.value || 1)));
        const values = colors.slice(0, count).filter(validColor);
        const preview = card.querySelector('[data-color-preview]');
        if (preview && values.length) {
            preview.style.background = values.length > 1 ? `linear-gradient(135deg, ${values.join(', ')})` : values[0];
            preview.style.color = foreground(values[0]);
        }
        card.querySelectorAll('[data-color-slot]').forEach((slot, index) => {
            const visible = index < count;
            slot.hidden = !visible;
            slot.querySelector('[data-color-value]')?.toggleAttribute('disabled', !visible);
            slot.querySelector('[data-color-picker]')?.toggleAttribute('disabled', !visible);
        });
        card.querySelectorAll('[data-color-value]').forEach((input, index) => {
            const picker = card.querySelectorAll('[data-color-picker]')[index];
            if (picker && validColor(input.value)) picker.value = input.value;
        });
        return field;
    };
    const setPaletteDefaults = (card) => {
        const field = card.dataset.appearanceField;
        const values = defaults[field] || [];
        card.querySelector('[data-color-count]').value = String(field === 'theme_colors' ? 1 : 3);
        card.querySelectorAll('[data-color-value]').forEach((input, index) => { input.value = values[index] || values[0]; });
        updatePalette(card, values);
    };
    form.querySelectorAll('[data-appearance-card]').forEach((card) => {
        const colors = [...card.querySelectorAll('[data-color-value]')].map((input) => input.value);
        updatePalette(card, colors);
        card.querySelector('[data-color-count]')?.addEventListener('change', () => updatePalette(card, [...card.querySelectorAll('[data-color-value]')].map((input) => input.value)));
        card.querySelectorAll('[data-color-picker]').forEach((picker, index) => picker.addEventListener('input', () => {
            const value = card.querySelectorAll('[data-color-value]')[index];
            value.value = picker.value.toUpperCase();
            updatePalette(card, [...card.querySelectorAll('[data-color-value]')].map((input) => input.value));
        }));
        card.querySelectorAll('[data-color-value]').forEach((input) => input.addEventListener('input', () => updatePalette(card, [...card.querySelectorAll('[data-color-value]')].map((item) => item.value))));
        card.querySelector('[data-reset-palette]')?.addEventListener('click', () => setPaletteDefaults(card));
    });
    form.querySelector('[data-reset-all]')?.addEventListener('click', () => {
        form.querySelectorAll('[data-appearance-card]').forEach(setPaletteDefaults);
        const note = form.querySelector('[data-settings-reset-note]');
        if (note) note.hidden = false;
    });

    const list = form.querySelector('[data-support-list]');
    const empty = list?.querySelector('[data-support-empty]');
    const template = document.querySelector('#admin-support-template');
    const renumberContacts = () => {
        const rows = [...(list?.querySelectorAll('[data-support-row]') || [])];
        rows.forEach((row, index) => {
            row.querySelectorAll('input').forEach((input) => { input.name = input.name.replace(/support_contacts\[\d+\]/, `support_contacts[${index}]`); });
            row.querySelector('[data-remove-support]')?.setAttribute('aria-label', `Hapus kontak ${index + 1}`);
        });
        if (empty) empty.hidden = rows.length > 0;
        const add = form.querySelector('[data-add-support]');
        if (add) add.disabled = rows.length >= 10;
    };
    form.querySelector('[data-add-support]')?.addEventListener('click', () => {
        if (!list || !template || list.querySelectorAll('[data-support-row]').length >= 10) return;
        const index = list.querySelectorAll('[data-support-row]').length;
        list.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__INDEX__', String(index)));
        renumberContacts();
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
