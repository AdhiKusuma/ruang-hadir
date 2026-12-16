@php
    $runtimeSettings = [];
    try {
        $runtimeSettings = \App\Models\Setting::query()
            ->whereIn('key', ['theme_colors', 'sidebar_colors', 'login_colors'])
            ->pluck('value', 'key')
            ->all();
    } catch (\Throwable) {
        // Keep the default Ruang Hadir palette available during first install.
    }

    $runtimeColors = static function ($value, array $fallback): array {
        $decoded = is_string($value) ? json_decode($value, true) : null;
        $colors = is_array($decoded) ? array_values(array_filter($decoded, static fn ($color) => is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color))) : [];

        return $colors ?: $fallback;
    };
    $runtimeGradient = static fn (array $colors): string => count($colors) > 1
        ? 'linear-gradient(135deg, '.implode(', ', $colors).')'
        : $colors[0];
    $runtimeForeground = static function (string $color): string {
        $hex = ltrim($color, '#');
        $red = hexdec(substr($hex, 0, 2));
        $green = hexdec(substr($hex, 2, 2));
        $blue = hexdec(substr($hex, 4, 2));
        $luminance = (($red * 299) + ($green * 587) + ($blue * 114)) / 1000;

        return $luminance > 155 ? '#17233d' : '#ffffff';
    };
    $runtimeThemeColors = $runtimeColors($runtimeSettings['theme_colors'] ?? null, ['#202022']);
    $runtimeSidebarColors = $runtimeColors($runtimeSettings['sidebar_colors'] ?? null, ['#ffffff']);
    $runtimeLoginColors = $runtimeColors($runtimeSettings['login_colors'] ?? null, ['#f5f5f7', '#ffffff', '#eef4f7']);
    $runtimeThemePrimary = $runtimeThemeColors[0];
    $runtimeThemeFill = $runtimeGradient($runtimeThemeColors);
    $runtimeSidebarFill = $runtimeGradient($runtimeSidebarColors);
    $runtimeLoginFill = $runtimeGradient($runtimeLoginColors);
    $runtimeThemeForeground = $runtimeForeground($runtimeThemePrimary);
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Ruang Hadir' }}</title>
    <script>
        (() => {
            let savedTheme;
            try { savedTheme = localStorage.getItem('ruang-hadir-theme'); } catch (_) {}
            const theme = savedTheme === 'dark' || savedTheme === 'light'
                ? savedTheme
                : (window.matchMedia?.('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
            document.documentElement.dataset.theme = theme;
            document.documentElement.style.colorScheme = theme;
        })();
    </script>
    <link rel="stylesheet" href="{{ asset('app.css') }}?v={{ filemtime(public_path('app.css')) }}">
    <style id="runtime-appearance">
        :root {
            --rh-theme-primary: {{ $runtimeThemePrimary }};
            --rh-theme-fill: {{ $runtimeThemeFill }};
            --rh-theme-foreground: {{ $runtimeThemeForeground }};
            --rh-sidebar-fill: {{ $runtimeSidebarFill }};
            --rh-login-fill: {{ $runtimeLoginFill }};
        }
    </style>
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
                        @php
                            $globalAdmin = auth()->user()->hasGlobalAdminAccess();
                            $attendanceNavActive = request()->routeIs('admin.dashboard', 'admin.attendance', 'admin.approvals');
                            $peopleNavActive = request()->routeIs('admin.employees', 'admin.offices*');
                            $adminNavActive = request()->routeIs('admin.imports.*', 'admin.audit-logs', 'admin.users*', 'admin.settings*', 'admin.schedules', 'admin.holidays.*', 'admin.leave-types*', 'admin.documents*', 'admin.announcements.*', 'admin.claims', 'admin.overtime');
                        @endphp
                        <div class="admin-nav-group {{ $attendanceNavActive ? 'is-active' : '' }}" data-admin-nav-group>
                            <button class="admin-nav-group-toggle" type="button" aria-expanded="false" aria-haspopup="menu">Kehadiran <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m7 9 5 5 5-5"/></svg></button>
                            <div class="admin-nav-group-menu" role="menu">
                                <a class="admin-nav-group-link {{ request()->routeIs('admin.dashboard') ? 'is-active' : '' }}" href="{{ route('admin.dashboard') }}" role="menuitem"><span>Ringkasan</span><small>Ikhtisar kehadiran hari ini</small></a>
                                <a class="admin-nav-group-link {{ request()->routeIs('admin.attendance') ? 'is-active' : '' }}" href="{{ route('admin.attendance') }}" role="menuitem"><span>Laporan kehadiran</span><small>Filter, detail, dan ekspor</small></a>
                                <a class="admin-nav-group-link {{ request()->routeIs('admin.approvals') ? 'is-active' : '' }}" href="{{ route('admin.approvals') }}" role="menuitem"><span>Persetujuan <b class="nav-count">{{ $pendingCount ?? 0 }}</b></span><small>Periksa pengajuan pegawai</small></a>
                            </div>
                        </div>
                        <div class="admin-nav-group {{ $peopleNavActive ? 'is-active' : '' }}" data-admin-nav-group>
                            <button class="admin-nav-group-toggle" type="button" aria-expanded="false" aria-haspopup="menu">Pegawai &amp; lokasi <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m7 9 5 5 5-5"/></svg></button>
                            <div class="admin-nav-group-menu" role="menu">
                                <a class="admin-nav-group-link {{ request()->routeIs('admin.employees') ? 'is-active' : '' }}" href="{{ route('admin.employees') }}" role="menuitem"><span>Pegawai</span><small>Daftar dan status kehadiran</small></a>
                                @if($globalAdmin)<a class="admin-nav-group-link {{ request()->routeIs('admin.offices*') ? 'is-active' : '' }}" href="{{ route('admin.offices') }}" role="menuitem"><span>Kantor &amp; radius</span><small>Kelola titik dan radius absensi</small></a>@endif
                            </div>
                        </div>
                        <div class="admin-nav-group {{ $adminNavActive ? 'is-active' : '' }}" data-admin-nav-group>
                            <button class="admin-nav-group-toggle" type="button" aria-expanded="false" aria-haspopup="menu">Administrasi <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m7 9 5 5 5-5"/></svg></button>
                            <div class="admin-nav-group-menu" role="menu">
                                @if($globalAdmin)<a class="admin-nav-group-link {{ request()->routeIs('admin.imports.*') ? 'is-active' : '' }}" href="{{ route('admin.imports.create') }}" role="menuitem"><span>Import &amp; Export Data</span><small>Masukkan atau keluarkan data</small></a>
                                <a class="admin-nav-group-link {{ request()->routeIs('admin.schedules', 'admin.holidays.*') ? 'is-active' : '' }}" href="{{ route('admin.schedules') }}" role="menuitem"><span>Jadwal kerja</span><small>Atur jam kerja dan hari libur</small></a>@endif
                                @if($globalAdmin)<a class="admin-nav-group-link {{ request()->routeIs('admin.settings*') ? 'is-active' : '' }}" href="{{ route('admin.settings') }}" role="menuitem"><span>Pengaturan aplikasi</span><small>Radius, wajah, dan tampilan</small></a>@endif
                                <a class="admin-nav-group-link {{ request()->routeIs('admin.claims') ? 'is-active' : '' }}" href="{{ route('admin.claims') }}" role="menuitem"><span>Klaim</span><small>Tinjau reimbursement pegawai</small></a>
                                <a class="admin-nav-group-link {{ request()->routeIs('admin.overtime') ? 'is-active' : '' }}" href="{{ route('admin.overtime') }}" role="menuitem"><span>Lembur</span><small>Kelola pengajuan jam tambahan</small></a>
                                @if($globalAdmin)<a class="admin-nav-group-link {{ request()->routeIs('admin.documents*', 'admin.announcements.*') ? 'is-active' : '' }}" href="{{ route('admin.documents') }}" role="menuitem"><span>Dokumen</span><small>Dokumen internal dan pengumuman</small></a>
                                <a class="admin-nav-group-link {{ request()->routeIs('admin.leave-types*') ? 'is-active' : '' }}" href="{{ route('admin.leave-types') }}" role="menuitem"><span>Master pengajuan cuti</span><small>Atur jenis cuti pegawai</small></a>
                                <a class="admin-nav-group-link {{ request()->routeIs('admin.audit-logs') ? 'is-active' : '' }}" href="{{ route('admin.audit-logs') }}" role="menuitem"><span>Audit Logs</span><small>Jejak aktivitas admin</small></a>
                                <a class="admin-nav-group-link {{ request()->routeIs('admin.users*') ? 'is-active' : '' }}" href="{{ route('admin.users') }}" role="menuitem"><span>Manajemen Pengguna</span><small>Kelola akun admin</small></a>@endif
                            </div>
                        </div>
                    @else
                        <a class="tab" data-tab="home" href="{{ route('employee.dashboard') }}#home">Beranda</a>
                        <a class="tab" data-tab="history" href="{{ route('employee.dashboard') }}#history">Riwayat</a>
                        <a class="tab" data-tab="requests" href="{{ route('employee.dashboard') }}#requests">Pengajuan</a>
                    @endif
                </nav>
                <div class="dright">
                    @include('components.theme-switch')
                    @if(auth()->user()->isAdmin())
                        <a class="icon-btn admin-bell" href="{{ route('admin.approvals') }}" aria-label="Buka persetujuan admin" title="Buka persetujuan">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                            @if(($pendingCount ?? 0) > 0)<span class="badge" aria-hidden="true"></span>@endif
                        </a>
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
                        <button class="icon-btn" id="employee-notification-toggle" type="button" aria-label="Notifikasi{{ ($unreadNotificationCount ?? 0) ? ', '.($unreadNotificationCount ?? 0).' belum dibaca' : '' }}" aria-expanded="false" aria-controls="employee-notification-panel" title="Notifikasi">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                            @if(($unreadNotificationCount ?? 0) > 0)<span class="badge" aria-hidden="true"></span>@endif
                        </button>
                        <div class="employee-notification-panel" id="employee-notification-panel" aria-label="Notifikasi pegawai" hidden>
                            <div class="employee-notification-heading"><strong>Notifikasi</strong><small>{{ $unreadNotificationCount ?? 0 }} belum dibaca</small></div>
                            <div class="employee-notification-list">
                                @forelse(($notifications ?? collect()) as $notification)
                                    <form method="post" action="{{ route('employee.notifications.read', ['kind' => $notification['kind'], 'id' => $notification['id']]) }}">
                                        @csrf
                                        <button class="employee-notification-item {{ $notification['read'] ? '' : 'is-unread' }}" type="submit">
                                            <span class="employee-notification-title">{{ $notification['title'] }}</span>
                                            <span class="employee-notification-body">{{ Illuminate\Support\Str::limit($notification['body'], 110) }}</span>
                                            <time>{{ $notification['at']?->locale('id')->diffForHumans() }}</time>
                                        </button>
                                    </form>
                                @empty
                                    <p class="employee-notification-empty">Belum ada notifikasi.</p>
                                @endforelse
                            </div>
                        </div>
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
                    @if($errors->any() && !request()->routeIs('admin.imports.create'))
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
            @if(auth()->user()->isAdmin())
                <nav class="admin-mobile-tabbar" aria-label="Navigasi admin mobile">
                    <a class="{{ request()->routeIs('admin.dashboard') ? 'is-active' : '' }}" href="{{ route('admin.dashboard') }}" @if(request()->routeIs('admin.dashboard')) aria-current="page" @endif>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 13h6V4H4v9Zm10 7h6v-9h-6v9ZM4 20h6v-3H4v3Zm10-12h6V4h-6v4Z"/></svg>
                        <span>Ringkasan</span>
                    </a>
                    <a class="{{ request()->routeIs('admin.employees') ? 'is-active' : '' }}" href="{{ route('admin.employees') }}" @if(request()->routeIs('admin.employees')) aria-current="page" @endif>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3"/><path d="M3.5 19a5.5 5.5 0 0 1 11 0M16 5.5a2.5 2.5 0 0 1 0 5M16 14a4.5 4.5 0 0 1 4.5 5"/></svg>
                        <span>Pegawai</span>
                    </a>
                    <a class="{{ request()->routeIs('admin.approvals') ? 'is-active' : '' }}" href="{{ route('admin.approvals') }}" @if(request()->routeIs('admin.approvals')) aria-current="page" @endif>
                        <span class="admin-mobile-icon-wrap">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="3.5" width="14" height="17" rx="2"/><path d="m8 9 1.5 1.5L12 8M8 14h8M8 17h5"/></svg>
                            @if(($pendingCount ?? 0) > 0)<b class="admin-mobile-nav-count">{{ $pendingCount > 99 ? '99+' : $pendingCount }}</b>@endif
                        </span>
                        <span>Persetujuan</span>
                    </a>
                    <button type="button" data-open-admin-mobile-menu aria-label="Buka menu admin">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
                        <span>Menu</span>
                    </button>
                </nav>
                <div class="admin-mobile-menu" id="admin-mobile-menu" role="dialog" aria-modal="true" aria-labelledby="admin-mobile-menu-title" hidden>
                    <div class="admin-mobile-menu-panel">
                        <div class="admin-mobile-menu-head">
                            <strong id="admin-mobile-menu-title">Menu admin</strong>
                            <button class="icon-btn" type="button" data-close-admin-mobile-menu aria-label="Tutup menu admin">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
                            </button>
                        </div>
                        <nav aria-label="Menu admin lainnya">
                            <a class="{{ request()->routeIs('admin.attendance') ? 'is-active' : '' }}" href="{{ route('admin.attendance') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4v16M5 19h15M9 16v-3M13 16V8M17 16v-6"/></svg>
                                <span><b>Laporan kehadiran</b><small>Filter dan ekspor riwayat absensi</small></span>
                            </a>
                            @if($globalAdmin)<a class="{{ request()->routeIs('admin.offices*') ? 'is-active' : '' }}" href="{{ route('admin.offices') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s7-6.2 7-11.5a7 7 0 1 0-14 0C5 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                                <span><b>Kantor &amp; radius</b><small>Atur titik kantor dan radius absensi</small></span>
                            </a>@endif
                            @if($globalAdmin)<a class="{{ request()->routeIs('admin.imports.*') ? 'is-active' : '' }}" href="{{ route('admin.imports.create') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 20h14"/></svg>
                                <span><b>Import &amp; Export Data</b><small>Kelola data absensi, pengajuan, dan kantor</small></span>
                            </a>
                            <a class="{{ request()->routeIs('admin.schedules', 'admin.holidays.*') ? 'is-active' : '' }}" href="{{ route('admin.schedules') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3 2"/></svg>
                                <span><b>Jadwal kerja</b><small>Atur jam kerja dan hari libur</small></span>
                            </a>
                            <a class="{{ request()->routeIs('admin.settings*') ? 'is-active' : '' }}" href="{{ route('admin.settings') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M2 12h2m16 0h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
                                <span><b>Pengaturan aplikasi</b><small>Radius, wajah, dan tampilan</small></span>
                            </a>@endif
                            <a class="{{ request()->routeIs('admin.claims') ? 'is-active' : '' }}" href="{{ route('admin.claims') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m8 12 2.5 2.5L16 9"/></svg>
                                <span><b>Klaim</b><small>Tinjau reimbursement pegawai</small></span>
                            </a>
                            <a class="{{ request()->routeIs('admin.overtime') ? 'is-active' : '' }}" href="{{ route('admin.overtime') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3 2"/></svg>
                                <span><b>Lembur</b><small>Kelola pengajuan jam tambahan</small></span>
                            </a>
                            @if($globalAdmin)<a class="{{ request()->routeIs('admin.documents*', 'admin.announcements.*') ? 'is-active' : '' }}" href="{{ route('admin.documents') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4h14v16H5zM8 8h8M8 12h8M8 16h5"/></svg>
                                <span><b>Dokumen</b><small>Dokumen internal dan pengumuman</small></span>
                            </a>
                            <a class="{{ request()->routeIs('admin.leave-types*') ? 'is-active' : '' }}" href="{{ route('admin.leave-types') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4M16 3v4M4 10h16M8 14h.01M12 14h.01M16 14h.01"/></svg>
                                <span><b>Master pengajuan cuti</b><small>Atur jenis cuti pegawai</small></span>
                            </a>
                            <a class="{{ request()->routeIs('admin.audit-logs') ? 'is-active' : '' }}" href="{{ route('admin.audit-logs') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 20 6v5c0 5-3.4 8.5-8 10-4.6-1.5-8-5-8-10V6l8-3Z"/><path d="m8.5 12 2.2 2.2 4.8-5"/></svg>
                                <span><b>Audit Logs</b><small>Jejak aktivitas admin</small></span>
                            </a>
                            <a class="{{ request()->routeIs('admin.users*') ? 'is-active' : '' }}" href="{{ route('admin.users') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3"/><path d="M3.5 19a5.5 5.5 0 0 1 11 0M16 5.5a2.5 2.5 0 0 1 0 5M16 14a4.5 4.5 0 0 1 4.5 5"/></svg>
                                <span><b>Manajemen Pengguna</b><small>Kelola akun admin</small></span>
                            </a>@endif
                    </div>
                </div>
            @endif
        </div>
    @else
        <div class="guest-shell">
            @yield('content')
        </div>
    @endif

    @if(request()->is('admin*'))
        <script>
            // An admin page restored from the browser's Back/Forward Cache may
            // contain data from a previous session. Revalidate it server-side.
            window.addEventListener('pageshow', (event) => {
                if (!event.persisted) return;
                document.documentElement.style.visibility = 'hidden';
                window.location.replace(window.location.href);
            }, { once: true });
        </script>
    @endif

    <script>
        const themeButtons = document.querySelectorAll('[data-theme-switch]');
        const syncThemeButtons = () => {
            const dark = document.documentElement.dataset.theme === 'dark';
            themeButtons.forEach((button) => {
                button.setAttribute('aria-checked', String(dark));
                button.setAttribute('aria-label', dark ? 'Mode gelap aktif. Aktifkan mode terang' : 'Mode terang aktif. Aktifkan mode gelap');
                button.title = dark ? 'Aktifkan mode terang' : 'Aktifkan mode gelap';
            });
        };
        syncThemeButtons();
        themeButtons.forEach((button) => button.addEventListener('click', () => {
            const theme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
            document.documentElement.dataset.theme = theme;
            document.documentElement.style.colorScheme = theme;
            try { localStorage.setItem('ruang-hadir-theme', theme); } catch (_) {}
            syncThemeButtons();
        }));

        const accountMenuToggle = document.querySelector('#account-menu-toggle');
        const accountMenu = document.querySelector('#account-menu');
        const notificationToggle = document.querySelector('#employee-notification-toggle');
        const notificationPanel = document.querySelector('#employee-notification-panel');
        notificationToggle?.addEventListener('click', (event) => {
            event.stopPropagation();
            const open = notificationPanel.hidden;
            notificationPanel.hidden = !open;
            notificationToggle.setAttribute('aria-expanded', String(open));
            accountMenu?.classList.remove('open');
            accountMenuToggle?.setAttribute('aria-expanded', 'false');
        });
        accountMenuToggle?.addEventListener('click', (event) => {
            event.stopPropagation();
            const open = accountMenu?.classList.toggle('open') ?? false;
            accountMenuToggle.setAttribute('aria-expanded', String(open));
            if (notificationPanel) notificationPanel.hidden = true;
            notificationToggle?.setAttribute('aria-expanded', 'false');
        });
        document.addEventListener('click', (event) => {
            if (notificationPanel && !notificationPanel.hidden && !notificationPanel.contains(event.target) && !notificationToggle?.contains(event.target)) {
                notificationPanel.hidden = true;
                notificationToggle?.setAttribute('aria-expanded', 'false');
            }
            if (!accountMenu || !accountMenuToggle || accountMenu.contains(event.target) || accountMenuToggle.contains(event.target)) return;
            accountMenu.classList.remove('open');
            accountMenuToggle.setAttribute('aria-expanded', 'false');
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && notificationPanel) {
                notificationPanel.hidden = true;
                notificationToggle?.setAttribute('aria-expanded', 'false');
            }
        });

        const adminMobileMenu = document.querySelector('#admin-mobile-menu');
        const setAdminMobileMenu = (open) => {
            if (!adminMobileMenu) return;
            adminMobileMenu.hidden = !open;
            adminMobileMenu.classList.toggle('is-open', open);
        };
        document.querySelector('[data-open-admin-mobile-menu]')?.addEventListener('click', () => setAdminMobileMenu(true));
        document.querySelector('[data-close-admin-mobile-menu]')?.addEventListener('click', () => setAdminMobileMenu(false));
        adminMobileMenu?.addEventListener('click', (event) => {
            if (event.target === adminMobileMenu) setAdminMobileMenu(false);
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') setAdminMobileMenu(false);
        });

        const closeAdminNavGroups = (except = null) => {
            document.querySelectorAll('[data-admin-nav-group].is-open').forEach((group) => {
                if (group === except) return;
                group.classList.remove('is-open');
                group.querySelector('.admin-nav-group-toggle')?.setAttribute('aria-expanded', 'false');
            });
        };
        document.querySelectorAll('[data-admin-nav-group]').forEach((group) => {
            const toggle = group.querySelector('.admin-nav-group-toggle');
            toggle?.addEventListener('click', (event) => {
                event.stopPropagation();
                const open = !group.classList.contains('is-open');
                closeAdminNavGroups(group);
                group.classList.toggle('is-open', open);
                toggle.setAttribute('aria-expanded', String(open));
            });
        });
        document.addEventListener('click', (event) => {
            if (!event.target.closest('[data-admin-nav-group]')) closeAdminNavGroups();
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') closeAdminNavGroups();
        });

        const restoreSelectMenu = (control, menu) => {
            if (!menu) return;
            if (menu.classList.contains('is-portal')) {
                menu.classList.remove('is-portal', 'is-open-up');
                menu.removeAttribute('style');
                control.appendChild(menu);
            }
            menu.hidden = true;
        };
        const positionSelectMenu = (control) => {
            const trigger = control.querySelector('.select-trigger');
            const menu = control._selectMenu;
            if (!trigger || !menu || menu.hidden || !menu.classList.contains('is-portal')) return;

            const triggerRect = trigger.getBoundingClientRect();
            const gap = 7;
            const viewportPadding = 8;
            const maxHeight = control.querySelector('[data-report-office]') ? 360 : 260;
            const spaceBelow = window.innerHeight - triggerRect.bottom - viewportPadding - gap;
            const spaceAbove = triggerRect.top - viewportPadding - gap;
            const openUp = spaceBelow < 180 && spaceAbove > spaceBelow;
            const availableHeight = Math.max(96, Math.min(maxHeight, openUp ? spaceAbove : spaceBelow));
            const menuHeight = Math.min(menu.scrollHeight, availableHeight);
            const left = Math.min(Math.max(viewportPadding, triggerRect.left), Math.max(viewportPadding, window.innerWidth - triggerRect.width - viewportPadding));
            const top = openUp
                ? Math.max(viewportPadding, triggerRect.top - menuHeight - gap)
                : Math.min(window.innerHeight - menuHeight - viewportPadding, triggerRect.bottom + gap);

            menu.style.top = `${top}px`;
            menu.style.left = `${left}px`;
            menu.style.width = `${triggerRect.width}px`;
            menu.style.maxHeight = `${availableHeight}px`;
            menu.classList.toggle('is-open-up', openUp);
        };
        const portalSelectMenu = (control) => {
            const menu = control._selectMenu;
            if (!menu) return;
            menu.classList.add('is-portal');
            // Modal menus must stay in the dialog's top layer while floating
            // outside the form grid, so opening them never stretches a row.
            (control.closest('dialog') || document.body).appendChild(menu);
            menu.hidden = false;
            positionSelectMenu(control);
        };
        const closeSelectMenus = (except = null) => {
            document.querySelectorAll('.select-control.is-open').forEach((control) => {
                if (control !== except) {
                    control.classList.remove('is-open');
                    control.querySelector('.select-trigger')?.setAttribute('aria-expanded', 'false');
                    restoreSelectMenu(control, control._selectMenu || control.querySelector('.select-menu'));
                }
            });
        };

        document.querySelectorAll('select:not([data-native-select])').forEach((select, index) => {
            if (select.closest('.select-control')) return;

            const control = document.createElement('div');
            control.className = 'select-control';
            const trigger = document.createElement('button');
            trigger.type = 'button';
            trigger.className = 'select-trigger';
            trigger.setAttribute('aria-haspopup', 'listbox');
            trigger.setAttribute('aria-expanded', 'false');
            trigger.setAttribute('aria-controls', `custom-select-menu-${index}`);
            const menu = document.createElement('div');
            menu.id = `custom-select-menu-${index}`;
            menu.className = 'select-menu';
            menu.classList.toggle('is-office-picker', select.hasAttribute('data-report-office'));
            menu.setAttribute('role', 'listbox');
            menu.hidden = true;

            select.classList.add('select-native');
            select.parentNode.insertBefore(control, select);
            control.append(select, trigger, menu);
            control._selectMenu = menu;

            const syncSelected = () => {
                const selected = select.options[select.selectedIndex];
                trigger.textContent = selected?.textContent?.trim() || 'Pilih opsi';
                menu.querySelectorAll('.select-option').forEach((option) => {
                    option.setAttribute('aria-selected', String(option.dataset.value === select.value));
                });
            };
            const updateMenuVisibility = () => {
                const query = menu.querySelector('.select-search')?.value.trim().toLocaleLowerCase('id') || '';
                menu.querySelectorAll('.select-option').forEach((item) => {
                    const option = item._nativeOption;
                    const group = option.parentElement?.tagName === 'OPTGROUP' ? option.parentElement.label : '';
                    item.hidden = option.hidden || option.disabled || (query !== '' && !`${option.textContent} ${group}`.toLocaleLowerCase('id').includes(query));
                });
                menu.querySelectorAll('.select-option-group').forEach((group) => {
                    group.hidden = !group.querySelector('.select-option:not([hidden])');
                });
            };

            if (select.hasAttribute('data-searchable')) {
                const search = document.createElement('input');
                search.type = 'search';
                search.className = 'select-search';
                search.placeholder = 'Cari pilihan...';
                search.setAttribute('aria-label', `Cari ${select.getAttribute('aria-label') || 'pilihan'}`);
                search.addEventListener('click', (event) => event.stopPropagation());
                search.addEventListener('input', updateMenuVisibility);
                menu.appendChild(search);
            }

            const optionsList = document.createElement('div');
            optionsList.className = 'select-options-list';
            menu.appendChild(optionsList);
            const addOption = (option, target) => {
                const item = document.createElement('button');
                item.type = 'button';
                item.className = 'select-option';
                item.setAttribute('role', 'option');
                item.dataset.value = option.value;
                item.textContent = option.textContent?.trim() || '';
                item._nativeOption = option;
                item.addEventListener('click', () => {
                    select.value = option.value;
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                    syncSelected();
                    closeSelectMenus();
                    trigger.focus();
                });
                target.appendChild(item);
            };
            Array.from(select.children).forEach((child) => {
                if (child.tagName === 'OPTGROUP') {
                    const group = document.createElement('div');
                    group.className = 'select-option-group';
                    group.setAttribute('role', 'group');
                    group.setAttribute('aria-label', child.label);
                    const heading = document.createElement('div');
                    heading.className = 'select-group-label';
                    heading.textContent = child.label;
                    group.appendChild(heading);
                    Array.from(child.children).forEach((option) => addOption(option, group));
                    optionsList.appendChild(group);
                } else if (child.tagName === 'OPTION') {
                    addOption(child, optionsList);
                }
            });

            trigger.addEventListener('click', (event) => {
                event.stopPropagation();
                const open = !control.classList.contains('is-open');
                closeSelectMenus(control);
                control.classList.toggle('is-open', open);
                trigger.setAttribute('aria-expanded', String(open));
                if (open) {
                    const search = menu.querySelector('.select-search');
                    if (search) search.value = '';
                    updateMenuVisibility();
                    portalSelectMenu(control);
                    optionsList.scrollTop = 0;
                    search?.focus();
                }
                else restoreSelectMenu(control, menu);
            });
            trigger.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    closeSelectMenus();
                    trigger.focus();
                }
                if ((event.key === 'ArrowDown' || event.key === 'Enter' || event.key === ' ') && menu.hidden) {
                    event.preventDefault();
                    trigger.click();
                    menu.querySelector(`[data-value="${CSS.escape(select.value)}"]`)?.focus();
                }
            });
            select.addEventListener('change', () => { syncSelected(); updateMenuVisibility(); });
            syncSelected();
            updateMenuVisibility();
        });

        document.addEventListener('click', (event) => {
            if (!event.target.closest('.select-control, .select-menu')) closeSelectMenus();
        });
        window.addEventListener('resize', () => {
            document.querySelectorAll('.select-control.is-open').forEach(positionSelectMenu);
        }, { passive: true });
        window.addEventListener('scroll', () => {
            document.querySelectorAll('.select-control.is-open').forEach(positionSelectMenu);
        }, { passive: true, capture: true });

        const dateDisplayInputs = [...document.querySelectorAll('[data-date-display]')];
        const dateDigits = (value) => String(value || '').replace(/\D/g, '').slice(0, 8);
        const formatDateDisplay = (input) => {
            // Preserve day/month/year boundaries when a user edits one part.
            if (input.value.includes('/')) {
                const parts = input.value.trim().split('/');
                if (parts.length === 3 && /^\d{1,2}$/.test(parts[0]) && /^\d{1,2}$/.test(parts[1]) && /^\d{4}$/.test(parts[2])) {
                    input.value = `${parts[0].padStart(2, '0')}/${parts[1].padStart(2, '0')}/${parts[2]}`;
                }
                return;
            }
            const digits = dateDigits(input.value);
            const parts = [digits.slice(0, 2), digits.slice(2, 4), digits.slice(4, 8)].filter(Boolean);
            input.value = parts.join('/');
        };
        const findDateTarget = (input) => {
            const form = input.form;
            const name = input.dataset.dateTarget;
            return [...(form?.elements || [])].find((element) => element.type === 'hidden' && element.name === name);
        };
        const syncDateDisplay = (input) => {
            if (input.disabled) return true;
            const target = findDateTarget(input);
            if (!target) return true;
            const value = input.value.trim();
            if (!value) {
                target.value = '';
                const optional = input.dataset.dateRequired !== 'true';
                input.dataset.invalid = optional ? 'false' : 'true';
                return optional;
            }
            const match = value.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
            if (!match) {
                target.value = '';
                input.dataset.invalid = 'true';
                return false;
            }
            const day = Number(match[1]);
            const month = Number(match[2]);
            const year = Number(match[3]);
            const candidate = new Date(Date.UTC(year, month - 1, day));
            const valid = candidate.getUTCFullYear() === year && candidate.getUTCMonth() === month - 1 && candidate.getUTCDate() === day;
            target.value = valid ? `${match[3]}-${match[2]}-${match[1]}` : '';
            input.dataset.invalid = valid ? 'false' : 'true';
            return valid;
        };
        const findDatePicker = (input) => {
            const form = input.form;
            const name = input.dataset.dateTarget;
            return [...(form?.querySelectorAll('[data-date-picker]') || [])].find((element) => element.dataset.dateTarget === name);
        };
        dateDisplayInputs.forEach((input) => {
            input.dataset.dateRequired = input.hasAttribute('required') ? 'true' : 'false';
            input.removeAttribute('required');
            // Let native text editing preserve the cursor and selection. Format
            // only after editing, instead of moving digits across separators.
            input.addEventListener('input', () => { syncDateDisplay(input); });
            input.addEventListener('blur', () => { formatDateDisplay(input); syncDateDisplay(input); });
            const picker = findDatePicker(input);
            const openButton = input.closest('.ui-date-field')?.querySelector('[data-date-open]');
            picker?.addEventListener('change', () => {
                if (!picker.value) return;
                const [year, month, day] = picker.value.split('-');
                input.value = `${day}/${month}/${year}`;
                syncDateDisplay(input);
            });
            openButton?.addEventListener('click', (event) => {
                event.preventDefault();
                if (!picker) return;
                try {
                    if (typeof picker.showPicker === 'function') picker.showPicker();
                    else picker.click();
                } catch {
                    picker.focus();
                    picker.click();
                }
            });
            syncDateDisplay(input);
        });

        const timeInputs = [...document.querySelectorAll('[data-time-input]')];
        const formatTimeInput = (input) => {
            const digits = String(input.value || '').replace(/\D/g, '').slice(0, 4);
            input.value = digits.length > 2 ? `${digits.slice(0, 2)}:${digits.slice(2)}` : digits;
        };
        const syncTimeInput = (input) => {
            const value = input.value.trim();
            if (!value) {
                input.dataset.invalid = input.required ? 'true' : 'false';
                return !input.required;
            }
            const valid = /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value);
            input.dataset.invalid = valid ? 'false' : 'true';
            return valid;
        };
        timeInputs.forEach((input) => {
            input.addEventListener('input', () => { formatTimeInput(input); syncTimeInput(input); });
            input.addEventListener('blur', () => { formatTimeInput(input); syncTimeInput(input); });
            syncTimeInput(input);
        });

        document.querySelectorAll('form').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (event.defaultPrevented) return;
                const invalidDate = [...form.querySelectorAll('[data-date-display]')].find((input) => !syncDateDisplay(input));
                const invalidTime = [...form.querySelectorAll('[data-time-input]')].find((input) => !syncTimeInput(input));
                if (invalidDate || invalidTime) {
                    event.preventDefault();
                    (invalidDate || invalidTime)?.focus();
                    return;
                }
                if (form.hasAttribute('data-download-form')) return;
                const submit = event.submitter || form.querySelector('button[type="submit"]');
                if (submit && !submit.disabled) {
                    submit.dataset.label = submit.textContent;
                    submit.disabled = true;
                    submit.innerHTML = '<span class="button-spinner" aria-hidden="true"></span> Memproses';
                }
            });
        });
    </script>
@yield('page-scripts')
@if(auth()->user()?->isAdmin())
    @include('admin.partials.attachment-preview')
@endif
</body>
</html>
