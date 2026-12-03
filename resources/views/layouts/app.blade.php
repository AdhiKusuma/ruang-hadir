<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Ruang Hadir' }}</title>
    <link rel="stylesheet" href="{{ asset('app.css') }}?v={{ filemtime(public_path('app.css')) }}">
</head>
@php
    $loginConfirmation = request()->routeIs('login.confirmation');
@endphp
<body class="{{ auth()->check() && !$loginConfirmation ? 'app-body' : 'guest-body' }}">
    @if(auth()->check() && !$loginConfirmation)
        <div class="app-shell">
            <header class="dnav {{ auth()->user()->isAdmin() ? 'admin-nav' : '' }}">
                <a class="brand" href="{{ auth()->user()->isAdmin() ? route('admin.dashboard') : route('employee.dashboard') }}">
                    <span class="brand-mark" aria-hidden="true"></span>
                    <span>Ruang Hadir</span>
                    @if(auth()->user()->isAdmin())<small class="adm-tag">Admin</small>@endif
                </a>
                <nav class="tabs" aria-label="Navigasi utama">
                    @if(auth()->user()->isAdmin())
                        <a class="tab admin-tab {{ request()->routeIs('admin.dashboard') ? 'is-active' : '' }}" href="{{ route('admin.dashboard') }}">Ringkasan</a>
                        <a class="tab admin-tab {{ request()->routeIs('admin.employees') ? 'is-active' : '' }}" href="{{ route('admin.employees') }}">Pegawai</a>
                        <a class="tab admin-tab {{ request()->routeIs('admin.approvals') ? 'is-active' : '' }}" href="{{ route('admin.approvals') }}">Persetujuan <span class="nav-count">{{ $pendingCount ?? 0 }}</span></a>
                        <a class="tab admin-tab {{ request()->routeIs('admin.reports') ? 'is-active' : '' }}" href="{{ route('admin.reports') }}">Monitoring kantor</a>
                        <a class="tab admin-tab {{ request()->routeIs('admin.offices*') ? 'is-active' : '' }}" href="{{ route('admin.offices') }}">Kantor &amp; radius</a>
                        <a class="tab admin-tab {{ request()->routeIs('admin.imports.*') ? 'is-active' : '' }}" href="{{ route('admin.imports.create') }}">Import data</a>
                    @else
                        <a class="tab" data-tab="home" href="{{ route('employee.dashboard') }}#home">Beranda</a>
                        <a class="tab" data-tab="history" href="{{ route('employee.dashboard') }}#history">Riwayat</a>
                        <a class="tab" data-tab="requests" href="{{ route('employee.dashboard') }}#requests">Pengajuan</a>
                    @endif
                </nav>
                <div class="dright">
                    @if(auth()->user()->isAdmin())
                        <button class="icon-btn admin-bell" type="button" aria-label="Notifikasi admin" title="Notifikasi">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                            @if(($pendingCount ?? 0) > 0)<span class="badge" aria-hidden="true"></span>@endif
                        </button>
                        <button class="icon-btn" id="account-menu-toggle" type="button" aria-haspopup="menu" aria-expanded="false" aria-label="Menu admin">
                            <span class="avatar">{{ strtoupper(substr((string) auth()->user()->name, 0, 2)) }}</span>
                        </button>
                        <div class="menu" id="account-menu" role="menu">
                            <div class="mh"><b>{{ auth()->user()->name }}</b><span>Administrator</span></div>
                            <form method="post" action="{{ route('logout') }}">
                                @csrf
                                <button role="menuitem" class="danger" type="submit">Keluar</button>
                            </form>
                        </div>
                    @else
                        <button class="icon-btn" type="button" aria-label="Notifikasi, belum dibaca" title="Notifikasi">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                            <span class="badge" aria-hidden="true"></span>
                        </button>
                        <button class="icon-btn" id="account-menu-toggle" type="button" aria-haspopup="menu" aria-expanded="false" aria-label="Menu akun">
                            <span class="avatar">{{ strtoupper(substr(auth()->user()->name, 0, 2)) }}</span>
                        </button>
                        <div class="menu" id="account-menu" role="menu">
                            <div class="mh"><b>{{ auth()->user()->name }}</b><span>{{ auth()->user()->department ?: 'Pegawai' }} · {{ auth()->user()->employee_id }}</span></div>
                            <a role="menuitem" href="{{ route('employee.dashboard') }}#history">Riwayat kehadiran</a>
                            <a role="menuitem" href="{{ route('employee.dashboard') }}#requests">Pengajuan saya</a>
                            <form method="post" action="{{ route('logout') }}">
                                @csrf
                                <button role="menuitem" class="danger" type="submit">Keluar</button>
                            </form>
                        </div>
                    @endif
                </div>
            </header>

            <main class="dmain">
                    @if(session('success'))
                        <div class="flash flash-success" role="status"><span class="flash-icon">✓</span><span>{{ session('success') }}</span></div>
                    @endif
                    @if($errors->any())
                        <div class="flash flash-error" role="alert">
                            <span class="flash-icon">!</span><div>
                            <strong>Periksa kembali.</strong>
                            <ul>
                                @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                            </ul>
                            </div>
                        </div>
                    @endif
                    @yield('content')
            </main>
        </div>
    @else
        <div class="guest-shell">
            @yield('content')
        </div>
    @endif

    <script>
        const accountMenuToggle = document.querySelector('#account-menu-toggle');
        const accountMenu = document.querySelector('#account-menu');
        accountMenuToggle?.addEventListener('click', (event) => {
            event.stopPropagation();
            const open = accountMenu?.classList.toggle('open') ?? false;
            accountMenuToggle.setAttribute('aria-expanded', String(open));
        });
        document.addEventListener('click', (event) => {
            if (!accountMenu || !accountMenuToggle || accountMenu.contains(event.target) || accountMenuToggle.contains(event.target)) return;
            accountMenu.classList.remove('open');
            accountMenuToggle.setAttribute('aria-expanded', 'false');
        });
        document.querySelectorAll('form').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (event.defaultPrevented) return;
                const submit = form.querySelector('button[type="submit"]');
                if (submit && !submit.disabled) {
                    submit.dataset.label = submit.textContent;
                    submit.disabled = true;
                    submit.innerHTML = '<span class="button-spinner" aria-hidden="true"></span> Memproses';
                }
            });
        });
    </script>
</body>
</html>
