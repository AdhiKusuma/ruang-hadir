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
                        <a class="tab admin-tab {{ request()->routeIs('admin.assignments*') ? 'is-active' : '' }}" href="{{ route('admin.assignments') }}">Penempatan</a>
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
                            <a class="{{ request()->routeIs('admin.assignments*') ? 'is-active' : '' }}" href="{{ route('admin.assignments') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3"/><path d="M3.5 19a5.5 5.5 0 0 1 11 0M16 5.5a2.5 2.5 0 0 1 0 5M16 14a4.5 4.5 0 0 1 4.5 5"/></svg>
                                <span><b>Penempatan</b><small>Atur kantor dan siapkan jabatan pegawai</small></span>
                            </a>
                            <a class="{{ request()->routeIs('admin.reports') ? 'is-active' : '' }}" href="{{ route('admin.reports') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19V5M4 19h16M8 16v-3M12 16V8M16 16v-6"/></svg>
                                <span><b>Monitoring kantor</b><small>Pantau koordinat dan status lokasi</small></span>
                            </a>
                            <a class="{{ request()->routeIs('admin.offices*') ? 'is-active' : '' }}" href="{{ route('admin.offices') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s7-6.2 7-11.5a7 7 0 1 0-14 0C5 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                                <span><b>Kantor &amp; radius</b><small>Atur titik kantor dan radius absensi</small></span>
                            </a>
                            <a class="{{ request()->routeIs('admin.imports.*') ? 'is-active' : '' }}" href="{{ route('admin.imports.create') }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 20h14"/></svg>
                                <span><b>Import data</b><small>Kelola data absensi, pengajuan, dan kantor</small></span>
                            </a>
                        </nav>
                    </div>
                </div>
            @endif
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

        const closeSelectMenus = (except = null) => {
            document.querySelectorAll('.select-control.is-open').forEach((control) => {
                if (control !== except) {
                    control.classList.remove('is-open');
                    control.querySelector('.select-trigger')?.setAttribute('aria-expanded', 'false');
                    const menu = control.querySelector('.select-menu');
                    if (menu) menu.hidden = true;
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
            menu.setAttribute('role', 'listbox');
            menu.hidden = true;

            select.classList.add('select-native');
            select.parentNode.insertBefore(control, select);
            control.append(select, trigger, menu);

            const syncSelected = () => {
                const selected = select.options[select.selectedIndex];
                trigger.textContent = selected?.textContent?.trim() || 'Pilih opsi';
                menu.querySelectorAll('.select-option').forEach((option) => {
                    option.setAttribute('aria-selected', String(option.dataset.value === select.value));
                });
            };

            Array.from(select.options).forEach((option) => {
                const item = document.createElement('button');
                item.type = 'button';
                item.className = 'select-option';
                item.setAttribute('role', 'option');
                item.dataset.value = option.value;
                item.textContent = option.textContent?.trim() || '';
                item.addEventListener('click', () => {
                    select.value = option.value;
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                    syncSelected();
                    control.classList.remove('is-open');
                    trigger.setAttribute('aria-expanded', 'false');
                    menu.hidden = true;
                    trigger.focus();
                });
                menu.appendChild(item);
            });

            trigger.addEventListener('click', (event) => {
                event.stopPropagation();
                const open = !control.classList.contains('is-open');
                closeSelectMenus(control);
                control.classList.toggle('is-open', open);
                trigger.setAttribute('aria-expanded', String(open));
                menu.hidden = !open;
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
            select.addEventListener('change', syncSelected);
            syncSelected();
        });

        document.addEventListener('click', (event) => {
            if (!event.target.closest('.select-control')) closeSelectMenus();
        });

        document.querySelectorAll('form').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (event.defaultPrevented) return;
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
</body>
</html>
