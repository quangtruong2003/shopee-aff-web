@props(['title', 'sections', 'variant' => null])
<article @if($variant) data-page-variant="{{ $variant }}" @endif class="legal-document w-full mx-auto max-w-5xl space-y-6">
    <header class="space-y-3 border-b pb-5">
        <nav aria-label="Điều hướng" class="flex flex-wrap gap-2 text-sm"><a class="text-link" href="{{ route('converter.index') }}">Trang chủ</a><span>/</span><span>{{ $title }}</span></nav>
        <h1 class="page-title">{{ $title }}</h1>
        <p class="page-description">{{ $description }}</p>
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
