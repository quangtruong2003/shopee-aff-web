@if($guides->isNotEmpty())
    <section class="space-y-3 border-t border-[var(--border)] pt-5" aria-labelledby="seo-related-guides">
        <h2 class="section-title" id="seo-related-guides">Hướng dẫn mua sắm liên quan</h2>
        <ul class="space-y-2">
            @foreach($guides as $guide)
                <li><a class="text-link" href="{{ route('articles.show', ['slug' => $guide->slug]) }}">{{ $guide->title }}</a></li>
            @endforeach
        </ul>
        <a class="text-link text-sm" href="{{ route('articles.index') }}">Xem tất cả hướng dẫn</a>
    </section>
@endif
