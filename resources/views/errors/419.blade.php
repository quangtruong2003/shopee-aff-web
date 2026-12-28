@extends('layouts.app')
@section('title', 'Phiên làm việc đã hết hạn | ' . config('seo.site_name', 'Hoàn Tiền Mua Sắm'))
@section('description', 'Phiên làm việc hoặc mã bảo mật của trang đã hết hạn. Vui lòng đăng nhập lại để tiếp tục.')
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Phiên làm việc đã hết hạn" description="Để bảo mật tài khoản, phiên làm việc hoặc mã xác thực của biểu mẫu đã hết hạn. Vui lòng đăng nhập lại rồi thực hiện lại thao tác." />
    <div class="settings-actions">
        <a class="btn btn-primary" href="{{ route('login') }}">Đăng nhập lại</a>
        <a class="btn btn-secondary" href="{{ route('converter.index') }}">Về trang chủ</a>
    </div>
</section>
@endsection
