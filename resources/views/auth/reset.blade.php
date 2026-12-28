@extends('layouts.app')
@section('title', 'Đặt lại mật khẩu | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Hoàn Tiền Mua Sắm')))
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Đặt lại mật khẩu" description="Tạo mật khẩu mới cho tài khoản của bạn." />
    <x-auth-notice />

    @if (! $valid)
        <p class="auth-notice" data-tone="error" role="alert">Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn. Vui lòng yêu cầu liên kết mới.</p>
    @else
        <form method="POST" action="{{ route('password.update') }}" class="commerce-form" data-auth-form data-loading-label="Đang cập nhật…" data-password-policy='@json(\App\Services\AuthPolicy::COMMON)'>
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <x-auth-field id="reset_email" name="email" label="Email" type="email" autocomplete="username" :value="$email" />
            <x-auth-field id="reset_password" name="password" label="Mật khẩu mới" type="password" autocomplete="new-password" hint="Tối thiểu 8 ký tự." :new-password="true" />
            <x-auth-field id="reset_confirmation" name="password_confirmation" label="Xác nhận mật khẩu" type="password" autocomplete="new-password" />
            <button type="submit" class="btn btn-primary w-full" data-slot="button">Đặt lại mật khẩu</button>
        </form>
    @endif

    <p class="auth-switch"><a href="{{ route('password.request') }}" class="text-link">Yêu cầu liên kết mới</a> · <a href="{{ route('login') }}" class="text-link">Quay lại đăng nhập</a></p>
</section>
@endsection
