@extends('layouts.app')
@section('title', 'Xác minh Google | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))
@section('content')
@php
    $returnUrl = match ($scope) {
        'withdrawal' => route('wallet.form'),
        'bank' => route('profile.edit', ['section' => 'bank']),
        default => route('profile.edit'),
    };
    $returnLabel = match ($scope) {
        'withdrawal' => 'Quay lại trang rút tiền',
        'bank' => 'Quay lại tài khoản ngân hàng',
        default => 'Quay lại tài khoản',
    };
@endphp
<section class="auth-layout stone-auth" aria-labelledby="auth-title" data-google-verification="{{ $scope }}" data-verified="{{ $verified ? 'true' : 'false' }}">
    <div class="auth-status-icon" data-tone="{{ $verified ? 'success' : 'error' }}" aria-hidden="true">
        <x-ui-icon :name="$verified ? 'check' : 'alert'" />
    </div>
    @if($verified)
        <x-auth-heading title="Đã xác minh Google" description="Quay lại tab trước để tiếp tục thao tác." />
    @else
        <x-auth-heading title="Chưa xác minh được Google" description="Quay lại tab trước để thử lại bằng tài khoản Google đã liên kết." />
    @endif
    <button type="button" class="btn btn-primary w-full" data-close-verification>Đóng tab</button>
    <a class="btn btn-secondary w-full" href="{{ $returnUrl }}">{{ $returnLabel }}</a>
    <p class="field-hint text-center">Nếu trình duyệt không tự đóng tab, bạn có thể đóng thủ công hoặc dùng nút quay lại bên trên.</p>
</section>
@endsection
