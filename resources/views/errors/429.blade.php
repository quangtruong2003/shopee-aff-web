@extends('layouts.app')
@section('title', 'Bạn thao tác quá nhanh | ' . config('seo.site_name', 'Mua Sắm Hoàn Tiền'))
@section('description', 'Hệ thống tạm thời giới hạn yêu cầu vì bạn thao tác quá nhanh. Vui lòng đợi một lát rồi thử lại.')
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title">
    <x-auth-heading title="Bạn thao tác quá nhanh" description="Hệ thống tạm thời giới hạn yêu cầu để bảo đảm ổn định. Vui lòng đợi một lát rồi thử lại." />
    <div class="settings-actions">
        <a class="btn btn-primary" href="{{ route('converter.index') }}">Về trang chủ</a>
        <a class="btn btn-secondary" href="{{ route('seo.contact') }}">Liên hệ hỗ trợ</a>
    </div>
</section>
@endsection
