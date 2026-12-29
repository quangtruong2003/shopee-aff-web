@extends('layouts.app')
@section('title', ($category->name ?? null) ? 'Hướng dẫn '.$category->name.' | Mua Sắm Hoàn Tiền' : 'Hướng dẫn mua sắm và hoàn tiền mua sắm')
@section('description', ($category->description ?? null) ?: 'Tìm hiểu cách mua sắm, kiểm tra ưu đãi và theo dõi tiền hoàn.')
@section('content')
@php
    $sections = [
        'quick-start' => '1. Bắt đầu mua sắm',
        'article-list' => '2. Bài viết đã xuất bản',
    ];
    $breadcrumbs = ($category ?? null)
        ? [['label' => 'Hướng dẫn', 'url' => route('articles.index')]]
        : [];
    $isAllActive = request()->routeIs('articles.index');
@endphp
<x-document-layout :title="($category->name ?? null) ?: 'Hướng dẫn hoàn tiền mua sắm'" :sections="$sections" :breadcrumbs="$breadcrumbs" illustration="guides">
    <x-slot:description>{{ ($category->description ?? null) ?: 'Tìm hiểu cách mua sắm, kiểm tra ưu đãi và theo dõi tiền hoàn.' }}</x-slot:description>

    <section id="quick-start" class="legal-panel space-y-4 bg-[var(--muted)]">
        <div class="space-y-3">
            <h2 class="section-title">{{ $sections['quick-start'] }}</h2>
            <p class="legal-paragraph">Đăng nhập, dán liên kết sản phẩm vào công cụ tạo link và mở link vừa tạo. Đơn hàng đủ điều kiện sẽ được ghi nhận sau khi hệ thống nhận dữ liệu đối soát.</p>
            <p class="legal-paragraph">Tiền hoàn không phải là khoản giảm trực tiếp khi thanh toán. Mã giảm giá và điều kiện áp dụng cần được xác nhận trên sàn đối tác.</p>
        </div>
        <div class="flex flex-wrap gap-2.5 pt-1">
            <a class="btn btn-primary" href="{{ route('converter.index') }}">Tạo link hoàn tiền <x-ui-icon name="arrow" /></a>
            <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Tra cứu voucher</a>
            <a class="btn btn-secondary" href="{{ route('deals.index') }}">Săn deal</a>
        </div>
    </section>

    <section id="article-list" class="space-y-5">
        <div class="space-y-3">
            <h2 class="section-title">{{ $sections['article-list'] }}</h2>
            <nav class="editorial-pills" aria-label="Chủ đề hướng dẫn">
                <a
                    class="editorial-pill"
                    href="{{ route('articles.index') }}"
                    @if($isAllActive) aria-current="page" @endif
                >Tất cả bài viết</a>
                @foreach($categories as $topic)
                    @php
                        $isTopicActive = ($category ?? null)?->is($topic) ?? false;
                    @endphp
                    <a
                        class="editorial-pill"
                        href="{{ route('articles.category', ['slug' => $topic->slug]) }}"
                        @if($isTopicActive) aria-current="page" @endif
                    >{{ $topic->name }}</a>
                @endforeach
            </nav>
        </div>

        <div class="stone-card divide-y divide-[var(--border)]">
            @forelse($articles as $article)
                <article class="grid gap-2 py-4 first:pt-0 last:pb-0">
                    <header class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1.5">
                        <div class="flex flex-wrap items-center gap-2 min-w-0">
                            <h3 class="text-[1.0625rem] font-semibold leading-snug tracking-[-0.015em] text-[var(--foreground)]">
                                <a class="inline-flex min-h-11 items-center text-inherit transition-colors hover:text-[var(--accent-foreground)]" href="{{ route('articles.show', ['slug' => $article->slug]) }}">{{ $article->title }}</a>
                            </h3>
                            @if($article->category)
                                <a class="editorial-tag" href="{{ route('articles.category', ['slug' => $article->category->slug]) }}">{{ $article->category->name }}</a>
                            @endif
                        </div>
                        <time class="text-xs font-medium text-[var(--muted-foreground)] tabular-nums" datetime="{{ $article->published_at->toIso8601String() }}">{{ $article->published_at->format('d/m/Y') }}</time>
                    </header>
                    <p class="text-sm leading-relaxed text-[var(--muted-foreground)] max-w-[66ch]">{{ $article->summary }}</p>
                </article>
            @empty
                <p class="page-description">Chưa có bài viết được duyệt. Bạn có thể sử dụng các công cụ mua sắm ở trên.</p>
            @endforelse
        </div>

        {{ $articles->links() }}
    </section>
</x-document-layout>
@endsection
