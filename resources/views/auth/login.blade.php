@extends('layouts.app')

@section('title', 'Đăng nhập | ' . config('app.name', 'Shopee Hoàn Tiền'))

@section('content')
    <section class="auth-layout" aria-labelledby="auth-title">
        <header class="auth-heading">
            <h1 id="auth-title" class="page-title">Đăng nhập</h1>
            <p class="page-description">Đăng nhập để theo dõi đơn và quản lý tiền hoàn.</p>
        </header>

        <form method="POST" action="{{ route('login.store') }}" class="commerce-form">
            @csrf
            <x-auth-field id="login_email" name="email" label="Email" type="email" autocomplete="email" />
            <x-auth-field id="login_password" name="password" label="Mật khẩu" type="password" autocomplete="current-password" />
            <label class="check-field">
                <input type="checkbox" name="remember" value="1" @checked(old('remember', false)) />
                <span>Ghi nhớ đăng nhập trên thiết bị này</span>
            </label>
            <button type="submit" class="btn btn-primary w-full" data-slot="button">Đăng nhập <x-ui-icon name="arrow" /></button>
        </form>

        <x-auth-providers :google-enabled="$googleEnabled" :telegram-widget-enabled="$telegramWidgetEnabled"
            :telegram-bot-username="$telegramBotUsername" google-label="Tiếp tục với Google" />

        <p class="auth-switch">
            Chưa có tài khoản?
            <a href="{{ route('register') }}" class="text-link">Đăng ký miễn phí</a>
        </p>
    </section>
@endsection
