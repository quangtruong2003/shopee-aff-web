<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#fafaf9" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#181716" media="(prefers-color-scheme: dark)">
    <title>@yield('title') | {{ config('seo.site_name', 'Mua Sắm Hoàn Tiền') }}</title>
    @php($cspNonce = \Illuminate\Support\Facades\Vite::cspNonce())
    <style @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
        :root {
            color-scheme: light;
            --bg: #fafaf9;
            --card: #fffffe;
            --ink: #1c1917;
            --muted: #57534e;
            --border: #e7e5e4;
            --border-strong: #d6d3d1;
            --surface-hover: #f5f5f4;
            --primary: #d13d22;
            --primary-hover: #b8321c;
            --primary-ink: #fffdfa;
            --accent-bg: #fff1eb;
            --accent-border: #f3d4c8;
            --accent-ink: #9a301d;
            --ring: #be3a23;
            --shadow: 0 1px 3px rgb(28 25 23 / .06);
        }
        @media (prefers-color-scheme: dark) {
            :root {
                color-scheme: dark;
                --bg: #181716;
                --card: #232220;
                --ink: #faf8f6;
                --muted: #c6c1bc;
                --border: #44403c;
                --border-strong: #57534e;
                --surface-hover: #302e2c;
                --primary: #d13d22;
                --primary-hover: #b8321c;
                --primary-ink: #fffdfa;
                --accent-bg: #452b23;
                --accent-border: #6b3d30;
                --accent-ink: #ffb39e;
                --ring: #ffa58b;
                --shadow: 0 2px 8px rgb(0 0 0 / .32);
            }
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100dvh;
            display: grid;
            place-items: center;
            padding: 20px;
            background: var(--bg);
            color: var(--ink);
            font-family: "Be Vietnam Pro", system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        main {
            width: min(100%, 560px);
            display: grid;
            justify-items: center;
            gap: 12px;
            padding: clamp(24px, 5vw, 40px) clamp(18px, 5vw, 32px);
            border: 1px solid var(--border);
            border-radius: 16px;
            background: var(--card);
            box-shadow: var(--shadow);
            text-align: center;
        }
        .art {
            display: block;
            width: 120px;
            max-width: 42vw;
            height: auto;
        }
        .code {
            display: inline-flex;
            align-items: center;
            min-height: 28px;
            padding: 3px 12px;
            border: 1px solid var(--accent-border);
            border-radius: 9999px;
            background: var(--accent-bg);
            color: var(--accent-ink);
            font-size: .78rem;
            font-weight: 650;
            font-variant-numeric: tabular-nums;
        }
        h1 {
            margin: 0;
            font-size: clamp(1.45rem, 4vw, 1.9rem);
            line-height: 1.25;
            letter-spacing: -.03em;
            text-wrap: balance;
        }
        p {
            max-width: 46ch;
            margin: 0;
            font-size: .9375rem;
            line-height: 1.65;
            color: var(--muted);
            text-wrap: pretty;
        }
        .actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 10px;
            margin-top: 8px;
        }
        @media (max-width: 359px) {
            .art { width: 100px; }
            .actions { width: 100%; flex-direction: column; align-items: stretch; }
        }
        .btn {
            display: inline-flex;
            min-height: 44px;
            align-items: center;
            justify-content: center;
            padding: 0 18px;
            border: 1px solid var(--border-strong);
            border-radius: 10px;
            background: var(--card);
            color: var(--ink);
            font-size: .875rem;
            font-weight: 650;
            text-decoration: none;
            transition: background-color 140ms ease, border-color 140ms ease, transform 140ms cubic-bezier(0.23, 1, 0.32, 1);
        }
        .btn.primary {
            border-color: var(--primary);
            background: var(--primary);
            color: var(--primary-ink);
        }
        .btn:focus-visible {
            outline: 2px solid var(--ring);
            outline-offset: 2px;
        }
        @media (hover: hover) and (pointer: fine) {
            .btn:hover { background: var(--surface-hover); }
            .btn.primary:hover { background: var(--primary-hover); border-color: var(--primary-hover); }
        }
        @media (prefers-reduced-motion: no-preference) {
            .btn:active { transform: scale(.97); }
        }
        @media (prefers-reduced-motion: reduce) {
            .btn { transition: none; }
        }
    </style>
</head>
<body>
    <main aria-labelledby="error-heading">
        <img class="art" src="/brand/empty-state.webp" srcset="/brand/empty-state-sm.webp 160w, /brand/empty-state.webp 320w" sizes="120px" width="320" height="320" alt="" decoding="async">
        @hasSection('code')
            <span class="code">Lỗi @yield('code')</span>
        @endif
        <h1 id="error-heading">@yield('heading')</h1>
        <p>@yield('message')</p>
        <div class="actions">
            <a class="btn primary" href="/">Về trang chủ</a>
            <a class="btn" href="/lien-he">Liên hệ hỗ trợ</a>
        </div>
    </main>
</body>
</html>
