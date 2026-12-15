@extends('layouts.app')
@section('title', 'Quên mật khẩu | ' . ($appSetting->brand_name ?: config('app.name')))
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Quên mật khẩu?" description="Khôi phục quyền truy cập tài khoản." />
    <x-auth-notice />
    <p class="auth-notice">Hãy đăng nhập bằng Google hoặc Telegram đã liên kết. Nếu cần khôi phục quyền truy cập, <a href="{{ $supportUrl }}" class="text-link" @if($isExternalSupport ?? false) target="_blank" rel="noopener noreferrer" @endif>liên hệ hỗ trợ @if($isExternalSupport ?? false)<x-ui-icon name="external" />@endif</a>.</p>
    <p class="auth-switch"><a href="{{ route('login') }}" class="text-link">Quay lại đăng nhập</a></p>
</section>
@endsection
