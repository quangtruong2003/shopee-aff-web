@extends('layouts.app')
@section('title', 'Tài khoản | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))
@section('content')
<div class="account-screen sp-account-page stone-settings" data-profile-root data-bank-url="{{ route('profile.bank') }}">
    <header class="order-page-heading"><div><h1 class="page-title">Tài khoản</h1><p class="page-description mt-2">Quản lý thông tin cá nhân, bảo mật và tài khoản nhận tiền.</p></div></header>
    <div data-profile-notice role="status" hidden class="settings-notice"></div>
    <div data-profile-region>@include('profile._workspace')</div>
    <template data-profile-loading><x-profile-loading /></template>
</div>
@endsection
