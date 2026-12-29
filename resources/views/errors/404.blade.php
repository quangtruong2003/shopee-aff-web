@extends('layouts.app')
@section('title', 'Không tìm thấy trang | ' . config('seo.site_name', 'Mua Sắm Hoàn Tiền'))
@section('description', 'Trang bạn yêu cầu không tồn tại hoặc đã được di chuyển.')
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
        <span class="stone-error-code">Lỗi 404</span>
        <h1 id="error-title" class="page-title">Không tìm thấy trang</h1>
        <p class="page-description">Nội dung bạn tìm không tồn tại hoặc đã được di chuyển. Hãy kiểm tra lại đường dẫn hoặc chọn một liên kết bên dưới.</p>
        <div class="stone-error-actions">
            <a class="btn btn-primary" href="{{ route('converter.index') }}">Về trang chủ</a>
            <a class="btn btn-secondary" href="{{ route('deals.index') }}">Săn deal</a>
            <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Tìm voucher</a>
            <a class="btn btn-secondary" href="{{ route('articles.index') }}">Xem hướng dẫn</a>
        </div>
    </div>
</section>
@endsection
