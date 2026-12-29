<header class="sp-conv-hero">
    <div class="sp-conv-hero-copy">
        @if ($isShell)
            <p class="page-title" data-shell-h1>{{ $converterSettings->effectiveHomeHeroTitle() }}</p>
        @else
            <h1 class="page-title">{{ $converterSettings->effectiveHomeHeroTitle() }}</h1>
        @endif
        <p class="sp-conv-subtitle">{{ $converterSettings->effectiveHomeHeroSubtitle() }}</p>
    </div>
    <img src="{{ \App\Support\PublicAsset::url('brand/converter.webp') }}"
        srcset="{{ \App\Support\PublicAsset::url('brand/converter-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/converter.webp') }} 540w"
        sizes="(max-width: 960px) 25vw, 240px" width="540" height="270" alt="" fetchpriority="high">
</header>
