@extends('layouts.app')
@section('title','Đăng ký tài khoản | '.config('app.name'))
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Tạo tài khoản" description="Tạo tài khoản để theo dõi đơn Shopee và nhận tiền hoàn vào ví." />
    <x-auth-notice />
    <x-auth-providers :google-enabled="$googleEnabled" :telegram-widget-enabled="$telegramWidgetEnabled" :telegram-bot-username="$telegramBotUsername" google-label="Tiếp tục với Google" />
    <form method="POST" action="{{ route('register.store') }}" class="commerce-form" data-auth-form data-auth-async data-loading-label="Đang tạo tài khoản…" data-password-policy='@json(\App\Services\AuthPolicy::COMMON)'>
        @csrf
        <x-auth-field id="register_name" name="name" label="Tên hiển thị" autocomplete="name" />
        <x-auth-field id="register_email" name="email" label="Email" type="email" autocomplete="email" />
        <x-auth-field id="register_password" name="password" label="Mật khẩu" type="password" autocomplete="new-password" hint="Tối thiểu 15 ký tự. Có thể dùng một cụm từ dài dễ nhớ." :new-password="true" />
        <x-auth-field id="register_password_confirmation" name="password_confirmation" label="Xác nhận mật khẩu" type="password" autocomplete="new-password" />
        <p data-auth-submit-error class="auth-notice" data-tone="error" role="alert" hidden tabindex="-1"></p>
        <button type="submit" class="btn btn-primary w-full" data-slot="button">Tạo tài khoản</button>
    </form>
    <p class="field-hint text-center">Khi tạo tài khoản, bạn đồng ý với <a class="text-link" href="{{ route('seo.terms') }}">Điều khoản sử dụng</a> và <a class="text-link" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a>.</p>
    <p class="auth-switch">Đã có tài khoản? <a href="{{ route('login') }}" class="text-link" data-auth-switch>Đăng nhập</a></p>
</section>
@endsection
