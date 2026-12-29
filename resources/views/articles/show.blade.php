@extends('layouts.app')
@section('title', $article->title)
@section('description', $article->summary ?: $article->title)
@section('content')
@php
    $hasToc = count($toc) >= 2;
    $canonicalUrl = app(\App\Services\SeoManager::class)->origin().route('articles.show', ['slug' => $article->slug], false);
@endphp
<article @class(['mx-auto w-full space-y-6', 'max-w-5xl' => $hasToc, 'max-w-3xl' => ! $hasToc])>
    <div class="space-y-4">
        <nav aria-label="Đường dẫn" class="stone-breadcrumb">
            <ol>
                <li><a href="{{ route('converter.index') }}">Trang chủ</a></li>
                <li aria-hidden="true">/</li>
                <li><a href="{{ route('articles.index') }}">Hướng dẫn</a></li>
                @if($article->category)
                    <li aria-hidden="true">/</li>
                    <li><a href="{{ route('articles.category', ['slug' => $article->category->slug]) }}">{{ $article->category->name }}</a></li>
                @endif
                <li aria-hidden="true">/</li>
                <li class="min-w-0 truncate"><span aria-current="page">{{ \Illuminate\Support\Str::limit($article->title, 56) }}</span></li>
            </ol>
        </nav>

        <header class="space-y-4 border-b border-[var(--border)] pb-6">
            <div class="flex flex-wrap items-center gap-2 text-xs">
                @if($article->category)
                    <a class="editorial-tag" href="{{ route('articles.category', ['slug' => $article->category->slug]) }}">{{ $article->category->name }}</a>
                @endif
                <span class="record-status num-tabular">
                    <x-ui-icon name="clock" />
                    <span>~{{ $readingMinutes }} phút đọc</span>
                </span>
            </div>

            <h1 class="page-title max-w-[26ch]">{{ $article->title }}</h1>
            <p class="page-description max-w-[66ch]">{{ $article->summary }}</p>

            <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                <dl class="flex flex-wrap gap-x-5 gap-y-1.5 text-sm leading-6">
                    <div class="flex gap-1.5">
                        <dt class="text-[var(--muted-foreground)]">Tác giả</dt>
                        <dd class="font-medium">@if($article->publicAuthorName() === config('seo.identity.author'))<a class="text-link" href="{{ route('seo.about') }}#nguoi-phu-trach">{{ $article->publicAuthorName() }}</a>@else{{ $article->publicAuthorName() }}@endif</dd>
                    </div>
                    <div class="flex gap-1.5">
                        <dt class="text-[var(--muted-foreground)]">Xuất bản</dt>
                        <dd class="tabular-nums"><time datetime="{{ $article->published_at->toIso8601String() }}">{{ $article->published_at->format('d/m/Y') }}</time></dd>
                    </div>
                    <div class="flex gap-1.5">
                        <dt class="text-[var(--muted-foreground)]">Cập nhật</dt>
                        <dd class="tabular-nums"><time datetime="{{ $article->updated_at->toIso8601String() }}">{{ $article->updated_at->format('d/m/Y') }}</time></dd>
                    </div>
                </dl>
                <button
                    type="button"
                    class="btn btn-secondary btn-sm"
                    data-copy-text="{{ $canonicalUrl }}"
                    data-copy-done="Đã sao chép"
                    data-copy-toast="Đã sao chép đường dẫn bài hướng dẫn."
                >
                    <x-ui-icon name="copy" />
                    <span data-copy-label>Chia sẻ bài hướng dẫn</span>
                </button>
            </div>
        </header>
    </div>

    <div @class(['editorial-reader-grid', 'editorial-reader-grid--toc' => $hasToc])>
        @if($hasToc)
            <nav aria-label="Mục lục bài viết" class="editorial-toc">
                <details open>
                    <summary>
                        <span>Nội dung chính</span>
                        <x-ui-icon name="chevron" />
                    </summary>
                    <ol>
                        @foreach($toc as $heading)
                            <li @class(['pl-3' => $heading['level'] === 3])>
                                <a href="#{{ $heading['id'] }}">{{ $heading['text'] }}</a>
                            </li>
                        @endforeach
                    </ol>
                </details>
            </nav>
        @endif

        <div class="editorial-reader-body min-w-0 space-y-8">
            <div class="article-copy">
                {!! $renderedBody !!}
            </div>

            <aside class="legal-panel space-y-2 bg-[var(--muted)]" aria-label="Lưu ý về thông tin">
                <p class="text-sm leading-relaxed text-[var(--muted-foreground)]">Nền tảng độc lập với sàn đối tác. Tiền hoàn phụ thuộc vào điều kiện ghi nhận và xác nhận đơn hàng.</p>
                <p class="text-sm">Phát hiện thông tin chưa chính xác? <a class="text-link" href="{{ route('seo.contact') }}">Gửi góp ý và yêu cầu đính chính</a>.</p>
            </aside>

            @if($related->isNotEmpty())
                <section class="space-y-3 border-t border-[var(--border)] pt-6" aria-labelledby="related-articles-heading">
                    <h2 id="related-articles-heading" class="section-title">Hướng dẫn liên quan</h2>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach($related as $item)
                            <a class="stone-card stone-card--interactive flex flex-col justify-between gap-2.5" href="{{ route('articles.show', ['slug' => $item->slug]) }}">
                                <span class="text-sm font-semibold leading-snug text-[var(--foreground)]">{{ $item->title }}</span>
                                <span class="flex items-center justify-between gap-2 text-xs text-[var(--muted-foreground)]">
                                    <time class="tabular-nums" datetime="{{ $item->published_at->toIso8601String() }}">{{ $item->published_at->format('d/m/Y') }}</time>
                                    <x-ui-icon name="arrow" class="text-[var(--accent-foreground)]" />
                                </span>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif

            <footer class="editorial-cta space-y-3">
                <div class="space-y-1">
                    <p class="text-base font-semibold text-[var(--foreground)]">Công cụ mua sắm hoàn tiền</p>
                    <p class="text-sm text-[var(--muted-foreground)]">Chuyển đổi link sản phẩm, tra cứu voucher và kiểm tra biến động giá trước khi đặt hàng.</p>
                </div>
                <nav class="flex flex-wrap gap-2" aria-label="Công cụ hoàn tiền">
                    <a class="btn btn-primary w-full sm:w-auto" href="{{ route('converter.index') }}">Tạo link hoàn tiền <x-ui-icon name="arrow" /></a>
                    <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Mã giảm giá</a>
                    <a class="btn btn-secondary" href="{{ route('deals.index') }}">Săn deal</a>
                    <a class="btn btn-secondary" href="{{ route('seo.price.index') }}">Lịch sử giá sản phẩm</a>
                    <a class="btn btn-secondary" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a>
                </nav>
            </footer>
        </div>
    </div>
</article>
@endsection
