@extends('layouts.app')
@section('title', $document->title)
@section('content')
<article class="legal-document mx-auto max-w-5xl space-y-6">
    <header class="space-y-3 border-b pb-5">
        <nav aria-label="Điều hướng" class="flex flex-wrap gap-2 text-sm"><a class="text-link" href="{{ route('converter.index') }}">Trang chủ</a><span>/</span><span>{{ $document->title }}</span></nav>
        <h1 class="page-title">{{ $document->title }}</h1>
        <p class="page-description">Phiên bản {{ $document->version }} · Hiệu lực từ <time datetime="{{ $document->effective_at->toIso8601String() }}">{{ $document->effective_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</time></p>
    </header>
    <div class="legal-document-grid">
        <nav aria-label="Mục lục" class="legal-toc">
            <h2 class="section-title legal-toc-heading">Mục lục</h2>
            <button type="button" class="legal-toc-toggle" data-legal-toc-toggle aria-expanded="false" aria-controls="legal-toc-list"><span><strong>Mục lục</strong><span data-legal-current class="legal-current-label"></span></span><x-ui-icon name="chevron" /></button>
            <ol id="legal-toc-list">
                @foreach($document->sections as $section)
                    <li><a class="text-link" href="#section-{{ $loop->iteration }}">{{ $section['title'] }}</a></li>
                @endforeach
            </ol>
        </nav>
        <div class="space-y-6 min-w-0">
            @foreach($document->sections as $section)
                <section id="section-{{ $loop->iteration }}" class="space-y-3">
                    <h2 class="section-title">{{ $section['title'] }}</h2>
                    <p class="legal-paragraph">{{ $section['body'] }}</p>
                </section>
            @endforeach
            <section class="border-t pt-5 space-y-3">
                <h2 class="section-title">Liên hệ và tài liệu liên quan</h2>
                <p>Người vận hành: {{ config('seo.identity.operator') }}.</p>
                <p class="break-all">Email: <a class="text-link" href="mailto:{{ config('seo.identity.email') }}">{{ config('seo.identity.email') }}</a></p>
                <p>Zalo: <a class="text-link" href="https://zalo.me/{{ config('seo.identity.zalo_number') }}" rel="noopener noreferrer" target="_blank">{{ config('seo.identity.zalo_number') }}</a></p>
                <nav class="flex flex-wrap gap-4"><a class="text-link" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a><a class="text-link" href="{{ route('seo.terms') }}">Điều khoản sử dụng</a><a class="text-link" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a><a class="text-link" href="{{ route('seo.privacy-center') }}">Trung tâm quyền riêng tư</a></nav>
            </section>
            @if($versions->isNotEmpty())
                <section class="space-y-2 border-t pt-5">
                    <h2 class="section-title">Lịch sử phiên bản</h2>
                    @foreach($versions as $version)
                        <p><a class="text-link" href="{{ route('legal.version', ['kind' => $document->kind, 'version' => $version->version]) }}">Phiên bản {{ $version->version }} — {{ $version->effective_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</a></p>
                    @endforeach
                </section>
            @endif
        </div>
    </div>
</article>
@endsection
