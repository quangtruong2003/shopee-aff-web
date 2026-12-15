@extends('layouts.app')
@section('title', 'Lịch sử giá '.$product->name)
@section('description', 'Các mốc giá đã ghi nhận cho '.$product->name.'. Dữ liệu AddLiveTag, không phải giá trực tiếp tại thời điểm thanh toán.')
@section('content')
<article class="mx-auto max-w-4xl space-y-6">
    <nav aria-label="Đường dẫn" class="text-sm">
        <ol class="flex flex-wrap items-center gap-2">
            <li><a class="text-link" href="{{ route('converter.index') }}">Trang chủ</a></li>
            <li aria-hidden="true">/</li>
            <li><a class="text-link" href="{{ route('seo.price.index') }}">Lịch sử giá</a></li>
        </ol>
    </nav>
    <header class="space-y-3 border-b border-[var(--border)] pb-5">
        <h1 class="page-title">Lịch sử giá {{ $product->name }}</h1>
        <button type="button" class="btn btn-secondary btn-sm" data-copy-text="{{ rtrim(config('seo.origin'), '/').route('seo.price.show', ['slug' => $product->slug, 'itemId' => $product->item_id], false) }}" data-copy-toast="Đã sao chép đường dẫn lịch sử giá."><x-ui-icon name="copy" /><span data-copy-label>Chia sẻ lịch sử giá</span></button>
        <p class="page-description">Nguồn dữ liệu: AddLiveTag. Đồng bộ <time datetime="{{ $product->observed_at->toIso8601String() }}">{{ $product->observed_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</time>. Không phải giá trực tiếp tại thời điểm thanh toán.</p>
    </header>
    @php($points = $product->price_points)
    <p class="legal-panel">Giá tại mốc gần nhất ({{ $summary['last'] }}): <strong>{{ number_format($summary['latest'],0,',','.') }}đ</strong>. So sánh {{ $summary['count'] }} mốc giá thực tế trước khi mua; dữ liệu không phải giá thanh toán trực tiếp.</p>
    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="legal-panel space-y-2"><dt class="text-sm text-[var(--muted-foreground)]">Thấp nhất ghi nhận</dt><dd class="text-xl font-semibold tabular-nums">{{ number_format($summary['min'],0,',','.') }}đ</dd></div>
        <div class="legal-panel space-y-2"><dt class="text-sm text-[var(--muted-foreground)]">Cao nhất ghi nhận</dt><dd class="text-xl font-semibold tabular-nums">{{ number_format($summary['max'],0,',','.') }}đ</dd></div>
        <div class="legal-panel space-y-2"><dt class="text-sm text-[var(--muted-foreground)]">Trung bình các mốc ghi nhận</dt><dd class="text-xl font-semibold tabular-nums">{{ number_format($summary['avg'],0,',','.') }}đ</dd></div>
    </dl>
    <figure class="legal-panel space-y-3">
        <figcaption class="section-title">Biến động giá ghi nhận</figcaption>
        <svg viewBox="0 0 640 184" role="img" aria-label="Biểu đồ giá từ {{ $summary['first'] }} đến {{ $summary['last'] }}; dữ liệu chi tiết trong bảng bên dưới" class="w-full h-auto">
            <path d="M32 24H608 M32 92H608 M32 160H608" stroke="currentColor" stroke-opacity=".15" fill="none"/>
            <polyline points="{{ $summary['points'] }}" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>
        </svg>
        <div class="flex justify-between text-sm"><time datetime="{{ $summary['first'] }}">{{ $summary['first'] }}</time><time datetime="{{ $summary['last'] }}">{{ $summary['last'] }}</time></div>
        <p class="text-sm">Các mốc được nối để dễ quan sát; không suy diễn giá vào những ngày không có dữ liệu.</p>
    </figure>
    <h2 class="section-title">Các mốc giá đã ghi nhận</h2>
    <div class="overflow-x-auto rounded border border-[var(--border)]">
        <table class="w-full text-left">
            <caption class="sr-only">Các mức giá theo ngày đã được ghi nhận cho sản phẩm</caption>
            <thead class="bg-[var(--muted)]"><tr><th scope="col" class="px-3 py-2">Ngày</th><th scope="col" class="px-3 py-2">Giá (VNĐ)</th></tr></thead><tbody>
    @foreach(array_reverse($points,true) as $date=>$price)
        <tr class="border-b border-[var(--border)] last:border-0"><td class="px-3 py-2"><time datetime="{{ $date }}">{{ $date }}</time></td><td class="px-3 py-2 tabular-nums">{{ number_format($price,0,',','.') }}đ</td></tr>
    @endforeach
            </tbody>
        </table>
    </div>
    <p class="page-description">Giá ghi nhận không bao gồm mọi voucher, phí vận chuyển hoặc thay đổi phân loại. Kiểm tra giá cuối cùng trước khi đặt hàng.</p>
    <div class="flex flex-wrap gap-2">
        <a class="btn btn-primary" href="{{ route('converter.index', ['product' => 'https://shopee.vn/product/'.$product->shop_id.'/'.$product->item_id]) }}">Tạo link hoàn tiền</a>
        <a class="btn btn-secondary" href="https://shopee.vn/product/{{ $product->shop_id }}/{{ $product->item_id }}" target="_blank" rel="nofollow noopener">Xem sản phẩm trên Shopee</a>
        <a class="btn btn-secondary" href="{{ route('seo.check-cashback', ['product' => 'https://shopee.vn/product/'.$product->shop_id.'/'.$product->item_id]) }}">Check hoàn tiền</a>
        <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Tìm voucher</a>
    </div>
    @include('seo.related-guides', ['guides' => $guides])
</article>
@endsection
