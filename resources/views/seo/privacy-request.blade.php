@extends('layouts.app')
@section('title', 'Theo dõi yêu cầu dữ liệu cá nhân')
@section('description', 'Xem trạng thái và lịch sử xử lý yêu cầu dữ liệu cá nhân của bạn.')
@section('content')
@php
    $statusTone = match ($record->status) {
        'closed' => 'success',
        'responded' => 'info',
        'reviewing' => 'warning',
        default => null,
    };
@endphp
<section class="mx-auto max-w-3xl space-y-6">
    <div class="space-y-4">
        <nav aria-label="Đường dẫn" class="stone-breadcrumb">
            <ol>
                <li><a href="{{ route('converter.index') }}">Trang chủ</a></li>
                <li aria-hidden="true">/</li>
                <li><a href="{{ route('seo.privacy-center') }}">Trung tâm quyền riêng tư</a></li>
                <li aria-hidden="true">/</li>
                <li><span aria-current="page">Chi tiết yêu cầu</span></li>
            </ol>
        </nav>

        <header class="space-y-4 border-b border-[var(--border)] pb-5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="page-title">{{ \App\Models\PrivacyRequest::KINDS[$record->kind] }}</h1>
                <a class="text-link inline-flex min-h-11 items-center text-sm" href="{{ route('seo.privacy-center') }}">Quay lại trung tâm quyền riêng tư</a>
            </div>
            <dl class="grid gap-3 sm:grid-cols-2">
                <div class="stone-card space-y-2">
                    <dt class="text-xs font-medium text-[var(--muted-foreground)]">Mã yêu cầu</dt>
                    <dd class="flex flex-wrap items-center justify-between gap-2">
                        <code class="break-all font-mono text-sm font-semibold text-[var(--foreground)]">{{ $record->reference }}</code>
                        <button
                            type="button"
                            class="btn btn-secondary btn-sm"
                            data-copy-text="{{ $record->reference }}"
                            data-copy-done="Đã chép"
                            data-copy-toast="Đã sao chép mã yêu cầu."
                            aria-label="Sao chép mã yêu cầu {{ $record->reference }}"
                        >
                            <x-ui-icon name="copy" />
                            <span data-copy-label>Sao chép</span>
                        </button>
                    </dd>
                </div>
                <div class="stone-card space-y-2">
                    <dt class="text-xs font-medium text-[var(--muted-foreground)]">Trạng thái</dt>
                    <dd>
                        <span class="record-status" @if($statusTone) data-tone="{{ $statusTone }}" @endif>
                            {{ \App\Models\PrivacyRequest::STATUSES[$record->status] }}
                        </span>
                    </dd>
                </div>
            </dl>
        </header>
    </div>

    <section class="legal-panel space-y-3">
        <h2 class="section-title">Nội dung</h2>
        <p class="legal-paragraph">{{ $record->message }}</p>
    </section>

    <section class="legal-panel space-y-4">
        <h2 class="section-title">Lịch sử xử lý</h2>
        <ol class="editorial-timeline">
            @foreach($events as $event)
                <li class="space-y-1.5">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="text-sm font-semibold text-[var(--foreground)]">{{ \App\Models\PrivacyRequest::STATUSES[$event->status] }}</h3>
                        <time class="text-xs text-[var(--muted-foreground)] tabular-nums" datetime="{{ $event->created_at->toIso8601String() }}">{{ $event->created_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</time>
                    </div>
                    <p class="legal-paragraph text-sm">{{ $event->message }}</p>
                </li>
            @endforeach
        </ol>
    </section>
</section>
@endsection
