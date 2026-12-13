@extends('layouts.app')
@section('title', 'Theo dõi yêu cầu dữ liệu cá nhân')
@section('description', 'Xem trạng thái và lịch sử xử lý yêu cầu dữ liệu cá nhân của bạn.')
@section('content')
<section class="mx-auto max-w-3xl space-y-5">
    <a class="text-link" href="{{ route('seo.privacy-center') }}">Quay lại trung tâm quyền riêng tư</a>
    <header class="space-y-4 border-b border-[var(--border)] pb-5">
        <h1 class="page-title">{{ \App\Models\PrivacyRequest::KINDS[$record->kind] }}</h1>
        <dl class="grid gap-3 sm:grid-cols-2">
            <div class="legal-panel space-y-1"><dt class="text-sm text-[var(--muted-foreground)]">Mã yêu cầu</dt><dd class="break-all font-semibold">{{ $record->reference }}</dd></div>
            <div class="legal-panel space-y-1"><dt class="text-sm text-[var(--muted-foreground)]">Trạng thái</dt><dd class="font-semibold">{{ \App\Models\PrivacyRequest::STATUSES[$record->status] }}</dd></div>
        </dl>
    </header>
    <section class="legal-panel space-y-3"><h2 class="section-title">Nội dung</h2><p class="legal-paragraph">{{ $record->message }}</p></section>
    <section class="legal-panel space-y-4">
        <h2 class="section-title">Lịch sử xử lý</h2>
        <ol class="divide-y divide-[var(--border)]">
            @foreach($events as $event)
                <li class="space-y-2 py-4 first:pt-0 last:pb-0">
                    <h3 class="font-semibold">{{ \App\Models\PrivacyRequest::STATUSES[$event->status] }}</h3>
                    <time class="block text-sm text-[var(--muted-foreground)]" datetime="{{ $event->created_at->toIso8601String() }}">{{ $event->created_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</time>
                    <p class="legal-paragraph">{{ $event->message }}</p>
                </li>
            @endforeach
        </ol>
    </section>
</section>
@endsection
