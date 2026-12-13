@extends('layouts.app')
@section('title', ($category->name ?? null) ? 'Hướng dẫn '.$category->name.' | Hoàn Tiền Shopee' : 'Hướng dẫn mua sắm và hoàn tiền Shopee')
@section('description', ($category->description ?? null) ?: 'Tìm hiểu cách mua sắm, kiểm tra ưu đãi và theo dõi tiền hoàn.')
@section('content')
@php
    $sections = [
        'quick-start' => '1. Bắt đầu mua sắm',
        'article-list' => '2. Bài viết đã xuất bản',
    ];
@endphp
<x-document-layout :title="($category->name ?? null) ?: 'Hướng dẫn hoàn tiền Shopee'" :sections="$sections">
    <x-slot:description>{{ ($category->description ?? null) ?: 'Tìm hiểu cách mua sắm, kiểm tra ưu đãi và theo dõi tiền hoàn.' }}</x-slot:description>
    <section id="quick-start" class="legal-panel space-y-4 bg-[var(--muted)]">
        <div class="space-y-3">
            <h2 class="section-title">{{ $sections['quick-start'] }}</h2>
            <p class="legal-paragraph">Đăng nhập, dán liên kết sản phẩm Shopee vào công cụ tạo link và mở link vừa tạo. Đơn hàng đủ điều kiện sẽ được ghi nhận sau khi hệ thống nhận dữ liệu đối soát.</p>
            <p class="legal-paragraph">Tiền hoàn không phải là khoản giảm trực tiếp khi thanh toán. Mã giảm giá và điều kiện áp dụng cần được xác nhận trên Shopee.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a class="btn btn-primary" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
            <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Tra cứu voucher</a>
            <a class="btn btn-secondary" href="{{ route('deals.index') }}">Săn deal Shopee</a>
        </div>
    </section>
    <nav class="flex flex-wrap gap-2" aria-label="Chủ đề hướng dẫn">
        <a class="btn btn-secondary aria-[current=page]:border-[var(--primary)] aria-[current=page]:bg-[var(--accent)] aria-[current=page]:text-[var(--accent-foreground)]" href="{{ route('articles.index') }}" @if(request()->routeIs('articles.index')) aria-current="page" @endif>Tất cả bài viết</a>
        @foreach($categories as $topic)
            <a class="btn btn-secondary aria-[current=page]:border-[var(--primary)] aria-[current=page]:bg-[var(--accent)] aria-[current=page]:text-[var(--accent-foreground)]" href="{{ route('articles.category',['slug'=>$topic->slug]) }}" @if(($category ?? null)?->is($topic)) aria-current="page" @endif>{{ $topic->name }}</a>
        @endforeach
    </nav>
    <section id="article-list" class="space-y-4">
        <h2 class="section-title">{{ $sections['article-list'] }}</h2>
        <div class="space-y-4">
            @forelse($articles as $article)
                <article class="space-y-2 border-t border-[var(--border)] pt-4 first:border-0 first:pt-0">
                    <header class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                        <h3 class="font-semibold"><a class="text-link" href="{{ route('articles.show', ['slug' => $article->slug]) }}">{{ $article->title }}</a></h3>
                        <time class="text-sm text-[var(--muted-foreground)]" datetime="{{ $article->published_at->toIso8601String() }}">{{ $article->published_at->format('d/m/Y') }}</time>
                    </header>
                    <p class="legal-paragraph">{{ $article->summary }}</p>
                </article>
            @empty
                <p class="legal-panel page-description">Chưa có bài viết được duyệt. Anh/chị có thể sử dụng các công cụ mua sắm ở trên.</p>
            @endforelse
        </div>
        {{ $articles->links() }}
    </section>
</x-document-layout>
@endsection
