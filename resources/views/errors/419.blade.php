@extends('layouts.app')
@section('title', 'Phiên làm việc đã hết hạn | ' . config('seo.site_name', 'Mua Sắm Hoàn Tiền'))
@section('description', 'Phiên làm việc hoặc mã bảo mật của trang đã hết hạn. Vui lòng đăng nhập lại để tiếp tục.')
@section('content')
<section class="stone-error-page" aria-labelledby="error-title">
    <div class="stone-error-card">
        <img
            class="stone-error-art"
            src="{{ \App\Support\PublicAsset::url('brand/empty-state.webp') }}"
            srcset="{{ \App\Support\PublicAsset::url('brand/empty-state-sm.webp') }} 160w, {{ \App\Support\PublicAsset::url('brand/empty-state.webp') }} 320w"
            sizes="140px"
            width="320"
            height="320"
            alt=""
            decoding="async"
        >
        <span class="stone-error-code">Lỗi 419</span>
        <h1 id="error-title" class="page-title">Phiên làm việc đã hết hạn</h1>
        <p class="page-description">Để bảo mật tài khoản, phiên làm việc hoặc mã xác thực của biểu mẫu đã hết hạn. Vui lòng đăng nhập lại rồi thực hiện lại thao tác.</p>
        <div class="stone-error-actions">
            <a class="btn btn-primary" href="{{ route('login') }}">Đăng nhập lại</a>
            <a class="btn btn-secondary" href="{{ route('converter.index') }}">Về trang chủ</a>
        </div>
    </div>
</section>
@endsection
