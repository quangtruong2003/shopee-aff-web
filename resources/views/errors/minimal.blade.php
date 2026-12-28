<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') | {{ config('seo.site_name', 'Hoàn Tiền Mua Sắm') }}</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; background: #fafaf9; color: #1c1917; font-family: "Be Vietnam Pro", system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { width: min(100%, 520px); display: grid; gap: 14px; padding: 28px; border: 1px solid #e7e5e4; border-radius: 12px; background: #fffffe; }
        .brand { margin: 0; color: #d13d22; font-weight: 700; }
        h1 { margin: 0; font-size: 1.5rem; line-height: 1.3; }
        p { margin: 0; line-height: 1.6; color: #57534e; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }
        .btn { display: inline-flex; min-height: 44px; align-items: center; justify-content: center; padding: 0 16px; border: 1px solid #e7e5e4; border-radius: 8px; color: inherit; font-weight: 600; text-decoration: none; }
        .btn.primary { border-color: #d13d22; background: #d13d22; color: #fffdfa; }
    </style>
</head>
<body>
    <main>
        <p class="brand">{{ config('seo.site_name', 'Hoàn Tiền Mua Sắm') }}</p>
        <h1>@yield('heading')</h1>
        <p>@yield('message')</p>
        <div class="actions">
            <a class="btn primary" href="/">Về trang chủ</a>
            <a class="btn" href="/lien-he">Liên hệ hỗ trợ</a>
        </div>
    </main>
</body>
</html>
