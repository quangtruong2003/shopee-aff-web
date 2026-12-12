@extends('layouts.app')
@section('title', 'Hướng dẫn mua sắm và hoàn tiền Shopee')
@section('content')
@php
    $sections = [
        'quick-start' => '1. Bắt đầu mua sắm',
        'article-list' => '2. Bài viết đã xuất bản',
    ];
@endphp
<x-document-layout :title="$category->name ?? 'Hướng dẫn hoàn tiền Shopee'" :sections="$sections">
    <x-slot:description>{{ $category->description ?? 'Tìm hiểu cách mua sắm, kiểm tra ưu đãi và theo dõi tiền hoàn.' }}</x-slot:description>
    <section id="quick-start" class="space-y-3">
        <h2 class="section-title">{{ $sections['quick-start'] }}</h2>
        <p class="legal-paragraph">Đăng nhập, dán liên kết sản phẩm Shopee vào công cụ tạo link và mở link vừa tạo. Đơn hàng đủ điều kiện sẽ được ghi nhận sau khi hệ thống nhận dữ liệu đối soát.</p>
        <p class="legal-paragraph">Tiền hoàn không phải là khoản giảm trực tiếp khi thanh toán. Mã giảm giá và điều kiện áp dụng cần được xác nhận trên Shopee.</p>
        <div class="flex flex-wrap gap-3">
            <a class="text-link" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
            <a class="text-link" href="{{ route('vouchers.index') }}">Tra cứu voucher</a>
            <a class="text-link" href="{{ route('deals.index') }}">Săn deal Shopee</a>
        </div>
    </section>
    <nav class="flex flex-wrap gap-3" aria-label="Chủ đề hướng dẫn">
        <a class="text-link" href="{{ route('articles.index') }}">Tất cả bài viết</a>
        @foreach($categories as $topic)
            <a class="text-link" href="{{ route('articles.category',['slug'=>$topic->slug]) }}">{{ $topic->name }}</a>
        @endforeach
    </nav>
    <section id="article-list" class="space-y-3">
        <h2 class="section-title">{{ $sections['article-list'] }}</h2>
        @forelse($articles as $article)
            <article class="space-y-2">
                <h3 class="font-semibold"><a class="text-link" href="{{ route('articles.show', ['slug' => $article->slug]) }}">{{ $article->title }}</a></h3>
                <p class="legal-paragraph">{{ $article->summary }}</p>
                <time datetime="{{ $article->published_at->toIso8601String() }}">{{ $article->published_at->format('d/m/Y') }}</time>
            </article>
        @empty
            <p class="page-description">Chưa có bài viết được duyệt. Anh/chị có thể sử dụng các công cụ mua sắm ở trên.</p>
        @endforelse
        {{ $articles->links() }}
    </section>
</x-document-layout>
@endsection
