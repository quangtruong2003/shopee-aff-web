@extends('layouts.app')
@section('content')
<article class="mx-auto max-w-3xl space-y-5">
    <nav aria-label="Đường dẫn"><a class="text-link" href="{{ route('converter.index') }}">Trang chủ</a> / <a class="text-link" href="{{ route('seo.price.index') }}">Lịch sử giá</a></nav>
    <h1 class="page-title">Lịch sử giá {{ $product->name }}</h1>
    <p class="page-description">Nguồn dữ liệu: AddLiveTag. Đồng bộ {{ $product->observed_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}. Không phải giá trực tiếp tại thời điểm thanh toán.</p>
    @php($points = $product->price_points)
    <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
        <div class="border rounded-md p-4"><p>Thấp nhất ghi nhận</p><strong>{{ number_format($summary['min'],0,',','.') }}đ</strong></div>
        <div class="border rounded-md p-4"><p>Cao nhất ghi nhận</p><strong>{{ number_format($summary['max'],0,',','.') }}đ</strong></div>
        <div class="border rounded-md p-4"><p>Trung bình các mốc ghi nhận</p><strong>{{ number_format($summary['avg'],0,',','.') }}đ</strong></div>
    </div>
    <figure class="border rounded-md p-4 space-y-2">
        <figcaption class="section-title">Biến động giá ghi nhận</figcaption>
        <svg viewBox="0 0 640 184" role="img" aria-label="Biểu đồ giá từ {{ $summary['first'] }} đến {{ $summary['last'] }}; dữ liệu chi tiết trong bảng bên dưới" class="w-full h-auto">
            <path d="M32 24H608 M32 92H608 M32 160H608" stroke="currentColor" stroke-opacity=".15" fill="none"/>
            <polyline points="{{ $summary['points'] }}" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>
        </svg>
        <div class="flex justify-between text-sm"><time datetime="{{ $summary['first'] }}">{{ $summary['first'] }}</time><time datetime="{{ $summary['last'] }}">{{ $summary['last'] }}</time></div>
        <p class="text-sm">Các mốc được nối để dễ quan sát; không suy diễn giá vào những ngày không có dữ liệu.</p>
    </figure>
    <h2 class="section-title">Các mốc giá đã ghi nhận</h2>
    <div class="overflow-x-auto"><table class="w-full text-left"><thead><tr><th scope="col">Ngày</th><th scope="col">Giá (VNĐ)</th></tr></thead><tbody>
    @foreach(array_reverse($points,true) as $date=>$price)
        <tr class="border-b"><td class="py-2"><time datetime="{{ $date }}">{{ $date }}</time></td><td>{{ number_format($price,0,',','.') }}đ</td></tr>
    @endforeach
    </tbody></table></div>
    <p>Giá ghi nhận không bao gồm mọi voucher, phí vận chuyển hoặc thay đổi phân loại. Kiểm tra giá cuối cùng trước khi đặt hàng.</p>
    <a class="btn btn-primary" href="{{ route('deals.go',['item_id'=>$product->item_id,'shop_id'=>$product->shop_id]) }}" target="_blank" rel="sponsored nofollow noopener">Xem trên Shopee</a>
    <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Tìm voucher</a>
</article>
@endsection
