@extends('layouts.app')
@section('title','Đăng ký tài khoản | '.config('app.name'))
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Tạo tài khoản" description="Tạo tài khoản để theo dõi đơn Shopee và nhận tiền hoàn vào ví." />
    <x-auth-notice />
    <x-auth-providers :google-enabled="$googleEnabled" :telegram-widget-enabled="$telegramWidgetEnabled" :telegram-bot-username="$telegramBotUsername" :telegram-bot-id="$telegramBotId" google-label="Tiếp tục với Google" />
    <form method="POST" action="{{ route('register.store') }}" class="commerce-form" data-auth-form data-auth-async data-loading-label="Đang tạo tài khoản…" data-password-policy='@json(\App\Services\AuthPolicy::COMMON)'>
        @csrf
        <x-auth-field id="register_name" name="name" label="Tên hiển thị" autocomplete="name" />
        <x-auth-field id="register_email" name="email" label="Email" type="email" autocomplete="email" />
        <x-auth-field id="register_password" name="password" label="Mật khẩu" type="password" autocomplete="new-password" hint="Tối thiểu 8 ký tự. Có thể dùng một cụm từ dài dễ nhớ." :new-password="true" />
        <x-auth-field id="register_password_confirmation" name="password_confirmation" label="Xác nhận mật khẩu" type="password" autocomplete="new-password" />
        <input type="hidden" name="document_id" value="{{ $terms->id }}">
        <div class="border-t border-[var(--border)] pt-3">
            <label class="flex min-h-11 cursor-pointer items-start gap-3 py-2 text-sm leading-6">
                <input type="checkbox" name="accept_terms" value="1" required @checked(old('accept_terms')) class="mt-1 h-4 w-4 shrink-0 accent-[var(--primary)]" @error('accept_terms') aria-invalid="true" aria-describedby="accept-terms-error" @enderror>
                <span>Tôi đã đọc và đồng ý với <a class="text-link" href="{{ route('legal.version', ['kind' => 'terms', 'version' => $terms->version]) }}" target="_blank" rel="noopener">Điều khoản sử dụng {{ $terms->version }}</a>. Tôi đã được thông báo về <a class="text-link" href="{{ route('seo.privacy') }}" target="_blank" rel="noopener">Chính sách bảo mật</a>.</span>
            </label>
            @error('accept_terms')<p id="accept-terms-error" class="account-form-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <p data-auth-submit-error class="auth-notice" data-tone="error" role="alert" hidden tabindex="-1"></p>
        <button type="submit" class="btn btn-primary w-full" data-slot="button">Tạo tài khoản</button>
    </form>
    @if($googleEnabled || $telegramBotUsername)<p class="field-hint text-center">Khi tạo tài khoản qua Google hoặc Telegram, bạn sử dụng dịch vụ theo <a class="text-link" href="{{ route('seo.terms') }}">Điều khoản</a>. Xem <a class="text-link" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a> để biết cách dữ liệu được xử lý.</p>@endif
    <p class="auth-switch">Đã có tài khoản? <a href="{{ route('login') }}" class="text-link" data-auth-switch>Đăng nhập</a></p>
</section>
@endsection
