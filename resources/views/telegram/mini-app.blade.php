<!doctype html>
<html lang="vi" class="mini-app-root">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Hoàn tiền Shopee</title>
    @if ($enabled)
        <script src="https://telegram.org/js/telegram-web-app.js"></script>
    @endif
    @vite(['resources/css/telegram-mini-app.css', 'resources/js/telegram-mini-app.tsx'])
</head>
<body>
    <div id="telegram-mini-app" data-enabled="{{ $enabled ? 'true' : 'false' }}">
        <main class="mini-state" aria-live="polite">Đang mở ứng dụng…</main>
    </div>
    <noscript>Vui lòng bật JavaScript và mở ứng dụng từ Telegram.</noscript>
</body>
</html>
