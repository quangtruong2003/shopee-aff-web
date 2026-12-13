@extends('layouts.app')
@section('title','Xác minh email')
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Xác minh email" description="Bảo vệ tài khoản và khả năng khôi phục quyền truy cập." />
    <x-auth-notice />
    @if($invalidLink ?? false)<p class="auth-notice" data-tone="error" role="alert">Liên kết không hợp lệ hoặc đã hết hạn. <a class="text-link" href="{{ route('verification.notice') }}">Yêu cầu liên kết mới</a>.</p>
    @elseif($user->email_verified_at)<p class="auth-notice" role="status">Email đã được xác minh.</p>
    @elseif($confirmUrl)<p class="field-hint">Xác nhận quyền sở hữu địa chỉ {{ $user->email }}.</p><form method="POST" action="{{ $confirmUrl }}" data-auth-form class="commerce-form">@csrf<button type="submit" class="btn btn-primary w-full">Xác nhận email</button></form>
    @elseif($mailAvailable && $user->email)<p class="field-hint">Gửi liên kết đến {{ $user->email }}. Liên kết có hiệu lực 60 phút.</p><form method="POST" action="{{ route('verification.send') }}" class="commerce-form" data-auth-form data-loading-label="Đang gửi email…">@csrf<button type="submit" class="btn btn-primary w-full">Gửi email xác minh</button></form><p class="field-hint">Có thể yêu cầu gửi lại sau 60 giây.</p>
    @else<p class="auth-notice">Chưa thể gửi email xác minh. Vui lòng liên hệ hỗ trợ hoặc kiểm tra email tại Tài khoản.</p>@endif
    <p class="auth-switch"><a class="text-link" href="{{ route('profile.edit',['section'=>'personal']) }}">Về Tài khoản</a> · <a class="text-link" href="{{ route('converter.index') }}">Tiếp tục sử dụng</a></p>
</section>
@endsection
