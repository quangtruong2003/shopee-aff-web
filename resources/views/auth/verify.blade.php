@extends('layouts.app')
@section('title','Xác minh email')
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Xác minh email" description="Bảo vệ tài khoản và khả năng khôi phục quyền truy cập." />
    <x-auth-notice />
    @if($invalidLink ?? false)<p class="auth-notice" data-tone="error" role="alert">Liên kết không hợp lệ hoặc đã hết hạn. <a class="text-link" href="{{ route('verification.notice') }}">Yêu cầu liên kết mới</a>.</p>
    @elseif($user->email_verified_at)<p class="auth-notice" role="status">Email đã được xác minh.</p>
    @elseif($confirmUrl)<p class="field-hint">Xác nhận quyền sở hữu địa chỉ {{ $user->email }}.</p><form method="POST" action="{{ $confirmUrl }}" data-auth-form class="commerce-form">@csrf<button type="submit" class="btn btn-primary w-full">Xác nhận email</button></form>
    @elseif($mailAvailable && $user->email)
        <p class="field-hint">Nhập mã 6 số gửi đến {{ $user->email }}. Mã có hiệu lực 5 phút.</p>
        <form method="POST" action="{{ route('verification.code') }}" class="commerce-form">
            @csrf
            <div class="form-field">
                <label for="email-verification-code">Mã xác minh</label>
                <input id="email-verification-code" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" class="field-input num-tabular" required>
                @error('otp')<p class="account-form-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="btn btn-primary w-full">Xác minh email</button>
        </form>
        <form method="POST" action="{{ route('verification.send') }}" class="commerce-form">
            @csrf
            <button type="submit" class="btn btn-secondary w-full">Gửi mã qua email</button>
        </form>
        <p class="field-hint">Có thể yêu cầu mã mới sau 60 giây.</p>
    @else<p class="auth-notice">Chưa thể gửi email xác minh. Vui lòng liên hệ hỗ trợ hoặc kiểm tra email tại Tài khoản.</p>@endif
    <p class="auth-switch"><a class="text-link" href="{{ route('profile.edit',['section'=>'personal']) }}">Về Tài khoản</a> · <a class="text-link" href="{{ route('converter.index') }}">Tiếp tục sử dụng</a></p>
</section>
@endsection
