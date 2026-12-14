@extends('layouts.app')
@section('title', 'Xác minh email')
@section('content')
<div class="account-screen sp-account-page">
    <header class="withdrawal-heading">
        <a class="text-link" href="{{ route('wallet.form') }}">← Về rút tiền</a>
        <h1 class="page-title">Xác minh email</h1>
        <p class="page-description">Email đã xác minh được dùng để nhận OTP cho lệnh rút tiền.</p>
    </header>
    <section class="withdrawal-card commerce-form" data-email-enrollment data-send-url="{{ route('profile.email.send') }}" data-confirm-url="{{ route('profile.email.confirm') }}" data-return-url="{{ route('wallet.form') }}">
        @if($user->email && $user->email_verified_at)
            <p>Email đã được xác minh.</p>
            <a class="btn btn-primary" href="{{ route('wallet.form') }}">Tiếp tục rút tiền</a>
        @else
            <form data-email-enroll-form class="commerce-form">
                <label for="verifyEmailAddress">Địa chỉ email</label>
                <input class="field-input" id="verifyEmailAddress" type="email" name="email" maxlength="255" autocomplete="email" value="{{ $user->email }}" required @readonly($user->email)>
                <p class="field-hint">Nếu đã có email trên tài khoản, chỉ xác minh email đó. Không đổi địa chỉ email tại đây.</p>
                <button class="btn btn-primary" type="submit">Gửi mã email</button>
            </form>
            <form data-email-enroll-confirm class="commerce-form" hidden>
                <label for="verifyEmailCode">Mã xác thực email</label>
                <input class="field-input" id="verifyEmailCode" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required>
                <button class="btn btn-primary" type="submit">Xác minh email</button>
            </form>
            <p role="status" data-email-enroll-status></p>
            <p role="alert" data-email-enroll-error class="account-form-error" hidden></p>
        @endif
    </section>
</div>
@endsection
