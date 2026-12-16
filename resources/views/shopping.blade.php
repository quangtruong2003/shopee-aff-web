@extends('layouts.app')
@section('title', 'Mua sắm của bạn')
@section('content')
    <div class="account-screen sp-account-page">
        <header class="withdrawal-heading">
            <a class="text-link" href="{{ route('converter.index') }}">← Về đổi link</a>
            <h1 class="page-title">Mua sắm của bạn</h1>
            <p class="page-description">Đổi link hoàn tiền, quản lý sản phẩm yêu thích, lịch sử link và voucher Shopee.</p>
        </header>
        <div class="mini-panel-scope" id="web-shopping" data-bulk="{{ \App\Services\TelegramRuntime::enabled('shopping_bulk_enabled') ? 'true' : 'false' }}"></div>
        <noscript><p class="field-hint">Vui lòng bật JavaScript để quản lý mua sắm.</p></noscript>
        @vite(['resources/css/telegram-mini-app.css', 'resources/js/telegram-mini-app.tsx'])
    </div>
@endsection
