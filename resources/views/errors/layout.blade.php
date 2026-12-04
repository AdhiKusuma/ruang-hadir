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
        .page { min-height: 100vh; display: grid; place-items: center; padding: 32px 20px; }
        .card {
            width: min(100%, 560px);
            padding: 44px;
            border: 1px solid rgba(32, 32, 35, .07);
            border-radius: 28px;
            background: #fff;
            box-shadow: 0 24px 70px rgba(32, 32, 35, .09);
            text-align: center;
        }
        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: #202023;
            font-size: 18px;
            font-weight: 700;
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
            margin-top: 52px;
            color: #77777f;
            font-size: 14px;
            font-weight: 700;
            letter-spacing: .18em;
        }
        h1 {
            margin: 14px 0 0;
            font-size: clamp(30px, 5vw, 42px);
            line-height: 1.08;
            letter-spacing: -.045em;
        }
        p {
            max-width: 420px;
            margin: 18px auto 0;
            color: #77777f;
            font-size: 16px;
            line-height: 1.6;
        }
        .actions { display: flex; justify-content: center; gap: 12px; margin-top: 32px; }
        .button {
            min-height: 48px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0 22px;
            border: 1px solid #dedee3;
            border-radius: 999px;
            color: #202023;
            background: #fff;
            font: inherit;
            font-size: 15px;
            font-weight: 650;
            text-decoration: none;
            cursor: pointer;
            transition: background .18s ease, border-color .18s ease, transform .18s ease;
        }
        .button:hover { background: #f7f7f8; border-color: #c9c9d0; }
        .button:active { transform: translateY(1px); }
        .button.primary { border-color: #202023; color: #fff; background: #202023; }
        .button.primary:hover { background: #343438; border-color: #343438; }
        html[data-theme="dark"] { color: #f3f3f5; background: #111217; }
        html[data-theme="dark"] body { background: #111217; }
        html[data-theme="dark"] .card { border-color: #383a43; background: #202127; box-shadow: 0 24px 70px rgba(0, 0, 0, .25); }
        html[data-theme="dark"] .brand { color: #f3f3f5; }
        html[data-theme="dark"] .brand-mark { border-color: #f3f3f5; }
        html[data-theme="dark"] .brand-mark::after { background: #f3f3f5; }
        html[data-theme="dark"] .code,
        html[data-theme="dark"] p { color: #a4a6af; }
        html[data-theme="dark"] .button { border-color: #454751; color: #f3f3f5; background: #292b32; }
        html[data-theme="dark"] .button:hover { background: #383a43; }
        html[data-theme="dark"] .button.primary { border-color: #f3f3f5; color: #17181c; background: #f3f3f5; }
        @media (max-width: 520px) {
            .card { padding: 34px 22px; border-radius: 24px; }
            .code { margin-top: 42px; }
            .actions { flex-direction: column-reverse; }
            .button { width: 100%; }
        }
    </style>
</head>
<body>
    <main class="page">
        <section class="card" aria-labelledby="page-title">
            <a class="brand" href="{{ url('/login') }}" aria-label="Ruang Hadir">
                <span class="brand-mark" aria-hidden="true"></span>
                <span>Ruang Hadir</span>
            </a>

            <div class="code">@yield('code', 'ERROR') · @yield('eyebrow', 'TERJADI GANGGUAN')</div>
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
