@extends('layouts.app', ['title' => 'Masuk · Ruang Hadir'])

@section('content')
<header class="top"><div class="brand"><span class="brand-mark" aria-hidden="true"></span>Ruang Hadir</div><div class="guest-top-actions"><div class="clock" id="login-clock"></div>@include('components.theme-switch')</div></header>
<main class="login-main">
    <section class="stage" aria-labelledby="login-title">
        <div class="orb" id="login-orb" aria-hidden="true"><svg viewBox="0 0 88 88"><circle class="track" cx="44" cy="44" r="40" fill="none" stroke-width="4"/><circle class="prog" id="login-progress" cx="44" cy="44" r="40" fill="none" stroke-width="4" stroke-dasharray="251.3" stroke-dashoffset="251.3"/></svg><div class="core"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/></svg></div></div>
        <h1 id="login-title">Satu akun untuk setiap kehadiran.</h1>
        <p class="sub" id="login-subtitle">Masuk dengan Nomer Induk Pegawai kantor Anda.</p>

        <form method="post" action="{{ route('login.store') }}" class="login-form" id="login-form" data-initial-step="{{ request('step') === 'password' ? 'password' : 'id' }}">
            @csrf
            <div class="steps">
                <div class="step active" id="login-step-id">
                    <div class="field" id="id-field"><input id="employee_id" name="employee_id" value="{{ old('employee_id') }}" autocomplete="username" placeholder=" " required autofocus><label for="employee_id">Nomer Induk Pegawai</label><button class="go" id="id-next" type="button" aria-label="Lanjutkan"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M5 12h13m-5-5 5 5-5 5"/></svg></button></div>
                    <p class="err" id="id-error"></p>
                    @error('employee_id')<p class="err server-error" role="alert">{{ $message }}</p>@enderror
                    <div class="role" id="role-hint"><span class="dot"></span><span id="role-text">Peran belum dikenali</span></div>
                    <div class="divider">atau</div>
                    <button class="ghost" id="passkey-button" type="button"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M7 3H5a2 2 0 0 0-2 2v2M17 3h2a2 2 0 0 1 2 2v2M7 21H5a2 2 0 0 1-2-2v-2M17 21h2a2 2 0 0 0 2-2v-2M9 9v1M15 9v1M12 9v4h-1M9 16c1.6 1.2 4.4 1.2 6 0"/></svg>Masuk dengan Passkey</button>
                    @if(app()->environment('local'))<p class="hint demo-hint">ID uji lokal: pegawai <code>102-100</code> · admin <code>ADMIN-001</code></p>@endif
                </div>

                <div class="step" id="login-step-pin">
                    <div class="who"><span class="av" id="who-avatar">RH</span><span id="who-name">Akun Anda</span><span class="tag" id="who-tag">Pegawai</span><button type="button" id="change-id">Ubah</button></div>
                    <div class="field" id="pin-field"><input id="pin" name="pin" type="password" autocomplete="current-password" placeholder=" " required><label for="pin">Kata sandi</label><button class="go" id="toggle-pin" type="button" aria-label="Tampilkan kata sandi" aria-pressed="false"><svg id="eye-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button></div>
                    <p class="err" id="pin-error">@error('pin'){{ $message }}@enderror</p>
                    <div class="row"><label class="check"><input type="checkbox" name="remember" value="1" checked> Ingat perangkat ini</label><a href="#forgot-password" id="forgot-password">Lupa sandi?</a></div>
                    <button class="primary" type="submit" id="login-submit">Lanjutkan</button>
                </div>
            </div>
            <input type="hidden" name="login_type" id="login_type" value="employee">
        </form>
        @error('session')<p class="err server-error" role="alert">{{ $message }}</p>@enderror
    </section>
</main>
<footer class="login-footer"><span>Hak cipta &copy; 2026 Ruang Hadir. Seluruh hak dilindungi.</span><nav aria-label="Tautan hukum"><a href="#privacy">Privasi</a><a href="#terms">Ketentuan</a><a href="#help">Bantuan</a><a href="#language">Indonesia</a></nav></footer>
@if(!empty($supportContacts))
    <div class="login-support-contacts" aria-label="Kontak bantuan WhatsApp">
        <span>Butuh bantuan?</span>
        @foreach($supportContacts as $contact)
            @php($phone = preg_replace('/[^0-9]/', '', (string) ($contact['phone'] ?? '')))
            <a href="https://wa.me/{{ $phone }}" target="_blank" rel="noreferrer">{{ $contact['name'] }}</a>
        @endforeach
    </div>
@endif

