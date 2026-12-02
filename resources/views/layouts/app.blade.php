<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Ruang Hadir' }}</title>
    <link rel="stylesheet" href="{{ asset('app.css') }}">
</head>
<body class="{{ auth()->check() ? 'app-body' : 'guest-body' }}">
    @auth
        <div class="app-shell">
            <aside class="sidebar" id="sidebar">
                <div class="sidebar-top">
                    <a class="sidebar-brand" href="{{ auth()->user()->isAdmin() ? route('admin.dashboard') : route('employee.dashboard') }}">
                        <span class="brand-mark">RH</span>
                        <span><strong>Ruang Hadir</strong><small>Portal absensi</small></span>
                    </a>
                    <button class="icon-button sidebar-close" type="button" data-sidebar-toggle aria-label="Tutup menu">×</button>
                </div>

                <nav class="sidebar-nav" aria-label="Navigasi utama">
                    <span class="nav-label">Workspace</span>
                    @if(auth()->user()->isAdmin())
                        <a class="nav-link {{ request()->routeIs('admin.dashboard') ? 'is-active' : '' }}" href="{{ route('admin.dashboard') }}"><span>⌂</span> Ringkasan</a>
                        <a class="nav-link {{ request()->routeIs('admin.imports.*') ? 'is-active' : '' }}" href="{{ route('admin.imports.create') }}"><span>⇧</span> Import data</a>
                    @else
                        <a class="nav-link {{ request()->routeIs('employee.dashboard') ? 'is-active' : '' }}" href="{{ route('employee.dashboard') }}"><span>⌂</span> Portal pegawai</a>
                    @endif
                </nav>

                <div class="sidebar-bottom">
                    <div class="account-mini">
                        <span class="avatar">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
                        <span><strong>{{ auth()->user()->name }}</strong><small>{{ auth()->user()->employee_id }}</small></span>
                    </div>
                    <form method="post" action="{{ route('logout') }}">
                        @csrf
                        <button class="nav-link nav-link-button" type="submit"><span>↪</span> Keluar</button>
                    </form>
                </div>
            </aside>
            <div class="sidebar-overlay" data-sidebar-toggle></div>

            <div class="app-main">
                <header class="app-header">
                    <button class="icon-button mobile-menu" type="button" data-sidebar-toggle aria-label="Buka menu">☰</button>
                    <div class="header-context">
                        <span class="eyebrow">{{ auth()->user()->isAdmin() ? 'DASHBOARD ADMIN' : 'PORTAL PEGAWAI' }}</span>
                        <span class="header-title">{{ $title ?? 'Ruang Hadir' }}</span>
                    </div>
                    <span class="header-dot"><i></i> Sistem aktif</span>
                </header>

                <main class="page-shell">
                    @if(session('success'))
                        <div class="flash flash-success">{{ session('success') }}</div>
                    @endif
                    @if($errors->any())
                        <div class="flash flash-error">
                            <strong>Periksa kembali.</strong>
                            <ul>
                                @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                            </ul>
                        </div>
                    @endif
                    @yield('content')
                </main>
            </div>
        </div>
    @else
        <main class="guest-shell">
            @if(session('success'))
                <div class="flash flash-success">{{ session('success') }}</div>
            @endif
            @if($errors->any())
                <div class="flash flash-error">
                    <strong>Periksa kembali.</strong>
                    <ul>
                        @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                    </ul>
                </div>
            @endif
            @yield('content')
        </main>
    @endauth

    <script>
        document.querySelectorAll('[data-sidebar-toggle]').forEach((button) => {
            button.addEventListener('click', () => document.body.classList.toggle('sidebar-open'));
        });
    </script>
</body>
</html>
