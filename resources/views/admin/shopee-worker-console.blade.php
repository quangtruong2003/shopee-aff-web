<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="theme-color" content="#fafaf9" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#181716" media="(prefers-color-scheme: dark)">
    <title>Đăng nhập Shopee trên LG</title>
    @vite('resources/js/lg-console.js')
    @php($cspNonce = \Illuminate\Support\Facades\Vite::cspNonce())
    <style @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
        :root {
            color-scheme: light dark;
            --wc-bg: #fafaf9;
            --wc-surface: #fffffe;
            --wc-subtle: #f5f5f4;
            --wc-ink: #1c1917;
            --wc-muted: #57534e;
            --wc-border: #e7e5e4;
            --wc-border-strong: #d6d3d1;
            --wc-primary: #d13d22;
            --wc-primary-hover: #b8321c;
            --wc-primary-ink: #fffdfa;
            --wc-ring: #d13d22;
            --wc-screen-bg: #181716;
            --wc-ease: cubic-bezier(0.23, 1, 0.32, 1);
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --wc-bg: #181716;
                --wc-surface: #232220;
                --wc-subtle: #302e2c;
                --wc-ink: #faf8f6;
                --wc-muted: #c6c1bc;
                --wc-border: rgba(250, 248, 246, 0.12);
                --wc-border-strong: #44403c;
                --wc-primary: #d13d22;
                --wc-primary-hover: #b8321c;
                --wc-ring: #ff8668;
                --wc-screen-bg: #100f0e;
            }
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100dvh;
            font-family: "Be Vietnam Pro", ui-sans-serif, system-ui, -apple-system, sans-serif;
            background-color: var(--wc-bg);
            color: var(--wc-ink);
            -webkit-font-smoothing: antialiased;
        }

        .wc-header {
            position: sticky;
            top: 0;
            z-index: 10;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 0.75rem 1.25rem;
            padding: 0.875rem clamp(1rem, 3vw, 1.75rem);
            background-color: var(--wc-surface);
            border-bottom: 1px solid var(--wc-border);
        }

        .wc-title-group {
            min-width: 0;
        }

        .wc-title {
            margin: 0 0 0.2rem;
            font-size: 1.0625rem;
            font-weight: 700;
            letter-spacing: -0.015em;
            line-height: 1.3;
        }

        .wc-subtitle {
            margin: 0;
            font-size: 0.84rem;
            color: var(--wc-muted);
            line-height: 1.45;
        }

        .wc-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.55rem;
        }

        .wc-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 2.75rem;
            padding: 0.5rem 0.95rem;
            border-radius: 0.625rem;
            border: 1px solid var(--wc-border-strong);
            background-color: var(--wc-surface);
            color: var(--wc-ink);
            font: inherit;
            font-size: 0.875rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: background-color 140ms var(--wc-ease), border-color 140ms var(--wc-ease), transform 140ms var(--wc-ease);
        }

        .wc-btn--primary {
            border-color: var(--wc-primary);
            background-color: var(--wc-primary);
            color: var(--wc-primary-ink);
        }

        @media (hover: hover) {
            .wc-btn:hover {
                background-color: var(--wc-subtle);
            }

            .wc-btn--primary:hover {
                border-color: var(--wc-primary-hover);
                background-color: var(--wc-primary-hover);
            }
        }

        .wc-btn:active {
            transform: scale(0.98);
        }

        .wc-btn:focus-visible {
            outline: 2px solid var(--wc-ring);
            outline-offset: 2px;
        }

        .wc-main {
            max-width: 74rem;
            margin: 0 auto;
            padding: 1.125rem clamp(1rem, 3vw, 1.75rem) 1.75rem;
            display: flex;
            flex-direction: column;
            gap: 0.875rem;
        }

        .wc-status {
            margin: 0;
            padding: 0.7rem 0.95rem;
            border: 1px solid var(--wc-border);
            border-radius: 0.625rem;
            background-color: var(--wc-surface);
            color: var(--wc-ink);
            font-size: 0.875rem;
            font-weight: 500;
            line-height: 1.5;
        }

        .wc-screen {
            width: 100%;
            height: min(74dvh, 800px);
            min-height: 320px;
            background-color: var(--wc-screen-bg);
            border: 1px solid var(--wc-border-strong);
            border-radius: 0.75rem;
            overflow: hidden;
        }

        .wc-main:not([data-session-state="connected"]) .wc-screen { display: none; }
        .wc-main:not([data-session-state="connected"]) > .wc-note { display: none; }
        .wc-status { display: grid; gap: 0.25rem; }
        .wc-status strong { font-size: 1rem; }
        .wc-status span { color: var(--wc-muted); }
        .wc-recovery { padding: .85rem .95rem; border-inline-start: 3px solid var(--wc-border-strong); }
        .wc-recovery strong { display: block; font-size: .9rem; margin-bottom: .35rem; }
        .wc-main:not(:is([data-session-state="disconnected"], [data-session-state="failed"])) .wc-recovery { display: none; }

        .wc-note {
            margin: 0;
            font-size: 0.84rem;
            color: var(--wc-muted);
            line-height: 1.55;
            max-width: 72ch;
        }

        @media (max-width: 640px) {
            .wc-actions {
                width: 100%;
            }

            .wc-btn {
                flex: 1 1 auto;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .wc-btn {
                transition: none;
            }

            .wc-btn:active {
                transform: none;
            }
        }
    </style>
</head>
<body>
<header class="wc-header">
    <div class="wc-title-group">
        <h1 class="wc-title">Đăng nhập Shopee trên LG</h1>
        <p class="wc-subtitle">Trình duyệt đang chạy trên máy chủ, không phải trên máy của anh.</p>
    </div>
    <div class="wc-actions">
        <button id="retry" type="button" class="wc-btn wc-btn--primary">Kết nối lại</button>
        <a href="/admin/shopee-browser-worker" class="wc-btn">Về quản lý Worker</a>
    </div>
</header>
<main class="wc-main" data-session-state="connecting">
    <div class="wc-status" role="status" aria-live="polite" aria-atomic="true">
        <strong id="state-title">Đang kết nối</strong>
        <span id="status">Đang chờ màn hình từ LG…</span>
    </div>
    <div class="wc-recovery"><strong>Bước tiếp theo</strong><p class="wc-note">Nếu chưa đăng nhập xong, chọn <b>Kết nối lại</b>. Nếu đã hoàn tất, về quản lý Worker để kiểm tra trạng thái phiên.</p></div>
    <div id="screen" class="wc-screen" aria-label="Trình duyệt Shopee trên LG"></div>
    <p class="wc-note">Đăng nhập trực tiếp trên trang Shopee. Màn hình sẽ tự ngắt khi worker nhận diện được phiên đăng nhập. Không cần AnyDesk hay nhập cookie. Nếu cần thêm thời gian, chọn Kết nối lại.</p>
</main>
</body>
</html>
