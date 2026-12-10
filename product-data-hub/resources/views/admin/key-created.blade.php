@extends('admin.layout')
@section('title', 'Sao chép API Key')
@push('scripts')
    <script src="{{ asset('copy-key.js') }}" defer></script>
@endpush
@section('content')
<a class="back" href="{{ route('admin.keys') }}">← API Keys</a>
<h1>Sao chép API Key</h1>
<section class="panel stack editor">
    <p>Key đầy đủ chỉ xuất hiện ở màn hình này. Hãy lưu key vào nơi quản lý bí mật trước khi rời trang.</p>
    <label>API Key <input class="code" id="plain-key" value="{{ $plainKey }}" readonly autocomplete="off" spellcheck="false"></label>
    <div class="inline"><button type="button" id="copy-key" aria-describedby="copy-status">Sao chép</button><span id="copy-status" class="copy-feedback" role="status" aria-live="polite"></span></div>
</section>
@endsection
