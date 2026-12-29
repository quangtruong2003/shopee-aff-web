@extends('layouts.app')
@section('title', 'Bạn thao tác quá nhanh | ' . config('seo.site_name', 'Mua Sắm Hoàn Tiền'))
@section('description', 'Hệ thống tạm thời giới hạn yêu cầu vì bạn thao tác quá nhanh. Vui lòng đợi một lát rồi thử lại.')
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
        <span class="stone-error-code">Lỗi 429</span>
        <h1 id="error-title" class="page-title">Bạn thao tác quá nhanh</h1>
        <p class="page-description">Hệ thống tạm thời giới hạn yêu cầu để bảo đảm ổn định. Vui lòng đợi một lát rồi thử lại.</p>
        <div class="stone-error-actions">
            <a class="btn btn-primary" href="{{ route('converter.index') }}">Về trang chủ</a>
            <a class="btn btn-secondary" href="{{ route('seo.contact') }}">Liên hệ hỗ trợ</a>
        </div>
    </div>
</section>
@endsection
