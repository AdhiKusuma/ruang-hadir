@extends('layouts.app', ['title' => $greeting . ' · Ruang Hadir'])

@section('content')
<header class="top"><div class="brand"><span class="brand-mark" aria-hidden="true"></span>Ruang Hadir</div><div class="guest-top-actions"><div class="clock" id="login-clock"></div>@include('components.theme-switch')</div></header>
<main class="login-main">
    <section class="stage confirmation-stage" aria-labelledby="confirmation-title">
        <div class="orb {{ $twoFactorPending ? '' : 'done' }}" aria-hidden="true"><svg viewBox="0 0 88 88"><circle class="track" cx="44" cy="44" r="40" fill="none" stroke-width="4"/><circle class="prog" cx="44" cy="44" r="40" fill="none" stroke-width="4" stroke-dasharray="251.3" stroke-dashoffset="{{ $twoFactorPending ? '85.4' : '0' }}"/></svg><div class="core">@if($twoFactorPending)<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/></svg>@else<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>@endif</div></div>
        @if($twoFactorPending)
            <h1 id="confirmation-title">Verifikasi dua langkah.</h1>
            <p class="sub">Kami mengirim kode 6 digit ke aplikasi autentikator Anda.</p>

            <form class="login-form otp-form" id="otp-form" method="post" action="{{ route('login.confirmation.verify') }}">
                @csrf
                <div class="otp" id="otp" role="group" aria-label="Kode verifikasi 6 digit">
                    @for($index = 0; $index < 6; $index++)
                        <input name="otp[]" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Digit {{ $index + 1 }}" value="{{ old('otp.' . $index) }}" @if($index === 0) autocomplete="one-time-code" autofocus @endif>
                    @endfor
                </div>
                @error('otp')<p class="err" role="alert">{{ $message }}</p>@enderror
                <button class="primary" id="otp-submit" type="submit">Verifikasi</button>
                <p class="hint confirmation-resend-note">@if($demoCode)Kode demo: <code>{{ $demoCode }}</code> · @endif<button class="confirmation-resend" type="submit" form="resend-form">Kirim ulang kode</button></p>
            </form>

            @if(session('two_factor_status'))<p class="hint confirmation-status" role="status">{{ session('two_factor_status') }}</p>@endif
            <form id="resend-form" method="post" action="{{ route('login.confirmation.resend') }}" hidden>@csrf</form>
        @else
            <h1 id="confirmation-title">{{ $greeting }}</h1>
            <p class="sub">Identitas Anda telah diverifikasi.</p>

            <div class="receipt" aria-label="Ringkasan sesi">
                @if(auth()->user()->isAdmin())
                    <div><span>Peran</span><b>Administrator</b></div>
                    <div><span>Akses</span><b>Dasbor &amp; laporan</b></div>
                @else
                    <div><span>Nama</span><b>{{ auth()->user()->name }}</b></div>
                    <div><span>Unit</span><b>{{ auth()->user()->department ?: auth()->user()->branch ?: 'Pegawai' }}</b></div>
                @endif
                <div><span>Sesi dimulai</span><b>{{ $sessionTime }}</b></div>
            </div>

            <a class="primary confirmation-cta" href="{{ auth()->user()->isAdmin() ? route('admin.dashboard') : route('employee.dashboard') }}">{{ auth()->user()->isAdmin() ? 'Buka dasbor admin' : 'Buka dasbor' }}</a>
            <button class="ghost confirmation-passkey" id="register-passkey" type="button">Daftarkan Passkey di perangkat ini</button>
            <p class="hint" id="passkey-registration-status">Passkey dapat dipakai untuk login berikutnya tanpa ID dan PIN.</p>
        @endif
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
    const clock = document.querySelector('#login-clock');
    const tick = () => {
        if (!clock) return;
        const now = new Date();
        const date = new Intl.DateTimeFormat('id-ID', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'Asia/Jakarta' }).format(now);
        const time = new Intl.DateTimeFormat('id-ID', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'Asia/Jakarta' }).format(now);
        clock.textContent = date + ' · ' + time;
    };
    tick();
    setInterval(tick, 30000);
})();
</script>
@if($twoFactorPending)
<script>
(() => {
    const form = document.querySelector('#otp-form');
    const boxes = [...document.querySelectorAll('#otp input')];
    const submitWhenComplete = () => {
        if (boxes.every((box) => box.value.length === 1)) form?.requestSubmit();
    };
    boxes.forEach((box, index) => {
        box.addEventListener('input', () => {
            box.value = box.value.replace(/\D/g, '').slice(0, 1);
            if (box.value && boxes[index + 1]) boxes[index + 1].focus();
            submitWhenComplete();
        });
        box.addEventListener('keydown', (event) => {
            if (event.key === 'Backspace' && !box.value && boxes[index - 1]) boxes[index - 1].focus();
        });
        box.addEventListener('paste', (event) => {
            const code = (event.clipboardData.getData('text') || '').replace(/\D/g, '').slice(0, 6);
            if (!code) return;
            event.preventDefault();
            code.split('').forEach((digit, digitIndex) => { if (boxes[digitIndex]) boxes[digitIndex].value = digit; });
            (boxes[code.length] || boxes[5]).focus();
            submitWhenComplete();
        });
    });
    form?.addEventListener('submit', () => {
        const submit = document.querySelector('#otp-submit');
        if (submit && !submit.disabled) {
            submit.dataset.label = submit.textContent;
            submit.disabled = true;
            submit.setAttribute('aria-busy', 'true');
            submit.innerHTML = '<span class="button-spinner" aria-hidden="true"></span> Memproses';
        }
    });
})();
</script>
@endif
<script>
(() => {
    const button = document.querySelector('#register-passkey');
    const status = document.querySelector('#passkey-registration-status');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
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
    const friendlyError = (error) => error?.name === 'NotAllowedError' ? 'Pendaftaran Passkey dibatalkan atau waktunya habis.' : (error?.message || 'Passkey tidak dapat didaftarkan.');
    button?.addEventListener('click', async () => {
        if (!window.PublicKeyCredential || !navigator.credentials?.create) { status.textContent = 'Browser ini belum mendukung Passkey.'; return; }
        const label = button.textContent; button.disabled = true; button.textContent = 'Menunggu konfirmasi perangkat...'; status.textContent = '';
        try {
            const optionsResponse = await fetch('{{ route('passkey.register.options') }}', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf } });
            const options = await optionsResponse.json();
            if (!optionsResponse.ok) throw new Error(options.message || 'Opsi pendaftaran gagal dibuat.');
            decodeBinaryValues(options);
            const credential = await navigator.credentials.create(options);
            if (!credential) throw new Error('Perangkat tidak mengembalikan Passkey.');
            const registration = { clientDataJSON: toBase64(credential.response.clientDataJSON), attestationObject: toBase64(credential.response.attestationObject) };
            const saveResponse = await fetch('{{ route('passkey.register') }}', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(registration) });
            const result = await saveResponse.json();
            if (!saveResponse.ok || !result.success) throw new Error(result.message || result.errors?.passkey?.[0] || 'Pendaftaran Passkey gagal.');
            button.textContent = 'Passkey sudah terdaftar'; status.textContent = 'Perangkat ini dapat dipakai untuk login dengan Passkey.';
        } catch (error) {
            button.disabled = false; button.textContent = label; status.textContent = friendlyError(error);
        }
    });
})();
</script>
@endsection
