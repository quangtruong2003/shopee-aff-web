@extends('layouts.app')
@section('title', $document->title)
@section('description', 'Phiên bản '.$document->version.' · Có hiệu lực từ '.$document->effective_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y').'.')
@section('content')
@php
    $sections = [];
    foreach ($document->sections as $section) {
        $sections['section-'.(count($sections) + 1)] = $section['title'];
    }
    $contactSetting = $appSetting ?? \App\Models\AppSetting::current();
@endphp
<x-document-layout :title="$document->title" :sections="$sections">
    <x-slot:description>Phiên bản {{ $document->version }} · Hiệu lực từ <time datetime="{{ $document->effective_at->toIso8601String() }}">{{ $document->effective_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</time></x-slot:description>
    @foreach($document->sections as $section)
        <section id="section-{{ $loop->iteration }}" class="space-y-3">
            <h2 class="section-title">{{ $section['title'] }}</h2>
            <p class="legal-paragraph">{{ $section['body'] }}</p>
        </section>
    @endforeach
    <section class="border-t border-[var(--border)] pt-5 space-y-3">
        <h2 class="section-title">Liên hệ và tài liệu liên quan</h2>
        <p>Người vận hành: {{ $contactSetting->effectiveContactOperatorName() }}.</p>
        <p class="break-all">Email: <a class="text-link" href="mailto:{{ $contactSetting->effectiveContactEmail() }}">{{ $contactSetting->effectiveContactEmail() }}</a></p>
        <p>Zalo: <a class="text-link" href="https://zalo.me/{{ $contactSetting->effectiveContactZaloNumber() }}" rel="noopener noreferrer" target="_blank">{{ $contactSetting->effectiveContactZaloNumber() }}</a></p>
        <nav class="flex flex-wrap gap-4"><a class="text-link" href="{{ route('seo.privacy') }}">Chính sách bảo mật</a><a class="text-link" href="{{ route('seo.terms') }}">Điều khoản sử dụng</a><a class="text-link" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a><a class="text-link" href="{{ route('seo.privacy-center') }}">Trung tâm quyền riêng tư</a></nav>
    </section>
    @if($versions->isNotEmpty())
        <section class="space-y-3 border-t border-[var(--border)] pt-5">
            <h2 class="section-title">Lịch sử phiên bản</h2>
            <ul class="divide-y divide-[var(--border)]">
                @foreach($versions as $version)
                    <li class="py-3 first:pt-0"><a class="text-link" href="{{ route('legal.version', ['kind' => $document->kind, 'version' => $version->version]) }}">Phiên bản {{ $version->version }} — {{ $version->effective_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</a></li>
                @endforeach
            </ul>
        </section>
    @endif
</x-document-layout>
@endsection
