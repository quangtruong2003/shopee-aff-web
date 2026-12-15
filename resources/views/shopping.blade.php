<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Mua sắm · Hoàn tiền Shopee</title>
    @vite(['resources/css/telegram-mini-app.css', 'resources/js/telegram-mini-app.tsx'])
</head>
<body>
    <main class="mini-content">
        <header class="mini-page-heading"><div><a href="{{ route('converter.index') }}">← Trang chủ</a><h1>Mua sắm của bạn</h1></div></header>
        <div id="web-shopping" data-bulk="{{ \App\Services\TelegramRuntime::enabled('shopping_bulk_enabled') ? 'true' : 'false' }}"></div>
        <noscript>Vui lòng bật JavaScript để quản lý mua sắm.</noscript>
    </main>
</body>
</html>
