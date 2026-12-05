<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Terjadi gangguan') · Ruang Hadir</title>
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
    <style>
        :root {
            color-scheme: light;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            color: #202023;
            background: #f5f5f7;
        }

        * { box-sizing: border-box; }
        body { min-height: 100vh; margin: 0; background: #f5f5f7; }
        .page { min-height: 100vh; min-height: 100dvh; display: grid; place-items: center; padding: 24px; }
        .card {
            width: min(100%, 520px);
            padding: clamp(26px, 5vw, 38px);
            border: 1px solid rgba(32, 32, 35, .07);
            border-radius: 26px;
            background: #fff;
            box-shadow: 0 18px 55px rgba(32, 32, 35, .07);
        }
        .card-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
        }
        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: #202023;
            font-size: 16px;
            font-weight: 650;
            letter-spacing: -.02em;
            text-decoration: none;
        }
        .brand-mark {
            position: relative;
            width: 24px;
            height: 24px;
            display: inline-block;
            border: 3px solid #202023;
            border-radius: 50%;
        }
        .brand-mark::after {
            content: "";
            position: absolute;
            inset: 5px;
            border-radius: 50%;
            background: #202023;
        }
        .code {
            margin: 0;
            padding: 7px 10px;
            border: 1px solid #e9e9ed;
            border-radius: 999px;
            color: #77777f;
            background: #f8f8f9;
            font-size: 11px;
            font-weight: 650;
            letter-spacing: .07em;
            white-space: nowrap;
        }
        .status-icon {
            display: grid;
            place-items: center;
            width: 46px;
            height: 46px;
            margin-top: 42px;
            border-radius: 15px;
            color: #45464d;
            background: #f2f2f4;
        }
        .status-icon svg { width: 23px; height: 23px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
        h1 {
            max-width: 430px;
            margin: 20px 0 0;
            font-size: clamp(29px, 5vw, 38px);
            line-height: 1.14;
            letter-spacing: -.04em;
            text-wrap: balance;
        }
        p {
            max-width: 430px;
            margin: 13px 0 0;
            color: #77777f;
            font-size: 15px;
            line-height: 1.55;
        }
        .actions { display: flex; gap: 10px; margin-top: 34px; padding-top: 22px; border-top: 1px solid #eeeeef; }
        .button {
            flex: 1 1 0;
            min-height: 46px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0 22px;
            border: 1px solid #dedee3;
            border-radius: 999px;
            color: #202023;
            background: #fff;
            font: inherit;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: background .18s ease, border-color .18s ease, transform .18s ease;
        }
        .button:hover { background: #f7f7f8; border-color: #c9c9d0; }
        .button:active { transform: translateY(1px); }
        .button.primary { border-color: #202023; color: #fff; background: #202023; }
        .button.primary:hover { background: #343438; border-color: #343438; }
        .button:focus-visible, .brand:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; }
        html[data-theme="dark"] { color: #f3f3f5; background: #111217; }
        html[data-theme="dark"] body { background: #111217; }
        html[data-theme="dark"] .card { border-color: #383a43; background: #202127; box-shadow: 0 24px 70px rgba(0, 0, 0, .25); }
        html[data-theme="dark"] .brand { color: #f3f3f5; }
        html[data-theme="dark"] .brand-mark { border-color: #f3f3f5; }
        html[data-theme="dark"] .brand-mark::after { background: #f3f3f5; }
        html[data-theme="dark"] .code { border-color: #3a3c44; background: #292b32; }
        html[data-theme="dark"] .status-icon { color: #d1d2d7; background: #303139; }
        html[data-theme="dark"] .actions { border-color: #383a43; }
        html[data-theme="dark"] .code,
        html[data-theme="dark"] p { color: #a4a6af; }
        html[data-theme="dark"] .button { border-color: #454751; color: #f3f3f5; background: #292b32; }
        html[data-theme="dark"] .button:hover { background: #383a43; }
        html[data-theme="dark"] .button.primary { border-color: #f3f3f5; color: #17181c; background: #f3f3f5; }
        @media (max-width: 520px) {
            .page { padding: 16px; }
            .card { padding: 26px 22px; border-radius: 22px; }
            .code { font-size: 10px; }
            .status-icon { margin-top: 36px; }
            .actions { flex-direction: column-reverse; }
            .button { flex-basis: auto; width: 100%; }
        }
    </style>
</head>
<body>
    <main class="page">
        <section class="card" aria-labelledby="page-title">
            <div class="card-header">
                <a class="brand" href="{{ url('/login') }}" aria-label="Ruang Hadir">
                    <span class="brand-mark" aria-hidden="true"></span>
                    <span>Ruang Hadir</span>
                </a>
                <div class="code">@yield('code', 'ERROR') · @yield('eyebrow', 'TERJADI GANGGUAN')</div>
            </div>
            <div class="status-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v6M12 17h.01"></path></svg></div>
            <h1 id="page-title">@yield('heading', 'Terjadi gangguan')</h1>
            <p>@yield('message', 'Silakan coba lagi beberapa saat kemudian.')</p>

            <div class="actions">
                @hasSection('secondary_url')
                    <a class="button" href="@yield('secondary_url')">@yield('secondary_label', 'Kembali')</a>
                @endif
                <button class="button primary" type="button" onclick="window.location.reload()">Muat ulang halaman</button>
            </div>
        </section>
    </main>
</body>
</html>