<script>
(() => {
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) window.location.reload();
    });
    const form = document.querySelector('#login-form'), idInput = document.querySelector('#employee_id'), idNext = document.querySelector('#id-next'), idField = document.querySelector('#id-field'), idError = document.querySelector('#id-error'), roleHint = document.querySelector('#role-hint'), roleText = document.querySelector('#role-text'), loginType = document.querySelector('#login_type'), stepId = document.querySelector('#login-step-id'), stepPin = document.querySelector('#login-step-pin'), title = document.querySelector('#login-title'), subtitle = document.querySelector('#login-subtitle'), orb = document.querySelector('#login-orb'), progress = document.querySelector('#login-progress'), whoAvatar = document.querySelector('#who-avatar'), whoName = document.querySelector('#who-name'), whoTag = document.querySelector('#who-tag'), pin = document.querySelector('#pin'), pinError = document.querySelector('#pin-error');
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    let csrf = csrfMeta?.content || '';
    const circumference = 2 * Math.PI * 40;
    const detect = () => { const value = idInput.value.trim(); if (/^admin(?:-|$)/i.test(value)) return 'admin'; if (value.length >= 3) return 'employee'; return null; };
    let identifyTimer = null, identifyController = null, identifiedRole = null, accountStatus = 'idle', identifySequence = 0;
    const identifyCache = new Map();
    const setRoleCopy = (label, role = null) => { roleHint.classList.toggle('on', !!role); idNext.classList.toggle('ready', !!role); roleText.textContent = label; };
    const refreshCsrfToken = async () => {
        const response = await fetch('{{ route('login') }}', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'text/html' } });
        if (!response.ok) return false;
        const html = await response.text();
        const token = new DOMParser().parseFromString(html, 'text/html').querySelector('meta[name="csrf-token"]')?.content;
        if (!token) return false;
        csrf = token;
        if (csrfMeta) csrfMeta.content = token;
        return true;
    };
    const requestAccountCheck = async (value, signal) => {
        const options = { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ employee_id: value }), signal };
        let response = await fetch('{{ route('login.identify') }}', options);
        if (response.status === 419 && await refreshCsrfToken()) {
            response = await fetch('{{ route('login.identify') }}', { ...options, headers: { ...options.headers, 'X-CSRF-TOKEN': csrf } });
        }
        const result = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw new Error(response.status >= 500 ? 'Server tidak dapat memeriksa akun.' : (result.message || 'Pengecekan akun gagal.'));
        }
        return result;
    };
    const identifyAccount = () => {
        const value = idInput.value.trim().toUpperCase();
        const sequence = ++identifySequence;
        clearTimeout(identifyTimer);
        identifyController?.abort();
        identifiedRole = null;
        loginType.value = 'employee';
        if (value.length < 3) { accountStatus = 'idle'; setRoleCopy('Peran belum dikenali'); return; }
        const cached = identifyCache.get(value);
        if (cached) { accountStatus = cached.status; identifiedRole = cached.role || null; loginType.value = identifiedRole || 'employee'; setRoleCopy(cached.label, identifiedRole); return; }
        accountStatus = 'checking';
        setRoleCopy('Memeriksa akun...');
        identifyTimer = setTimeout(async () => {
            const controller = new AbortController();
            identifyController = controller;
            try {
                const result = await requestAccountCheck(value, controller.signal);
                if (sequence !== identifySequence) return;
                if (result.status === 'recognized') { accountStatus = 'recognized'; identifiedRole = result.role; loginType.value = result.role; identifyCache.set(value, { status: accountStatus, role: result.role, label: result.label }); setRoleCopy(result.label, result.role); return; }
                accountStatus = result.status === 'unverified' ? 'unverified' : 'idle';
                identifyCache.set(value, { status: accountStatus, role: null, label: result.label || 'Peran belum dikenali' });
                setRoleCopy(result.label || 'Peran belum dikenali');
            } catch (error) {
                if (error.name === 'AbortError' || sequence !== identifySequence) return;
                accountStatus = 'error';
                setRoleCopy(error.message || 'Pengecekan akun gagal');
            }
        }, 650);
    };
    const next = () => { const value = idInput.value.trim(); const role = identifiedRole || (accountStatus === 'idle' ? detect() : null); if (!role) { idField.classList.add('invalid'); idError.textContent = accountStatus === 'unverified' ? 'Akun belum terverifikasi.' : (accountStatus === 'error' ? 'Pengecekan akun gagal. Coba lagi.' : 'Tunggu sampai akun selesai diverifikasi.'); return; } idField.classList.remove('invalid'); idError.textContent = ''; loginType.value = role; whoName.textContent = value.toUpperCase(); whoAvatar.textContent = role === 'admin' ? value.charAt(0).toUpperCase() : 'P'; whoTag.textContent = role === 'admin' ? 'Admin' : 'Pegawai'; title.textContent = role === 'admin' ? 'Halo, Administrator.' : 'Selamat datang kembali.'; subtitle.textContent = 'Masukkan kata sandi untuk melanjutkan.'; stepId.classList.remove('active'); stepPin.classList.add('active', 'pin-ready'); progress.style.strokeDashoffset = String(circumference * (role === 'admin' ? .67 : .5)); setTimeout(() => pin.focus(), 180); };
    const back = () => { stepPin.classList.remove('active', 'pin-ready'); stepId.classList.add('active'); title.textContent = 'Satu akun untuk setiap kehadiran.'; subtitle.textContent = 'Masuk dengan Nomer Induk Pegawai kantor Anda.'; orb.classList.remove('done'); progress.style.strokeDashoffset = String(circumference); pin.value = ''; pinError.textContent = ''; setTimeout(() => idInput.focus(), 120); };
    const passkeyButton = document.querySelector('#passkey-button');
    const toBase64 = (buffer) => { let binary = ''; const bytes = new Uint8Array(buffer); bytes.forEach((byte) => { binary += String.fromCharCode(byte); }); return btoa(binary); };
    const decodeBinaryValues = (value) => {
        if (Array.isArray(value)) return value.map(decodeBinaryValues);
        if (!value || typeof value !== 'object') {
            if (typeof value === 'string' && value.startsWith('=?BINARY?B?') && value.endsWith('?=')) {
                const encoded = value.slice(11, -2), binary = atob(encoded), bytes = new Uint8Array(binary.length);
                for (let index = 0; index < binary.length; index += 1) bytes[index] = binary.charCodeAt(index);
                return bytes.buffer;
            }
            return value;
        }
        Object.keys(value).forEach((key) => { value[key] = decodeBinaryValues(value[key]); });
        return value;
    };
    const passkeyError = (error) => error?.name === 'NotAllowedError' ? 'Permintaan Passkey dibatalkan atau waktunya habis.' : (error?.message || 'Passkey tidak dapat digunakan di perangkat ini.');
    const signInWithPasskey = async () => {
        if (!window.PublicKeyCredential || !navigator.credentials?.get) { idError.textContent = 'Browser ini belum mendukung Passkey.'; return; }
        const label = passkeyButton.textContent; passkeyButton.disabled = true; passkeyButton.textContent = 'Menunggu Passkey...'; idError.textContent = '';
        try {
            const optionsResponse = await fetch('{{ route('passkey.login.options') }}', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf } });
            const options = await optionsResponse.json();
            if (!optionsResponse.ok) throw new Error(options.message || 'Opsi Passkey gagal dibuat.');
            decodeBinaryValues(options);
            const credential = await navigator.credentials.get(options);
            if (!credential) throw new Error('Passkey tidak ditemukan.');
            const assertion = { id: credential.rawId ? toBase64(credential.rawId) : credential.id, clientDataJSON: toBase64(credential.response.clientDataJSON), authenticatorData: toBase64(credential.response.authenticatorData), signature: toBase64(credential.response.signature), userHandle: credential.response.userHandle ? toBase64(credential.response.userHandle) : null, remember: true };
            const loginResponse = await fetch('{{ route('passkey.login') }}', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(assertion) });
            const result = await loginResponse.json();
            if (!loginResponse.ok || !result.success) throw new Error(result.message || result.errors?.passkey?.[0] || 'Verifikasi Passkey gagal.');
            window.location.assign(result.redirect);
        } catch (error) {
            idError.textContent = passkeyError(error);
            passkeyButton.disabled = false; passkeyButton.textContent = label;
        }
    };
    idInput.addEventListener('input', () => { idField.classList.remove('invalid'); idError.textContent = ''; identifyAccount(); }); idInput.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); next(); } }); idNext.addEventListener('click', next); document.querySelector('#change-id').addEventListener('click', back); passkeyButton.addEventListener('click', signInWithPasskey);
    document.querySelector('#toggle-pin').addEventListener('click', (event) => { const button = event.currentTarget; const visible = pin.type === 'text'; pin.type = visible ? 'password' : 'text'; button.setAttribute('aria-label', visible ? 'Tampilkan kata sandi' : 'Sembunyikan kata sandi'); button.setAttribute('aria-pressed', String(!visible)); });
    document.querySelector('#forgot-password').addEventListener('click', (event) => { event.preventDefault(); pinError.textContent = 'Hubungi administrator untuk reset PIN akun.'; if (stepPin.classList.contains('active')) pin.focus(); });
    form.addEventListener('submit', (event) => { if (!stepPin.classList.contains('active')) { event.preventDefault(); next(); return; } if (!pin.value.trim()) { event.preventDefault(); pinError.textContent = 'PIN wajib diisi.'; } });
    if (form.dataset.initialStep === 'password' && idInput.value.trim()) { accountStatus = 'recognized'; identifiedRole = detect(); next(); } else if (idInput.value.trim()) { identifyAccount(); }
    const clock = document.querySelector('#login-clock'); const tick = () => { if (clock) { const now = new Date(); const date = new Intl.DateTimeFormat('id-ID', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'Asia/Jakarta' }).format(now); const time = new Intl.DateTimeFormat('id-ID', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'Asia/Jakarta' }).format(now); clock.textContent = date + ' · ' + time; } }; tick(); setInterval(tick, 30000);
})();
</script>
@endsection
