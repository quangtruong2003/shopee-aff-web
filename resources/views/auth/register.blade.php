@extends('layouts.app')
@section('title', 'Đăng ký tài khoản | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Hoàn Tiền Mua Sắm')))
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Tạo tài khoản" description="Tạo tài khoản để theo dõi đơn mua sắm và nhận tiền hoàn vào ví." />
    <x-auth-notice />
    @if($googleEnabled || $telegramBotUsername)
        <p class="field-hint text-center">Bằng cách tiếp tục với Google hoặc Telegram, bạn đồng ý với <a class="text-link" href="{{ route('seo.terms') }}">Điều khoản sử dụng</a> và xác nhận đã đọc <a class="text-link" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a>.</p>
    @endif
    <x-auth-providers :google-enabled="$googleEnabled" :telegram-widget-enabled="$telegramWidgetEnabled" :telegram-bot-username="$telegramBotUsername" :telegram-bot-id="$telegramBotId" google-label="Tiếp tục với Google" />
    <form method="POST" action="{{ route('register.store') }}" class="commerce-form" data-auth-form data-auth-async data-loading-label="Đang tạo tài khoản…" data-password-policy='@json(\App\Services\AuthPolicy::COMMON)'>
        @csrf
        <x-auth-field id="register_name" name="name" label="Tên hiển thị" autocomplete="name" />
        <x-auth-field id="register_email" name="email" label="Email" type="email" autocomplete="email" />
        <x-auth-field id="register_password" name="password" label="Mật khẩu" type="password" autocomplete="new-password" hint="Tối thiểu 8 ký tự. Có thể dùng một cụm từ dài dễ nhớ." :new-password="true" />
        <x-auth-field id="register_password_confirmation" name="password_confirmation" label="Xác nhận mật khẩu" type="password" autocomplete="new-password" />
        @if($appSetting->isReferralEnabled())
            @php
                $attributedCode = is_string($referralCode ?? null) ? trim($referralCode) : '';
                $hasAutoAppliedRef = $attributedCode !== '' && ! $errors->has('referral_code') && old('referral_code') === null;
                $referralInputVal = (string) old('referral_code', $attributedCode);
            @endphp
            @if($hasAutoAppliedRef)
                <div class="auth-ref-applied" role="status">
                    <x-ui-icon name="check" />
                    <span>Đã áp dụng mã mời: <strong class="num-tabular">{{ $attributedCode }}</strong></span>
                </div>
                <input type="hidden" name="referral_code" value="{{ $attributedCode }}">
            @else
                <details class="auth-ref-disclosure" @if($errors->has('referral_code') || $referralInputVal !== '') open @endif>
                    <summary><span>Bạn có mã từ bạn bè? (không bắt buộc)</span><x-ui-icon name="chevron" /></summary>
                    <div class="form-field auth-field" data-auth-field="referral_code" @if($errors->has('referral_code')) data-invalid="true" @endif>
                        <label for="register_referral_code">Mã mời từ bạn bè</label>
                        <input id="register_referral_code" name="referral_code" type="text" maxlength="16" autocomplete="off" autocapitalize="characters" spellcheck="false"
                            value="{{ $referralInputVal }}" placeholder="Ví dụ: AB12CD34"
                            class="field-input"
                            aria-invalid="{{ $errors->has('referral_code') ? 'true' : 'false' }}"
                            aria-describedby="register_referral_code_error register_referral_code_hint">
                        <p id="register_referral_code_error" data-auth-error class="auth-field-error" role="alert" @if(! $errors->has('referral_code')) hidden @endif>{{ $errors->first('referral_code') }}</p>
                        <p id="register_referral_code_hint" class="field-hint">Để trống nếu bạn đăng ký trực tiếp.</p>
                    </div>
                </details>
            @endif
        @endif
        <input type="hidden" name="document_id" value="{{ $terms->id }}">
        <div class="auth-field auth-terms-box" data-auth-field="accept_terms" @if($errors->has('accept_terms')) data-invalid="true" @endif>
            <label class="auth-terms-label">
                <input type="checkbox" name="accept_terms" value="1" required @checked(old('accept_terms')) aria-invalid="{{ $errors->has('accept_terms') ? 'true' : 'false' }}" aria-describedby="accept-terms-error">
                <span>Tôi đã đọc và đồng ý với <a class="text-link" href="{{ route('legal.version', ['kind' => 'terms', 'version' => $terms->version]) }}" target="_blank" rel="noopener">Điều khoản sử dụng {{ $terms->version }}</a>. Tôi đã được thông báo về <a class="text-link" href="{{ route('seo.privacy') }}" target="_blank" rel="noopener">Chính sách bảo mật</a>.</span>
            </label>
            <p id="accept-terms-error" data-auth-error class="auth-field-error" role="alert" @if(! $errors->has('accept_terms')) hidden @endif>{{ $errors->first('accept_terms') }}</p>
        </div>
        <p data-auth-submit-error class="auth-notice" data-tone="error" role="alert" hidden tabindex="-1"></p>
        <button type="submit" class="btn btn-primary w-full" data-slot="button">Tạo tài khoản</button>
    </form>
    @if($googleEnabled || $telegramBotUsername)<p class="field-hint text-center">Khi tạo tài khoản qua Google hoặc Telegram, bạn sử dụng dịch vụ theo <a class="text-link" href="{{ route('seo.terms') }}">Điều khoản</a>. Xem <a class="text-link" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a> để biết cách dữ liệu được xử lý.</p>@endif
    <p class="auth-switch">Đã có tài khoản? <a href="{{ route('login') }}" class="text-link" data-auth-switch>Đăng nhập</a></p>
</section>
@endsection
