@extends('layouts.app')
@section('title', 'Xác nhận mở Shopee')
@section('content')
<section class="mx-auto max-w-xl space-y-4">
    <h1 class="page-title">Mở sản phẩm trên Shopee</h1>
    <p class="page-description">Xác nhận để tạo link mua sắm hoàn tiền và chuyển đến Shopee.</p>
    <form method="POST" action="{{ $action }}" class="flex flex-wrap gap-2">
        @csrf
        <button type="submit" class="btn btn-primary">Mở Shopee</button>
        <a href="{{ route('deals.index') }}" class="btn btn-secondary">Quay lại săn deal</a>
    </form>
    @guest
        <p class="field-hint"><a class="text-link" href="{{ route('login') }}">Đăng nhập</a> trước khi mở Shopee để gắn giao dịch với ví của bạn.</p>
    @endguest
</section>
@endsection
