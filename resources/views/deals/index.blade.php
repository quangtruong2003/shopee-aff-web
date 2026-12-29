@extends('layouts.app')

@section('title', 'Săn deal hoàn tiền | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))
@section('description', 'Tìm sản phẩm, chiến dịch và thương hiệu, xem mức hoàn tiền dự kiến trước khi mua sắm.')

@push('head')
    @php
        $lcpDealThumb = in_array($effectiveKind ?? null, ['product', 'shop_products'], true)
            && ! ($feedPending ?? false)
            && ! empty($feed['items'][0]['thumbnail'])
            ? (string) $feed['items'][0]['thumbnail']
            : null;
        $lcpDealOrigin = $lcpDealThumb ? parse_url($lcpDealThumb, PHP_URL_SCHEME).'://'.parse_url($lcpDealThumb, PHP_URL_HOST) : null;
    @endphp
    @if ($lcpDealThumb)
        @if ($lcpDealOrigin)
            <link rel="preconnect" href="{{ $lcpDealOrigin }}">
        @endif
        <link rel="preload" as="image" fetchpriority="high" href="{{ $lcpDealThumb }}">
    @endif
@endpush

@section('content')
    <div class="deals-page" data-deals-root>
        <nav aria-label="Đường dẫn" class="stone-breadcrumb deals-breadcrumb">
            <ol>
                <li><a href="{{ route('converter.index') }}">Trang chủ</a></li>
                <li aria-hidden="true">/</li>
                <li aria-current="page">Săn deal</li>
            </ol>
        </nav>
        <header class="deals-intro">
            <div class="deals-intro-main">
                <div class="deals-intro-copy">
                    <h1 class="page-title">Săn deal hoàn tiền</h1>
                    <p class="page-description">Khám phá sản phẩm ưu đãi và nhận hoàn tiền khi mua sắm.</p>
                </div>
                @guest
                    <p class="deals-guest-note">
                        <x-ui-icon name="info" />
                        <span><a class="text-link" href="{{ route('login') }}">Đăng nhập</a> trước khi mở Shopee để tiền hoàn được ghi nhận vào ví của bạn.</span>
                    </p>
                @endguest
            </div>
            <img class="deals-intro-art"
                src="{{ \App\Support\PublicAsset::url('brand/deals.webp') }}"
                srcset="{{ \App\Support\PublicAsset::url('brand/deals-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/deals.webp') }} 540w"
                sizes="(max-width: 960px) 25vw, 210px"
                width="540" height="270" alt="" decoding="async" fetchpriority="high">
        </header>

        @include('partials.flash-campaign-banner')

        <section class="deals-workspace" data-ajax-container="deals" data-sync-url="true" @if($feedPending ?? false) data-deferred-deals @endif aria-label="Danh sách ưu đãi mua sắm">
            <div class="deals-header-bar">
                <nav data-ajax-tabs class="stone-tabs" aria-label="Loại ưu đãi">
                    @foreach ([
                        ['products', 'Sản phẩm'],
                        ['campaigns', 'Chiến dịch'],
                        ['shops', 'Thương hiệu'],
                    ] as [$tabKey, $tabLabel])
                        <a href="{{ $tabKey === 'products' ? route('deals.index') : route('deals.index', ['tab' => $tabKey]) }}"
                            data-ajax-link
                            data-deals-tab="{{ $tabKey }}"
                            data-active="{{ $tab === $tabKey ? 'true' : 'false' }}"
                            @if ($tabKey !== 'products') rel="nofollow" @endif
                            @if ($tab === $tabKey) aria-current="page" @endif>
                            {{ $tabLabel }}
                        </a>
                    @endforeach
                </nav>
            </div>

            <div data-ajax-stage class="deals-stage">
                @if ($feedPending ?? false)
                    <noscript><p class="deals-stale-note">JavaScript đang tắt. <a class="text-link" href="{{ request()->fullUrlWithQuery(['eager' => 1]) }}">Tải danh sách ưu đãi</a>.</p></noscript>
                @endif
                <div data-ajax-content>
                    @include('deals._grid')
                </div>

            </div>
        </section>
        <dialog class="sp-deals-dialog sp-filter-dialog" data-deals-filter-dialog aria-labelledby="deals-filter-title"><div class="sp-deals-dialog-head"><h2 id="deals-filter-title">Bộ lọc</h2><button type="button" class="btn btn-ghost btn-icon" data-deals-dialog-close aria-label="Đóng bộ lọc"><x-ui-icon name="close" /></button></div><div data-deals-filter-host></div></dialog>
        <dialog class="sp-deals-dialog sp-preview-dialog" data-deals-preview-dialog data-history-url="{{ route('product.history', ['itemId'=>'__ITEM__']) }}" aria-labelledby="deals-preview-title">
            <div class="sp-deals-dialog-head"><h2 id="deals-preview-title">Thông tin sản phẩm</h2><button type="button" class="btn btn-ghost btn-icon" data-deals-dialog-close aria-label="Đóng thông tin sản phẩm"><x-ui-icon name="close" /></button></div>
            <div class="sp-preview-product"><div class="sp-preview-media" data-preview-media><span data-preview-placeholder><x-ui-icon name="box" /></span></div><div class="sp-preview-details"><p data-preview-shop class="sp-filter-hint"></p><h3 data-preview-name></h3><strong data-preview-price class="num-tabular"></strong><p data-preview-cashback class="sp-preview-cashback num-tabular"></p><p data-preview-metrics class="sp-filter-hint"></p><p data-preview-commission class="sp-filter-hint" hidden></p></div></div>
            <p class="sp-filter-hint">Tiền hoàn thực tế phụ thuộc kết quả đối soát của sàn đối tác.</p><a href="{{ route('seo.price.index') }}" data-preview-public-price class="text-link text-sm inline-flex min-h-11 items-center" hidden>Xem trang lịch sử giá sản phẩm</a>
            <section class="sp-preview-history"><h3>Lịch sử giá</h3><div class="history-ranges" role="group" aria-label="Khoảng thời gian">@foreach([30 => '30 ngày', 90 => '90 ngày', 180 => '180 ngày', 365 => '1 năm'] as $days => $dayLabel)<button type="button" class="history-chip" data-preview-days="{{ $days }}" aria-pressed="{{ $days === 90 ? 'true' : 'false' }}">{{ $dayLabel }}</button>@endforeach</div><div data-preview-loading hidden><x-history-loading /></div><p data-preview-feedback role="status" class="sp-filter-hint" hidden></p><div data-preview-history hidden><div class="history-kpis" data-preview-kpis></div><div class="history-readout num-tabular" data-preview-readout aria-live="polite"></div><div class="history-chart-host" data-preview-chart tabindex="0" role="group" aria-roledescription="biểu đồ tương tác" aria-label="Biểu đồ lịch sử giá"></div><p class="history-footnote" data-preview-footnote></p></div></section>
            <p data-preview-copy-status role="status" class="sp-filter-hint" hidden></p>
            <div class="sp-preview-actions" data-preview-actions><a href="{{ route('deals.index') }}" class="btn btn-primary" data-deal-go target="_blank" rel="noopener noreferrer nofollow sponsored">Mở Shopee <x-ui-icon name="external" /></a><button type="button" class="btn btn-secondary" data-deal-copy-go><x-ui-icon name="copy" /> <span data-copy-label>Sao chép</span></button></div>
        </dialog>
        <template data-deals-more-template>@foreach(['products','campaigns','shops'] as $kind)<x-deals-loading :variant="$kind" :compact="true" />@endforeach</template>

        <section class="deals-seo-guide" aria-labelledby="deals-guide-heading">
            <h2 class="section-title" id="deals-guide-heading">Mẹo săn deal và tối ưu hoàn tiền</h2>
            <p class="page-description">Đăng nhập trước khi bấm Mở Shopee để hệ thống gắn mã theo dõi giao dịch. Bạn vẫn có thể áp dụng mã giảm giá và freeship đủ điều kiện ở bước thanh toán, đồng thời so sánh lịch sử giá trước khi đặt mua.</p>
            <nav class="flex flex-wrap gap-2.5" aria-label="Công cụ liên quan">
                <a class="btn btn-secondary" href="{{ route('converter.index') }}">Đổi link mua sắm</a>
                <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Mã giảm giá</a>
                <a class="btn btn-secondary" href="{{ route('seo.check-price') }}">Check giá sản phẩm</a>
                <a class="btn btn-secondary" href="{{ route('seo.price.index') }}">Lịch sử giá</a>
                <a class="btn btn-secondary" href="{{ route('articles.index') }}">Hướng dẫn hoàn tiền</a>
                <a class="btn btn-secondary" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a>
            </nav>
        </section>
    </div>
@endsection
