@extends('layouts.app')
@section('content')
<section class="space-y-5">
    <h1 class="page-title">Lịch sử giá Shopee</h1>
    <p class="page-description">So sánh các mốc giá ghi nhận trong 90 ngày gần đây. Giá có thể khác theo phân loại, voucher và thời điểm thanh toán.</p>
    @forelse($products as $product)
        <article class="border rounded-md p-4">
            <h2 class="section-title"><a class="text-link" href="{{ route('seo.price.show', ['slug'=>$product->slug,'itemId'=>$product->item_id]) }}">{{ $product->name }}</a></h2>
            <p>{{ count($product->price_points) }} mốc giá · Dữ liệu đồng bộ {{ $product->observed_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</p>
        </article>
    @empty
        <p>Chưa có sản phẩm đủ dữ liệu lịch sử để công bố. Bạn có thể kiểm tra sản phẩm trực tiếp bằng công cụ tạo link.</p>
    @endforelse
    <a class="btn btn-primary" href="{{ route('converter.index') }}">Kiểm tra link sản phẩm</a>
    <section class="space-y-3" aria-labelledby="price-guide">
        <h2 id="price-guide" class="section-title">Cách kiểm tra lịch sử giá Shopee trước khi mua</h2>
        <ol class="list-decimal pl-5 space-y-2">
            <li>Sao chép liên kết sản phẩm từ Shopee, mở công cụ tạo link và dán liên kết.</li>
            <li>Nếu có dữ liệu lịch sử, so sánh các mốc giá ghi nhận cho đúng sản phẩm và nhà bán.</li>
            <li>Đối chiếu tổng tiền tại bước thanh toán, bao gồm voucher và phí vận chuyển. Tiền hoàn dự kiến không phải khoản giảm chắc chắn.</li>
        </ol>
        <h2 class="section-title">Lịch sử giá có phải giá bán hiện tại không?</h2>
        <p>Không. Lịch sử giá chỉ phản ánh các mốc dữ liệu đã ghi nhận; không thể suy ra giá cho những ngày thiếu dữ liệu. Mức giá thấp nhất trong bảng không phải mức thấp nhất mọi thời điểm, và có thể không đại diện cho từng phân loại sản phẩm.</p>
        <p><a class="text-link" href="{{ route('vouchers.index') }}">Tra cứu voucher Shopee</a> để kiểm tra thêm ưu đãi hoặc đọc <a class="text-link" href="{{ route('seo.cashback-policy') }}">điều kiện hoàn tiền</a> trước khi mua.</p>
    </section>
</section>
@endsection
