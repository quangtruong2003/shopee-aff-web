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
@if(!empty($seo['hreflang']))
    <link data-seo rel="alternate" hreflang="vi-VN" href="{{ $seo['hreflang'] }}">
    <link data-seo rel="alternate" hreflang="x-default" href="{{ $seo['hreflang'] }}">
@endif
@if(!empty($seo['prev']))
    <link data-seo rel="prev" href="{{ $seo['prev'] }}">
@endif
@if(!empty($seo['next']))
    <link data-seo rel="next" href="{{ $seo['next'] }}">
@endif
<meta data-seo property="og:type" content="{{ $seo['type'] ?? 'website' }}">
<meta data-seo property="og:locale" content="vi_VN">
<meta data-seo property="og:site_name" content="{{ $seoSetting->effectiveSeoSiteName() }}">
<meta data-seo property="og:title" content="{{ $seo['title'] }}">
<meta data-seo property="og:description" content="{{ $seo['description'] }}">
<meta data-seo property="og:image" content="{{ $seo['image'] }}">
@if(!empty($seo['image_width']))
    <meta data-seo property="og:image:width" content="{{ $seo['image_width'] }}">
@endif
@if(!empty($seo['image_height']))
    <meta data-seo property="og:image:height" content="{{ $seo['image_height'] }}">
@endif
@if(!empty($seo['image_alt']))
    <meta data-seo property="og:image:alt" content="{{ $seo['image_alt'] }}">
@endif
@if(!empty($seo['article']))
    <meta data-seo property="article:published_time" content="{{ $seo['article']['published_time'] }}">
    <meta data-seo property="article:modified_time" content="{{ $seo['article']['modified_time'] }}">
    @if(!empty($seo['article']['section']))
        <meta data-seo property="article:section" content="{{ $seo['article']['section'] }}">
    @endif
@endif
<meta data-seo name="twitter:card" content="{{ $seo['twitter_card'] ?? 'summary_large_image' }}">
<meta data-seo name="twitter:title" content="{{ $seo['title'] }}">
<meta data-seo name="twitter:description" content="{{ $seo['description'] }}">
<meta data-seo name="twitter:image" content="{{ $seo['image'] }}">
@if(!empty($seo['image_alt']))
    <meta data-seo name="twitter:image:alt" content="{{ $seo['image_alt'] }}">
@endif
@if($seo['schema'])
    <script data-seo type="application/ld+json">{!! json_encode($seo['schema'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !!}</script>
@endif
