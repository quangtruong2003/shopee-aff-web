@extends('layouts.app')
@section('title', $article->title)
@section('content')
<article class="mx-auto max-w-3xl space-y-5">
    <nav aria-label="Đường dẫn"><a class="text-link" href="{{ route('converter.index') }}">Trang chủ</a> / <a class="text-link" href="{{ route('articles.index') }}">Hướng dẫn</a></nav>
    <header class="space-y-3">
        <h1 class="page-title">{{ $article->title }}</h1>
        <p class="page-description">{{ $article->summary }}</p>
        <p class="text-sm">
            Tác giả: @if($article->publicAuthorName() === config('seo.identity.author'))<a class="text-link" href="{{ route('seo.about') }}#nguoi-phu-trach">{{ $article->publicAuthorName() }}</a>@else{{ $article->publicAuthorName() }}@endif
            · Xuất bản <time datetime="{{ $article->published_at->toIso8601String() }}">{{ $article->published_at->format('d/m/Y') }}</time>
            · Cập nhật <time datetime="{{ $article->updated_at->toIso8601String() }}">{{ $article->updated_at->format('d/m/Y') }}</time>
        </p>
    </header>
    <div class="article-copy space-y-4 leading-relaxed [&_h2]:text-xl [&_h2]:font-semibold [&_h3]:font-semibold [&_ul]:list-disc [&_ol]:list-decimal [&_ul]:pl-6 [&_ol]:pl-6 [&_a]:underline">
        {!! \Illuminate\Support\Str::markdown($article->body, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}
    </div>
    @if($related->isNotEmpty())
        <section class="space-y-3"><h2 class="section-title">Hướng dẫn liên quan</h2>
            @foreach($related as $item)<p><a class="text-link" href="{{ route('articles.show',['slug'=>$item->slug]) }}">{{ $item->title }}</a></p>@endforeach
        </section>
    @endif
    <p class="page-description">Nền tảng độc lập với Shopee. Tiền hoàn phụ thuộc vào điều kiện ghi nhận và xác nhận đơn hàng.</p>
    <p class="text-sm">Phát hiện thông tin chưa chính xác? <a class="text-link" href="{{ route('seo.contact') }}">Gửi góp ý và yêu cầu đính chính</a>.</p>
    <a class="btn btn-primary" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
</article>
@endsection
