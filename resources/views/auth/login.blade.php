@extends('layouts.app', ['title' => 'Masuk · Ruang Hadir'])

@section('content')
<section class="auth-page">
    <div class="auth-showcase">
        <div class="showcase-brand"><span class="brand-mark">RH</span><strong>Ruang Hadir</strong></div>
        <div class="showcase-copy">
            <span class="eyebrow">PORTAL ABSENSI INTERNAL</span>
            <h1>Hadir tepat.<br><em>Kerja tenang.</em></h1>
            <p>Presensi masuk, pulang, koreksi, dan riwayat kehadiran dalam satu ruang kerja.</p>
        </div>
        <div class="showcase-footer"><span class="showcase-dot"></span> Sistem absensi terintegrasi</div>
    </div>
    <div class="auth-panel">
        <div class="auth-card">
            <span class="eyebrow">SELAMAT DATANG</span>
            <h2>Masuk ke portal.</h2>
            <p class="muted">Gunakan ID pegawai dan PIN untuk melanjutkan.</p>
            <form method="post" action="{{ route('login.store') }}" class="stack-lg">
                @csrf
                <div class="login-tabs" role="tablist" aria-label="Jenis akun">
                    <button class="login-tab is-active" type="button" data-login-type="employee">Pegawai</button>
                    <button class="login-tab" type="button" data-login-type="admin">Admin</button>
                </div>
                <input type="hidden" name="login_type" id="login_type" value="employee">
                <label for="employee_id" id="employee-label">ID pegawai
                    <input id="employee_id" name="employee_id" value="{{ old('employee_id') }}" autocomplete="username" required autofocus placeholder="Contoh: 102-157">
                </label>
                <label for="pin">PIN
                    <input id="pin" name="pin" type="password" autocomplete="current-password" required placeholder="Masukkan PIN">
                </label>
                <label class="check-row"><input type="checkbox" name="remember" value="1"> Ingat saya di perangkat ini</label>
                <button class="button button-primary button-wide" type="submit">Masuk ke portal <span>↗</span></button>
            </form>
            <p class="auth-note">Akses internal untuk mencatat awal dan akhir hari kerja.</p>
        </div>
    </div>
</section>
<script>
    const loginType = document.querySelector('#login_type');
    const employeeLabel = document.querySelector('#employee-label');
    const employeeInput = document.querySelector('#employee_id');
    const adminTab = document.querySelector('[data-login-type="admin"]');
    document.querySelectorAll('[data-login-type]').forEach((tab) => {
        tab.addEventListener('click', () => {
            loginType.value = tab.dataset.loginType;
            document.querySelectorAll('.login-tab').forEach((item) => item.classList.toggle('is-active', item === tab));
            const admin = loginType.value === 'admin';
            employeeLabel.firstChild.textContent = admin ? 'ID admin' : 'ID pegawai';
            employeeInput.placeholder = admin ? 'Contoh: ADMIN-001' : 'Contoh: 102-157';
        });
    });
    employeeInput.addEventListener('input', () => {
        if (/^admin-/i.test(employeeInput.value) && loginType.value !== 'admin') adminTab.click();
    });
</script>
@endsection
