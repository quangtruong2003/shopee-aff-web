@extends('layouts.app')
@section('title', 'Không tìm thấy trang | ' . config('seo.site_name', 'Mua Sắm Hoàn Tiền'))
@section('description', 'Trang bạn yêu cầu không tồn tại hoặc đã được di chuyển.')
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Không tìm thấy trang" description="Nội dung bạn tìm không tồn tại hoặc đã được di chuyển. Hãy kiểm tra lại đường dẫn hoặc chọn một liên kết bên dưới." />
    <div class="settings-actions">
        <a class="btn btn-primary" href="{{ route('converter.index') }}">Về trang chủ</a>
        <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Tìm voucher</a>
        <a class="btn btn-secondary" href="{{ route('articles.index') }}">Xem hướng dẫn</a>
    </div>
</section>
@endsection
