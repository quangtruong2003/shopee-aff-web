@extends('layouts.app')
@section('title', 'Đăng nhập | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Hoàn Tiền Mua Sắm')))
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Đăng nhập" description="Đăng nhập để theo dõi đơn và quản lý tiền hoàn." />
    <x-auth-notice />
    @if($googleEnabled || $telegramBotUsername)
        <p class="field-hint text-center">Bằng cách tiếp tục với Google hoặc Telegram, bạn đồng ý với <a class="text-link" href="{{ route('seo.terms') }}">Điều khoản sử dụng</a> và xác nhận đã đọc <a class="text-link" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a>.</p>
    @endif
    <x-auth-providers :google-enabled="$googleEnabled" :telegram-widget-enabled="$telegramWidgetEnabled" :telegram-bot-username="$telegramBotUsername" :telegram-bot-id="$telegramBotId" />
    <form method="POST" action="{{ route('login.store') }}" class="commerce-form" data-auth-form data-auth-async data-loading-label="Đang đăng nhập…">
        @csrf
        <x-auth-field id="login_email" name="email" label="Email" type="email" autocomplete="username" />
        <x-auth-field id="login_password" name="password" label="Mật khẩu" type="password" autocomplete="current-password" />
        <div class="auth-options"><label class="check-field"><input type="checkbox" name="remember" value="1" @checked(old('remember',false))><span>Ghi nhớ đăng nhập</span></label><a href="{{ route('password.request') }}" class="text-link">Quên mật khẩu?</a></div>
        <p data-auth-submit-error class="auth-notice" data-tone="error" role="alert" hidden tabindex="-1"></p>
        <button type="submit" class="btn btn-primary w-full" data-slot="button">Đăng nhập</button>
    </form>
    <p class="auth-switch">Chưa có tài khoản? <a href="{{ route('register') }}" class="text-link" data-auth-switch>Đăng ký miễn phí</a></p>
    @if($googleEnabled || $telegramBotUsername)<p class="field-hint text-center">Khi tạo tài khoản qua Google hoặc Telegram, bạn sử dụng dịch vụ theo <a class="text-link" href="{{ route('seo.terms') }}">Điều khoản</a>. Xem cách dữ liệu được xử lý tại <a class="text-link" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a>.</p>@endif
</section>
@endsection
