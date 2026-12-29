@extends('layouts.app')
@section('title', 'Chi tiết đơn hàng #' . $orderId . ' | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))
@section('content')
<div class="account-screen sp-account-page order-history">
    <header class="order-page-heading">
        <div>
            <h1 class="page-title">Chi tiết đơn hàng</h1>
            <p class="page-description mt-2">Theo dõi trạng thái đối soát và tiền hoàn của từng sản phẩm trong đơn.</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('orders.index') }}">Quay lại danh sách</a>
    </header>
    <div class="order-detail-stack">@include('orders._detail')</div>
</div>
@endsection
