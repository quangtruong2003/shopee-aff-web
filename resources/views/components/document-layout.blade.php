@props(['title', 'sections', 'variant' => null, 'breadcrumbs' => []])
<article @if($variant) data-page-variant="{{ $variant }}" @endif class="legal-document w-full mx-auto max-w-6xl space-y-7">
    <header class="space-y-3 border-b border-[var(--border)] pb-6">
        <nav aria-label="Đường dẫn" class="page-breadcrumb text-sm">
            <ol class="flex flex-wrap items-center gap-x-2 gap-y-1">
                <li><a class="text-link inline-flex min-h-11 items-center" href="{{ route('converter.index') }}">Trang chủ</a></li>
                @foreach($breadcrumbs as $crumb)
                    <li aria-hidden="true" class="text-[var(--muted-foreground)]">/</li>
                    <li>
                        @if(!empty($crumb['url']))
                            <a class="text-link inline-flex min-h-11 items-center" href="{{ $crumb['url'] }}">{{ $crumb['label'] }}</a>
                        @else
                            <span class="inline-flex min-h-11 items-center text-[var(--muted-foreground)]">{{ $crumb['label'] }}</span>
                        @endif
                    </li>
                @endforeach
                <li aria-hidden="true" class="text-[var(--muted-foreground)]">/</li>
                <li><span class="inline-flex min-h-11 items-center text-[var(--muted-foreground)]" aria-current="page">{{ $title }}</span></li>
            </ol>
        </nav>
        <h1 class="page-title">{{ $title }}</h1>
        <p class="page-description max-w-[68ch]">{{ $description }}</p>
    </header>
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
        <div class="space-y-6 min-w-0">
            {{ $slot }}
        </div>
    </div>
</article>
