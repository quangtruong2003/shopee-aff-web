@extends('layouts.app')
@section('title', $article->title)
@section('description', $article->summary ?: $article->title)
@section('content')
<article class="mx-auto max-w-3xl space-y-6">
    <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]">
        <ol class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <li><a class="text-link inline-flex min-h-11 items-center" href="{{ route('converter.index') }}">Trang chủ</a></li>
            <li aria-hidden="true">/</li>
            <li><a class="text-link inline-flex min-h-11 items-center" href="{{ route('articles.index') }}">Hướng dẫn</a></li>
            @if($article->category)
                <li aria-hidden="true">/</li>
                <li><a class="text-link inline-flex min-h-11 items-center" href="{{ route('articles.category', ['slug' => $article->category->slug]) }}">{{ $article->category->name }}</a></li>
            @endif
            <li aria-hidden="true">/</li>
            <li class="min-w-0 truncate text-[var(--foreground)]"><span class="inline-flex min-h-11 items-center" aria-current="page">{{ \Illuminate\Support\Str::limit($article->title, 56) }}</span></li>
        </ol>
    </nav>

    <header class="space-y-4 border-b border-[var(--border)] pb-5">
        <div class="flex flex-wrap items-center gap-2 text-xs">
            @if($article->category)
                <a class="inline-flex min-h-11 items-center rounded-full bg-[var(--accent)] px-3.5 py-1 font-semibold text-[var(--accent-foreground)] transition-opacity hover:opacity-85 sm:min-h-8 sm:px-3" href="{{ route('articles.category', ['slug' => $article->category->slug]) }}">{{ $article->category->name }}</a>
            @endif
            <span class="inline-flex min-h-8 items-center rounded-full bg-[var(--muted)] px-3 py-1 font-medium text-[var(--muted-foreground)] tabular-nums">~{{ $readingMinutes }} phút đọc</span>
        </div>

        <h1 class="page-title">{{ $article->title }}</h1>
        <p class="page-description">{{ $article->summary }}</p>

        <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
            <dl class="flex flex-wrap gap-x-5 gap-y-1 text-sm leading-6">
                <div class="flex gap-1.5"><dt class="text-[var(--muted-foreground)]">Tác giả</dt><dd>@if($article->publicAuthorName() === config('seo.identity.author'))<a class="text-link" href="{{ route('seo.about') }}#nguoi-phu-trach">{{ $article->publicAuthorName() }}</a>@else{{ $article->publicAuthorName() }}@endif</dd></div>
                <div class="flex gap-1.5"><dt class="text-[var(--muted-foreground)]">Xuất bản</dt><dd class="tabular-nums"><time datetime="{{ $article->published_at->toIso8601String() }}">{{ $article->published_at->format('d/m/Y') }}</time></dd></div>
                <div class="flex gap-1.5"><dt class="text-[var(--muted-foreground)]">Cập nhật</dt><dd class="tabular-nums"><time datetime="{{ $article->updated_at->toIso8601String() }}">{{ $article->updated_at->format('d/m/Y') }}</time></dd></div>
            </dl>
            <button type="button" class="btn btn-secondary btn-sm" data-copy-text="{{ app(\App\Services\SeoManager::class)->origin().route('articles.show', ['slug' => $article->slug], false) }}" data-copy-toast="Đã sao chép đường dẫn bài hướng dẫn."><x-ui-icon name="copy" /><span data-copy-label>Chia sẻ bài hướng dẫn</span></button>
        </div>
    </header>

    @if(count($toc) >= 2)
        <nav aria-label="Mục lục bài viết" class="legal-panel space-y-2 bg-[var(--muted)]">
            <p class="text-sm font-semibold text-[var(--foreground)]">Nội dung chính</p>
            <ol class="space-y-1 text-sm">
                @foreach($toc as $heading)
                    <li @class(['pl-4' => $heading['level'] === 3])>
                        <a class="text-link inline-flex min-h-11 items-center py-1" href="#{{ $heading['id'] }}">{{ $heading['text'] }}</a>
                    </li>
                @endforeach
            </ol>
        </nav>
    @endif

    <div class="article-copy min-w-0 space-y-5 leading-relaxed [&_h2]:mt-8 [&_h2]:scroll-mt-24 [&_h2]:text-xl [&_h2]:font-semibold [&_h3]:mt-6 [&_h3]:scroll-mt-24 [&_h3]:text-lg [&_h3]:font-semibold [&_ul]:list-disc [&_ol]:list-decimal [&_ul]:space-y-2 [&_ol]:space-y-2 [&_ul]:pl-6 [&_ol]:pl-6 [&_a]:font-medium [&_a]:text-[var(--accent-foreground)] [&_a]:underline [&_a]:underline-offset-4 [&_blockquote]:border-l-2 [&_blockquote]:border-[var(--primary)] [&_blockquote]:bg-[var(--muted)] [&_blockquote]:px-4 [&_blockquote]:py-2.5 [&_blockquote]:text-[var(--muted-foreground)] [&_code]:rounded [&_code]:bg-[var(--muted)] [&_code]:px-1.5 [&_code]:py-0.5 [&_code]:text-[0.875em] [&_pre]:overflow-x-auto [&_pre]:rounded-lg [&_pre]:border [&_pre]:border-[var(--border)] [&_pre]:bg-[var(--muted)] [&_pre]:p-4 [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_img]:h-auto [&_img]:max-w-full [&_img]:rounded-lg [&_img]:border [&_img]:border-[var(--border)] [&_hr]:my-6 [&_hr]:border-[var(--border)] [&_table]:w-full [&_table]:border-collapse [&_th]:border-b [&_th]:border-[var(--border)] [&_th]:bg-[var(--muted)] [&_th]:px-3 [&_th]:py-2 [&_th]:text-left [&_th]:text-sm [&_th]:font-semibold [&_td]:border-b [&_td]:border-[var(--border)] [&_td]:px-3 [&_td]:py-2 [&_td]:text-sm">
        {!! $renderedBody !!}
    </div>

    @if($related->isNotEmpty())
        <section class="space-y-3 border-t border-[var(--border)] pt-6" aria-labelledby="related-articles-heading">
            <h2 id="related-articles-heading" class="section-title">Hướng dẫn liên quan</h2>
            <ul class="divide-y divide-[var(--border)]">
                @foreach($related as $item)
                    <li>
                        <a class="text-link flex min-h-11 items-center justify-between gap-3 py-2" href="{{ route('articles.show', ['slug' => $item->slug]) }}">
                            <span>{{ $item->title }}</span>
                            <time class="shrink-0 text-xs font-normal text-[var(--muted-foreground)] tabular-nums" datetime="{{ $item->published_at->toIso8601String() }}">{{ $item->published_at->format('d/m/Y') }}</time>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <aside class="legal-panel space-y-2 bg-[var(--muted)]" aria-label="Lưu ý về thông tin">
        <p class="page-description">Nền tảng độc lập với Shopee. Tiền hoàn phụ thuộc vào điều kiện ghi nhận và xác nhận đơn hàng.</p>
        <p class="text-sm">Phát hiện thông tin chưa chính xác? <a class="text-link" href="{{ route('seo.contact') }}">Gửi góp ý và yêu cầu đính chính</a>.</p>
    </aside>

    <footer class="space-y-3 border-t border-[var(--border)] pt-5">
        <p class="text-sm font-semibold text-[var(--foreground)]">Công cụ mua sắm hoàn tiền Shopee</p>
        <nav class="flex flex-wrap gap-2" aria-label="Công cụ hoàn tiền">
            <a class="btn btn-primary w-full sm:w-auto" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
            <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Mã giảm giá Shopee</a>
            <a class="btn btn-secondary" href="{{ route('deals.index') }}">Săn deal Shopee</a>
            <a class="btn btn-secondary" href="{{ route('seo.price.index') }}">Lịch sử giá Shopee</a>
            <a class="btn btn-secondary" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a>
        </nav>
    </footer>
</article>
@endsection
