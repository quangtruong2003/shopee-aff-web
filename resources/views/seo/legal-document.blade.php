@extends('layouts.app')
@section('title', $document->title)
@section('description', 'Phiên bản '.$document->version.' · Có hiệu lực từ '.$document->effective_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y').'.')
@section('content')
@php
    $sections = [];
    foreach ($document->sections as $section) {
        $sections['section-'.(count($sections) + 1)] = $section['title'];
    }
    $activeVersion = $currentVersion ?? $document->version;
    $viewingArchive = (bool) ($isArchived ?? false);
    $currentDocUrl = $document->kind === 'privacy' ? route('seo.privacy') : route('seo.terms');
    $contactSetting = $appSetting ?? \App\Models\AppSetting::current();
@endphp
<x-document-layout :title="$document->title" :sections="$sections">
    <x-slot:description>Phiên bản {{ $document->version }} · Hiệu lực từ <time datetime="{{ $document->effective_at->toIso8601String() }}">{{ $document->effective_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</time></x-slot:description>

    @if($viewingArchive)
        <aside class="stone-alert flex-wrap items-center justify-between gap-3" data-tone="warning" role="status">
            <div class="flex items-start gap-2.5 min-w-0 flex-1">
                <x-ui-icon name="info" />
                <p class="text-sm font-medium">Bạn đang xem phiên bản lưu trữ ({{ $document->version }}). Phiên bản hiện hành là <strong>{{ $activeVersion }}</strong>.</p>
            </div>
            <a class="btn btn-primary btn-sm" href="{{ $currentDocUrl }}">Xem phiên bản hiện hành</a>
        </aside>
    @endif

    @foreach($document->sections as $section)
        <section id="section-{{ $loop->iteration }}" class="space-y-3">
            <h2 class="section-title">{{ $section['title'] }}</h2>
            <p class="legal-paragraph">{{ $section['body'] }}</p>
        </section>
    @endforeach

    <section class="stone-card stone-card--subtle space-y-3">
        <h2 class="section-title">Liên hệ và tài liệu liên quan</h2>
        <div class="space-y-1.5 text-sm">
            <p>Người vận hành: <strong class="font-semibold">{{ $contactSetting->effectiveContactOperatorName() }}</strong>.</p>
            <p class="break-all">Email: <a class="text-link" href="mailto:{{ $contactSetting->effectiveContactEmail() }}">{{ $contactSetting->effectiveContactEmail() }}</a></p>
            <p class="tabular-nums">Zalo: <a class="text-link" href="https://zalo.me/{{ $contactSetting->effectiveContactZaloNumber() }}" rel="noopener noreferrer" target="_blank">{{ $contactSetting->effectiveContactZaloNumber() }}</a></p>
        </div>
        <nav class="flex flex-wrap gap-x-4 gap-y-1 border-t border-[var(--border)] pt-3" aria-label="Tài liệu pháp lý liên quan">
            <a class="text-link inline-flex min-h-11 items-center" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a>
            <a class="text-link inline-flex min-h-11 items-center" href="{{ route('seo.terms') }}">Điều khoản sử dụng</a>
            <a class="text-link inline-flex min-h-11 items-center" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a>
            <a class="text-link inline-flex min-h-11 items-center" href="{{ route('seo.privacy-center') }}">Trung tâm quyền riêng tư</a>
        </nav>
    </section>

    @if($versions->isNotEmpty())
        <section class="space-y-3 border-t border-[var(--border)] pt-5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="section-title">Lịch sử phiên bản</h2>
                @if($viewingArchive)
                    <a class="text-link inline-flex min-h-11 items-center text-sm" href="{{ $currentDocUrl }}">Quay lại bản hiện hành</a>
                @endif
            </div>
            <ul class="divide-y divide-[var(--border)]">
                @foreach($versions as $version)
                    @php
                        $isCurrent = $version->version === $activeVersion;
                        $isViewing = $version->version === $document->version;
                        $versionHref = route('legal.version', ['kind' => $document->kind, 'version' => $version->version]);
                    @endphp
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <a
                            class="text-link inline-flex min-h-11 items-center gap-2"
                            href="{{ $versionHref }}"
                            @if($isViewing) aria-current="page" @endif
                        >
                            <span>Phiên bản {{ $version->version }} · <time class="tabular-nums" datetime="{{ $version->effective_at->toIso8601String() }}">{{ $version->effective_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</time></span>
                        </a>
                        @if($isCurrent)
                            <span class="record-status" data-tone="success">Hiện hành</span>
                        @elseif($isViewing)
                            <span class="record-status">Đang xem</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</x-document-layout>
@endsection
