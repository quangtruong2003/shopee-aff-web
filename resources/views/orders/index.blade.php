@extends('layouts.app')

@section('title', 'Đơn hàng hoàn tiền | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))

@section('content')
<div class="account-screen sp-account-page order-history" data-order-root data-order-auto-refresh="90000">
    <header class="order-page-heading">
        <div><h1 class="page-title">Đơn hàng</h1><p class="page-description mt-2">Theo dõi trạng thái và tiền hoàn từ các đơn mua sắm.</p></div>
        <div class="account-heading-aside">
            <button type="button" class="btn btn-secondary" data-order-support><x-ui-icon name="help" /> Báo thiếu đơn</button>
            <img src="{{ \App\Support\PublicAsset::url('brand/orders.webp') }}"
                srcset="{{ \App\Support\PublicAsset::url('brand/orders-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/orders.webp') }} 540w"
                sizes="(max-width: 639px) 88px, 108px" width="540" height="270" alt="" decoding="async" fetchpriority="high" class="account-heading-art">
        </div>
    </header>
    <section class="sp-orders-board" data-ajax-container="orders" data-sync-url="true" aria-label="Lịch sử đơn hàng">
        <div data-ajax-content>@include('orders._content')</div>
    </section>
    <dialog class="order-detail-panel" data-order-dialog aria-labelledby="order-detail-title">
        <header class="order-panel-head"><h2 id="order-detail-title">Chi tiết đơn hàng</h2><button type="button" class="btn btn-ghost btn-icon" data-order-close aria-label="Đóng"><x-ui-icon name="close" /></button></header>
        <div data-order-detail-body></div>
    </dialog>
    <dialog class="order-support-dialog" data-order-support-dialog aria-labelledby="order-support-title">
        <header class="order-panel-head"><h2 id="order-support-title">Báo thiếu đơn</h2><button type="button" class="btn btn-ghost btn-icon" data-order-close aria-label="Đóng"><x-ui-icon name="close" /></button></header>
        <div class="order-support-body">
            <p>Đơn hàng có thể chưa xuất hiện vì sàn chưa gửi báo cáo ghi nhận. Nếu cần kiểm tra, hãy chuẩn bị:</p>
            <ul><li>Mã đơn hàng mua sắm</li><li>Ngày đặt hàng</li><li>Link hoàn tiền đã sử dụng</li><li>Ảnh chụp đơn hàng (che thông tin cá nhân không cần thiết)</li></ul>
            <p class="field-hint">Không cung cấp mật khẩu, OTP hoặc thông tin đăng nhập ngân hàng.</p>
            @if($supportUrl)<a href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-primary">Liên hệ hỗ trợ <x-ui-icon name="external" /></a>@else<a href="{{ route('seo.contact') }}" class="btn btn-primary">Liên hệ hỗ trợ <x-ui-icon name="arrow" /></a>@endif
        </div>
    </dialog>
</div>
@endsection
