@extends('layouts.app')
@section('title','Quên mật khẩu')
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Quên mật khẩu?" description="Nhập email đăng nhập đã xác minh để nhận liên kết đặt lại mật khẩu." />
    <x-auth-notice />
    @if($mailAvailable)
        <form method="POST" action="{{ route('password.email') }}" class="commerce-form" data-auth-form data-loading-label="Đang gửi yêu cầu…">@csrf
            <x-auth-field id="forgot_email" name="email" label="Email" type="email" autocomplete="email" />
            <button class="btn btn-primary w-full" type="submit">Gửi liên kết đặt lại mật khẩu</button>
        </form>
    @else<p class="auth-notice" role="status">Dịch vụ gửi email chưa khả dụng. Hãy đăng nhập bằng Google hoặc Telegram đã liên kết, hoặc liên hệ hỗ trợ.</p>@endif
    <p class="auth-switch"><a href="{{ route('login') }}" class="text-link">Quay lại đăng nhập</a></p>
</section>
@endsection
