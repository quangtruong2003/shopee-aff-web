@extends('layouts.app')
@section('title', 'Xác nhận Telegram | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))
@section('content')
@php
    $authenticated = (bool) ($isAuthenticated ?? auth()->check());
    $handle = ! empty($username) ? '@'.ltrim((string) $username, '@') : null;
@endphp
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Xác nhận Telegram" :description="$authenticated ? 'Xác nhận danh tính bằng tài khoản Telegram đã liên kết.' : 'Chỉ tiếp tục nếu đây là tài khoản bạn muốn sử dụng.'" />
    <div class="auth-notice flex items-center gap-3">
        <x-provider-logo provider="telegram" />
        <div class="min-w-0">
            <strong class="block truncate">{{ $name ?: 'Tài khoản Telegram' }}</strong>
            @if($handle)<span class="field-hint block truncate">{{ $handle }}</span>@endif
        </div>
    </div>
    <form method="POST" action="{{ $action }}" class="commerce-form" data-auth-form data-loading-label="Đang xác nhận…">
        @csrf
        @isset($intent)<input type="hidden" name="intent" value="{{ $intent }}">@endisset
        <button class="btn btn-primary w-full" type="submit">{{ $authenticated ? 'Xác nhận danh tính' : 'Tiếp tục với Telegram' }}</button>
    </form>
    @unless($authenticated)
        <p class="field-hint text-center">Bằng cách bấm “Tiếp tục với Telegram”, bạn đồng ý với <a class="text-link" href="{{ route('seo.terms') }}">Điều khoản sử dụng</a> và xác nhận đã đọc <a class="text-link" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a>.</p>
    @endunless
    <p class="auth-switch"><a class="text-link" href="{{ $authenticated ? route('profile.edit') : route('login') }}">Hủy và quay lại</a></p>
</section>
@endsection
