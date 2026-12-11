@extends('layouts.app')

@section('title', 'Đăng ký tài khoản | ' . config('app.name', 'Shopee Hoàn Tiền'))

@section('content')
    <section class="auth-layout" aria-labelledby="auth-title">
        <header class="auth-heading">
            <h1 id="auth-title" class="page-title">Tạo tài khoản</h1>
            <p class="page-description">Tạo tài khoản để theo dõi đơn Shopee và nhận tiền hoàn vào ví.</p>
        </header>

        <form method="POST" action="{{ route('register.store') }}" class="commerce-form">
            @csrf
            <x-auth-field id="register_name" name="name" label="Tên hiển thị" autocomplete="name" />
            <x-auth-field id="register_email" name="email" label="Email" type="email" autocomplete="email" />
            <x-auth-field id="register_password" name="password" label="Mật khẩu" type="password"
                autocomplete="new-password" hint="Tối thiểu 8 ký tự." />
            <x-auth-field id="register_password_confirmation" name="password_confirmation"
                label="Xác nhận mật khẩu" type="password" autocomplete="new-password" />
            <button type="submit" class="btn btn-primary w-full" data-slot="button">Đăng ký tài khoản <x-ui-icon name="arrow" /></button>
        </form>

        <x-auth-providers :google-enabled="$googleEnabled" :telegram-widget-enabled="$telegramWidgetEnabled"
            :telegram-bot-username="$telegramBotUsername" google-label="Đăng ký nhanh với Google" />

        <p class="auth-switch">
            Đã có tài khoản?
            <a href="{{ route('login') }}" class="text-link">Đăng nhập</a>
        </p>
    </section>
@endsection
