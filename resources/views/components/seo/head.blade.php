@props(['seo', 'brand'])
@php
    $seoSetting = \App\Models\AppSetting::current();
    $googleVerification = $seoSetting->effectiveSeoGoogleVerification();
    $bingVerification = $seoSetting->effectiveSeoBingVerification();
@endphp
<title data-seo>{{ $seo['title'] }}</title>
@if(app(\App\Services\InternalAnalyticsService::class)->eligible(request()) && ($group=\App\Services\InternalAnalyticsService::PAGES[request()->route()?->getName()] ?? null))
    <meta data-seo name="internal-analytics-page" content="{{ $group }}">
    <meta data-seo name="internal-analytics-enabled" content="1">
@endif
@if($analyticsId = app(\App\Services\SeoManager::class)->analyticsId(request()))
    <meta data-seo name="analytics-id" content="{{ $analyticsId }}">
    @if(!auth()->check() && $seo['canonical'] && str_starts_with($seo['robots'], 'index,'))
        <meta data-seo name="analytics-page" content="{{ $seo['canonical'] }}">
    @endif
@endif
@if(app(\App\Services\SeoManager::class)->isProductionHost(request()))
    @if($googleVerification)
        <meta data-seo name="google-site-verification" content="{{ $googleVerification }}">
    @endif
    @if($bingVerification)
        <meta data-seo name="msvalidate.01" content="{{ $bingVerification }}">
    @endif
    <link data-seo rel="alternate" type="application/rss+xml" title="{{ $seoSetting->effectiveSeoRssTitle() }}" href="{{ route('seo.rss') }}">
@endif
<meta data-seo name="description" content="{{ $seo['description'] }}">
<meta data-seo name="robots" content="{{ $seo['robots'] }}">
@if($seo['canonical'])
    <link data-seo rel="canonical" href="{{ $seo['canonical'] }}">
    <meta data-seo property="og:url" content="{{ $seo['canonical'] }}">
@endif
<meta data-seo property="og:type" content="{{ $seo['type'] ?? 'website' }}">
<meta data-seo property="og:locale" content="vi_VN">
<meta data-seo property="og:site_name" content="{{ $seoSetting->effectiveSeoSiteName() }}">
<meta data-seo property="og:title" content="{{ $seo['title'] }}">
<meta data-seo property="og:description" content="{{ $seo['description'] }}">
<meta data-seo property="og:image" content="{{ $seo['image'] }}">
<meta data-seo name="twitter:card" content="summary">
<meta data-seo name="twitter:title" content="{{ $seo['title'] }}">
<meta data-seo name="twitter:description" content="{{ $seo['description'] }}">
<meta data-seo name="twitter:image" content="{{ $seo['image'] }}">
@if($seo['schema'])
    <script data-seo type="application/ld+json">{!! json_encode($seo['schema'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !!}</script>
@endif
