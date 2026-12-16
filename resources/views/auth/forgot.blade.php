@extends('layouts.app')
@section('title', 'Khôi phục tài khoản | ' . ($appSetting->brand_name ?: config('app.name')))
@section('content')
@php
    $pending = session('account_recovery.pending');
    $recoveryEmail = old('email', session('recovery_email', is_array($pending) ? ($pending['email'] ?? '') : ''));
    $recoveryChallenge = old('challenge', session('recovery_challenge', is_array($pending) ? ($pending['challenge'] ?? '') : ''));
@endphp
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Khôi phục tài khoản" description="Đặt lại mật khẩu hoặc lấy lại quyền truy cập khi mất Telegram bằng email đã xác minh." />
    <x-auth-notice />
    @if (session('status'))
        <p class="auth-notice" role="status">{{ session('status') }}</p>
    @endif

    @if ($recoveryAvailable ?? false)
        <form action="{{ route('account.recovery.send') }}" method="POST" class="commerce-form">
            @csrf
            <div class="form-field">
                <label for="recoveryEmail">Email đã xác minh</label>
                <input id="recoveryEmail" name="email" type="email" maxlength="255" autocomplete="email" class="field-input" value="{{ $recoveryEmail }}" required>
                @error('email')
                    <p class="account-form-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <button type="submit" class="btn {{ $recoveryChallenge !== '' ? 'btn-secondary' : 'btn-primary' }}">{{ $recoveryChallenge !== '' ? 'Gửi lại mã khôi phục qua email' : 'Gửi mã khôi phục qua email' }}</button>
        </form>

        @if ($recoveryChallenge !== '')
            <form action="{{ route('account.recovery.verify') }}" method="POST" class="commerce-form">
                @csrf
                <input type="hidden" name="email" value="{{ $recoveryEmail }}">
                <input type="hidden" name="challenge" value="{{ $recoveryChallenge }}">
                <div class="form-field">
                    <label for="recoveryOtp">Mã xác thực 6 chữ số</label>
                    <input id="recoveryOtp" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" class="field-input num-tabular" required>
                    @error('otp')
                        <p class="account-form-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <div class="form-field">
                    <label for="recoveryPassword">Mật khẩu mới</label>
                    <input id="recoveryPassword" name="password" type="password" autocomplete="new-password" class="field-input" required>
                    @error('password')
                        <p class="account-form-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <div class="form-field">
                    <label for="recoveryPasswordConfirm">Xác nhận mật khẩu mới</label>
                    <input id="recoveryPasswordConfirm" name="password_confirmation" type="password" autocomplete="new-password" class="field-input" required>
                </div>
                <label class="check-field">
                    <input type="checkbox" name="unlink_telegram" value="1" @checked(old('unlink_telegram'))>
                    <span>Đồng thời hủy liên kết tài khoản Telegram cũ (dùng khi bạn đã mất quyền truy cập Telegram).</span>
                </label>
                <p class="field-hint">Sau khi khôi phục, toàn bộ phiên đăng nhập trên website và Telegram Mini App sẽ được đăng xuất.</p>
                <button type="submit" class="btn btn-primary">Xác nhận khôi phục</button>
            </form>
        @endif
    @endif

    <p class="auth-notice">Bạn cũng có thể đăng nhập bằng Google hoặc Telegram đã liên kết. Nếu chưa xác minh email hoặc cần hỗ trợ thêm, <a href="{{ $supportUrl }}" class="text-link" @if($isExternalSupport ?? false) target="_blank" rel="noopener noreferrer" @endif>liên hệ hỗ trợ@if($isExternalSupport ?? false) <x-ui-icon name="external" />@endif</a>.</p>
    <p class="auth-switch"><a href="{{ route('login') }}" class="text-link">Quay lại đăng nhập</a></p>
</section>
@endsection
