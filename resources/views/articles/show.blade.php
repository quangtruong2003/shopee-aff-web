@extends('layouts.app')
@section('title', $article->title)
@section('description', $article->summary ?: $article->title)
@section('content')
<article class="mx-auto max-w-3xl space-y-5">
    <nav aria-label="Đường dẫn" class="text-sm">
        <ol class="flex flex-wrap items-center gap-2">
            <li><a class="text-link" href="{{ route('converter.index') }}">Trang chủ</a></li>
            <li aria-hidden="true">/</li>
            <li><a class="text-link" href="{{ route('articles.index') }}">Hướng dẫn</a></li>
        </ol>
    </nav>
    <header class="space-y-3 border-b border-[var(--border)] pb-5">
        <h1 class="page-title">{{ $article->title }}</h1>
        <p class="page-description">{{ $article->summary }}</p>
        <button type="button" class="btn btn-secondary btn-sm" data-copy-text="{{ rtrim(config('seo.origin'), '/').route('articles.show', ['slug' => $article->slug], false) }}" data-copy-toast="Đã sao chép đường dẫn bài hướng dẫn."><x-ui-icon name="copy" /><span data-copy-label>Chia sẻ bài hướng dẫn</span></button>
        <dl class="flex flex-wrap gap-x-5 gap-y-1 text-sm leading-6">
            <div class="flex gap-1.5"><dt class="text-[var(--muted-foreground)]">Tác giả</dt><dd>@if($article->publicAuthorName() === config('seo.identity.author'))<a class="text-link" href="{{ route('seo.about') }}#nguoi-phu-trach">{{ $article->publicAuthorName() }}</a>@else{{ $article->publicAuthorName() }}@endif</dd></div>
            <div class="flex gap-1.5"><dt class="text-[var(--muted-foreground)]">Xuất bản</dt><dd><time datetime="{{ $article->published_at->toIso8601String() }}">{{ $article->published_at->format('d/m/Y') }}</time></dd></div>
            <div class="flex gap-1.5"><dt class="text-[var(--muted-foreground)]">Cập nhật</dt><dd><time datetime="{{ $article->updated_at->toIso8601String() }}">{{ $article->updated_at->format('d/m/Y') }}</time></dd></div>
        </dl>
    </header>
    <div class="article-copy min-w-0 space-y-5 overflow-x-auto leading-relaxed [&_h2]:mt-8 [&_h2]:scroll-mt-24 [&_h2]:text-xl [&_h2]:font-semibold [&_h3]:mt-6 [&_h3]:font-semibold [&_ul]:list-disc [&_ol]:list-decimal [&_ul]:space-y-2 [&_ol]:space-y-2 [&_ul]:pl-6 [&_ol]:pl-6 [&_a]:font-medium [&_a]:text-[var(--accent-foreground)] [&_a]:underline [&_a]:underline-offset-4 [&_blockquote]:border-l-2 [&_blockquote]:border-[var(--border)] [&_blockquote]:pl-4 [&_blockquote]:text-[var(--muted-foreground)] [&_table]:w-full [&_table]:border-collapse [&_th]:border-b [&_th]:border-[var(--border)] [&_th]:p-2 [&_th]:text-left [&_td]:border-b [&_td]:border-[var(--border)] [&_td]:p-2">
        {!! \Illuminate\Support\Str::markdown($article->body, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}
    </div>
    @if($related->isNotEmpty())
        <section class="space-y-3 border-t border-[var(--border)] pt-5"><h2 class="section-title">Hướng dẫn liên quan</h2>
            <ul class="divide-y divide-[var(--border)]">
                @foreach($related as $item)
                    <li class="py-3 first:pt-0"><a class="text-link" href="{{ route('articles.show',['slug'=>$item->slug]) }}">{{ $item->title }}</a></li>
                @endforeach
            </ul>
        </section>
    @endif
    <aside class="legal-panel space-y-2 bg-[var(--muted)]" aria-label="Lưu ý về thông tin">
        <p class="page-description">Nền tảng độc lập với Shopee. Tiền hoàn phụ thuộc vào điều kiện ghi nhận và xác nhận đơn hàng.</p>
        <p class="text-sm">Phát hiện thông tin chưa chính xác? <a class="text-link" href="{{ route('seo.contact') }}">Gửi góp ý và yêu cầu đính chính</a>.</p>
    </aside>
    <footer class="border-t border-[var(--border)] pt-5">
        <a class="btn btn-primary w-full sm:w-auto" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
    </footer>
</article>
@endsection
