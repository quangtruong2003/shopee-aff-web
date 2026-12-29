@extends('layouts.app')
@section('title', 'Quên mật khẩu | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Quên mật khẩu?" description="{{ $mailAvailable ? 'Nhập email đăng nhập để nhận liên kết đặt lại mật khẩu.' : 'Khôi phục quyền truy cập tài khoản.' }}" />
    @if (session('reset_sent'))
        @if (session('warning') || session('error'))<p class="auth-notice" data-tone="error" role="alert">{{ session('warning') ?? session('error') }}</p>@endif
    @else
        <x-auth-notice />
    @endif

    @if ($mailAvailable)
        @if (session('reset_sent'))
            <div class="auth-notice" role="status">
                <strong>Kiểm tra cả Hộp thư đến và mục Thư rác (Spam)</strong>
                <p class="mt-2">Nếu không thấy email sau 1-2 phút, hãy mở mục <strong>Thư rác (Spam)</strong> hoặc <strong>Quảng cáo</strong>. Nếu thư nằm trong Spam, bấm <strong>Không phải thư rác</strong> để mở liên kết đặt lại mật khẩu (hiệu lực 30 phút).</p>
                @if (! empty($senderEmail))
                    <p class="mt-2">Mẹo tìm nhanh: tìm theo người gửi <strong>{{ $senderEmail }}</strong> trong hộp thư.</p>
                @endif
            </div>
        @endif

        <form method="POST" action="{{ route('password.email') }}" class="commerce-form" data-auth-form data-loading-label="Đang gửi yêu cầu…">
            @csrf
            <x-auth-field id="forgot_email" name="email" label="Email" type="email" autocomplete="email" />
            <button type="submit" class="btn btn-primary w-full" data-slot="button">Gửi liên kết đặt lại mật khẩu</button>
        </form>

        <p class="auth-legal-note">Lưu ý: Nếu không thấy email trong Hộp thư đến sau 1-2 phút, vui lòng kiểm tra thêm mục <strong>Thư rác (Spam)</strong>.</p>
        <p class="auth-notice">Hoặc đăng nhập bằng Google hoặc Telegram đã liên kết. Nếu cần hỗ trợ thêm, <a href="{{ $supportUrl }}" class="text-link" @if($isExternalSupport ?? false) target="_blank" rel="noopener noreferrer" @endif>liên hệ hỗ trợ @if($isExternalSupport ?? false)<x-ui-icon name="external" />@endif</a>.</p>
    @else
        <p class="auth-notice">Dịch vụ gửi email chưa khả dụng. Hãy đăng nhập bằng Google hoặc Telegram đã liên kết. Nếu cần khôi phục quyền truy cập, <a href="{{ $supportUrl }}" class="text-link" @if($isExternalSupport ?? false) target="_blank" rel="noopener noreferrer" @endif>liên hệ hỗ trợ @if($isExternalSupport ?? false)<x-ui-icon name="external" />@endif</a>.</p>
    @endif

    <p class="auth-switch"><a href="{{ route('login') }}" class="text-link">Quay lại đăng nhập</a></p>
</section>
@endsection
