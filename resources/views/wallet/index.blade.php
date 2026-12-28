@extends('layouts.app')
@section('title', 'Ví tiền | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Hoàn Tiền Mua Sắm')))
@section('content')
<div class="account-screen sp-account-page finance-wallet" data-wallet-root data-user-id="{{ $user->id }}" data-status-url="{{ route('wallet.status') }}">
    <header class="order-page-heading"><div><h1 class="page-title">Ví tiền</h1><p class="page-description mt-2">Quản lý số dư, giao dịch và rút tiền về ngân hàng.</p></div><button type="button" class="btn btn-ghost" data-wallet-refresh><x-ui-icon name="refresh" /> Làm mới</button></header>
    <div data-wallet-recovery hidden class="account-notice" data-tone="warning" role="status"><span data-wallet-recovery-text>Chưa xác định được kết quả gửi lệnh. Kiểm tra yêu cầu trước khi tạo lệnh khác.</span><button type="button" class="btn btn-secondary" data-wallet-check>Kiểm tra trạng thái</button></div>
    <section data-ajax-container="wallet" data-sync-url="true" aria-label="Ví và hoạt động"><div data-ajax-content>@include('wallet._content')</div></section>
    <dialog class="order-detail-panel wallet-panel" data-wallet-detail-dialog aria-labelledby="wallet-detail-title"><header class="order-panel-head"><h2 id="wallet-detail-title" data-wallet-detail-title>Chi tiết giao dịch</h2><button type="button" class="btn btn-ghost btn-icon" data-wallet-detail-close aria-label="Đóng"><x-ui-icon name="close" /></button></header><div data-wallet-detail-body></div></dialog>
</div>
@endsection
