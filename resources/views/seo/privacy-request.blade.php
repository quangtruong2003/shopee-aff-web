@extends('layouts.app')
@section('title', 'Theo dõi yêu cầu dữ liệu cá nhân')
@section('content')
<section class="mx-auto max-w-3xl space-y-5">
    <a class="text-link" href="{{ route('seo.privacy-center') }}">Quay lại trung tâm quyền riêng tư</a>
    <h1 class="page-title">{{ \App\Models\PrivacyRequest::KINDS[$record->kind] }}</h1>
    <p class="break-all">Mã yêu cầu: {{ $record->reference }}</p>
    <p>Trạng thái: {{ \App\Models\PrivacyRequest::STATUSES[$record->status] }}</p>
    <section class="legal-panel space-y-2"><h2 class="section-title">Nội dung</h2><p class="legal-paragraph">{{ $record->message }}</p></section>
    <section class="legal-panel space-y-4"><h2 class="section-title">Lịch sử xử lý</h2>@foreach($events as $event)<div class="border-b pb-3 space-y-1"><p class="font-semibold">{{ \App\Models\PrivacyRequest::STATUSES[$event->status] }}</p><p class="text-sm">{{ $event->created_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</p><p class="legal-paragraph">{{ $event->message }}</p></div>@endforeach</section>
</section>
@endsection
