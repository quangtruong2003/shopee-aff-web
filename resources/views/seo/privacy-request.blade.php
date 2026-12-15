@extends('layouts.app')
@section('title', 'Theo dõi yêu cầu dữ liệu cá nhân')
@section('description', 'Xem trạng thái và lịch sử xử lý yêu cầu dữ liệu cá nhân của bạn.')
@section('content')
@php
    $statusToneClass = match ($record->status) {
        'closed' => 'bg-[var(--success-soft)] text-[var(--success)]',
        'responded' => 'bg-[var(--accent)] text-[var(--accent-foreground)]',
        'reviewing' => 'bg-[var(--warning-soft)] text-[var(--warning)]',
        default => 'bg-[var(--muted)] text-[var(--foreground)]',
    };
@endphp
<section class="mx-auto max-w-3xl space-y-5">
    <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]">
        <ol class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <li><a class="text-link inline-flex min-h-11 items-center" href="{{ route('converter.index') }}">Trang chủ</a></li>
            <li aria-hidden="true">/</li>
            <li><a class="text-link inline-flex min-h-11 items-center" href="{{ route('seo.privacy-center') }}">Trung tâm quyền riêng tư</a></li>
            <li aria-hidden="true">/</li>
            <li><span class="inline-flex min-h-11 items-center text-[var(--foreground)]" aria-current="page">Chi tiết yêu cầu</span></li>
        </ol>
    </nav>

    <header class="space-y-4 border-b border-[var(--border)] pb-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="page-title">{{ \App\Models\PrivacyRequest::KINDS[$record->kind] }}</h1>
            <a class="text-link inline-flex min-h-11 items-center text-sm" href="{{ route('seo.privacy-center') }}">Quay lại trung tâm quyền riêng tư</a>
        </div>
        <dl class="grid gap-3 sm:grid-cols-2">
            <div class="legal-panel space-y-2">
                <dt class="text-sm text-[var(--muted-foreground)]">Mã yêu cầu</dt>
                <dd class="flex flex-wrap items-center justify-between gap-2">
                    <code class="break-all font-mono text-sm font-semibold">{{ $record->reference }}</code>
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
            <div class="legal-panel space-y-2">
                <dt class="text-sm text-[var(--muted-foreground)]">Trạng thái</dt>
                <dd>
                    <span class="inline-flex items-center rounded-full px-3 py-1 text-sm font-semibold {{ $statusToneClass }}">
                        {{ \App\Models\PrivacyRequest::STATUSES[$record->status] }}
                    </span>
                </dd>
            </div>
        </dl>
    </header>

    <section class="legal-panel space-y-3">
        <h2 class="section-title">Nội dung</h2>
        <p class="legal-paragraph">{{ $record->message }}</p>
    </section>

    <section class="legal-panel space-y-4">
        <h2 class="section-title">Lịch sử xử lý</h2>
        <ol class="divide-y divide-[var(--border)]">
            @foreach($events as $event)
                <li class="space-y-2 py-4 first:pt-0 last:pb-0">
                    <h3 class="font-semibold">{{ \App\Models\PrivacyRequest::STATUSES[$event->status] }}</h3>
                    <time class="block text-sm text-[var(--muted-foreground)] tabular-nums" datetime="{{ $event->created_at->toIso8601String() }}">{{ $event->created_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</time>
                    <p class="legal-paragraph">{{ $event->message }}</p>
                </li>
            @endforeach
        </ol>
    </section>
</section>
@endsection
