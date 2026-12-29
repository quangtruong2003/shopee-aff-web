@props(['title', 'sections', 'variant' => null, 'breadcrumbs' => [], 'illustration' => null, 'heroCompact' => false])
@php
    $artConfig = match ($illustration) {
        'guides' => [
            'src' => \App\Support\PublicAsset::url('brand/guides.webp'),
            'srcset' => \App\Support\PublicAsset::url('brand/guides-sm.webp').' 240w, '.\App\Support\PublicAsset::url('brand/guides.webp').' 540w',
            'sizes' => $heroCompact ? '(max-width: 960px) 22vw, 164px' : '(max-width: 960px) 25vw, 210px',
            'width' => 540,
            'height' => 270,
        ],
        default => null,
    };
@endphp
<article @if($variant) data-page-variant="{{ $variant }}" @endif class="legal-document w-full mx-auto max-w-6xl space-y-7">
    <div class="space-y-4">
        <nav aria-label="Đường dẫn" class="stone-breadcrumb">
            <ol>
                <li><a href="{{ route('converter.index') }}">Trang chủ</a></li>
                @foreach($breadcrumbs as $crumb)
                    <li aria-hidden="true">/</li>
                    <li>
                        @if(!empty($crumb['url']))
                            <a href="{{ $crumb['url'] }}">{{ $crumb['label'] }}</a>
                        @else
                            <span>{{ $crumb['label'] }}</span>
                        @endif
                    </li>
                @endforeach
                <li aria-hidden="true">/</li>
                <li><span aria-current="page">{{ $title }}</span></li>
            </ol>
        </nav>

        @if($artConfig)
            <header @class(['stone-doc-hero', 'stone-doc-hero--compact' => $heroCompact])>
                <div class="stone-doc-hero-copy">
                    <h1 class="page-title">{{ $title }}</h1>
                    <p class="page-description max-w-[64ch]">{{ $description }}</p>
                </div>
                <img
                    class="stone-doc-hero-art"
                    src="{{ $artConfig['src'] }}"
                    srcset="{{ $artConfig['srcset'] }}"
                    sizes="{{ $artConfig['sizes'] }}"
                    width="{{ $artConfig['width'] }}"
                    height="{{ $artConfig['height'] }}"
                    alt=""
                    decoding="async"
                    fetchpriority="high"
                >
            </header>
        @else
            <header class="space-y-3 border-b border-[var(--border)] pb-6">
                <h1 class="page-title">{{ $title }}</h1>
                <p class="page-description max-w-[68ch]">{{ $description }}</p>
            </header>
        @endif
    </div>

    <div class="legal-document-grid">
        <nav aria-label="Mục lục" class="legal-toc">
            <h2 class="section-title legal-toc-heading">Mục lục</h2>
            <button type="button" class="legal-toc-toggle" data-legal-toc-toggle aria-expanded="false" aria-controls="legal-toc-list"><span><strong>Mục lục</strong><span data-legal-current class="legal-current-label"></span></span><x-ui-icon name="chevron" /></button>
            <ol id="legal-toc-list">
                @foreach($sections as $id => $label)
                    <li><a class="text-link" href="#{{ $id }}">{{ $label }}</a></li>
                @endforeach
            </ol>
        </nav>
        <div class="space-y-7 min-w-0">
            {{ $slot }}
        </div>
    </div>
</article>
