@extends('layouts.app')
@section('title','Xác nhận Telegram')
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Xác nhận Telegram" description="Chỉ tiếp tục nếu đây là tài khoản bạn muốn sử dụng." />
    <div class="auth-notice flex items-center gap-3"><x-provider-logo provider="telegram" /><strong>{{ $name ?: 'Tài khoản Telegram' }}</strong></div>
    <form method="POST" action="{{ $action }}" class="commerce-form" data-auth-form data-loading-label="Đang xác nhận…">@csrf @isset($intent)<input type="hidden" name="intent" value="{{ $intent }}">@endisset<button class="btn btn-primary w-full" type="submit">Tiếp tục với Telegram</button></form>
    <p class="field-hint text-center">Khi tạo tài khoản, bạn sử dụng dịch vụ theo <a class="text-link" href="{{ route('seo.terms') }}">Điều khoản</a>. Xem <a class="text-link" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a> để biết cách dữ liệu được xử lý.</p>
    <p class="auth-switch"><a class="text-link" href="{{ route('login') }}">Hủy và quay lại</a></p>
</section>
@endsection
