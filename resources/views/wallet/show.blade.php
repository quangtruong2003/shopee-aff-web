@extends('layouts.app')
@section('title', $heading . ' | ' . (($appSetting ?? \App\Models\AppSetting::current())->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))
@section('content')
<div class="account-screen sp-account-page finance-wallet" data-wallet-detail-page>
    <header class="order-page-heading"><div><h1 class="page-title">{{ $heading }}</h1></div><a class="btn btn-secondary" href="{{ $backUrl }}">Quay lại ví tiền</a></header>
    <div class="order-detail-stack">@include($partialView, $partialData)</div>
</div>
@endsection
