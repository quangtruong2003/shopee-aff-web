@extends('layouts.app')
@section('title', 'Không có quyền truy cập | ' . config('seo.site_name', 'Mua Sắm Hoàn Tiền'))
@section('description', 'Bạn không có quyền truy cập vào trang hoặc tài nguyên này.')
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
        <span class="stone-error-code">Lỗi 403</span>
        <h1 id="error-title" class="page-title">Không có quyền truy cập</h1>
        <p class="page-description">Tài khoản hiện tại không có quyền mở trang này. Hãy quay lại trang chủ hoặc liên hệ hỗ trợ nếu bạn cho rằng đây là nhầm lẫn.</p>
        <div class="stone-error-actions">
            <a class="btn btn-primary" href="{{ route('converter.index') }}">Về trang chủ</a>
            <a class="btn btn-secondary" href="{{ route('seo.contact') }}">Liên hệ hỗ trợ</a>
        </div>
    </div>
</section>
@endsection
