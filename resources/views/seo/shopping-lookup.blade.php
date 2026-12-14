@extends('layouts.app')

@php
    $heading = $isCashback ? 'Check hoàn tiền Shopee' : 'Check giá Shopee';
    $submitRoute = $isCashback ? 'seo.check-cashback.submit' : 'seo.check-price.submit';
@endphp
@section('title', $heading)
@section('description', $isCashback ? 'Kiểm tra tiền hoàn dự kiến của sản phẩm Shopee.' : 'Dán link để kiểm tra giá sản phẩm Shopee.')

@section('content')
<div class="sp-converter-page">
    <header class="sp-conv-hero">
        <div class="sp-conv-hero-copy">
            <h1 class="page-title">{{ $heading }}</h1>
            <p class="sp-conv-subtitle">{{ $isCashback ? 'Dán link sản phẩm để xem số tiền hoàn dự kiến trước khi mua.' : 'Dán link sản phẩm để tra cứu giá ghi nhận mới nhất trước khi mua.' }}</p>
        </div>
    </header>
    <section class="sp-panel-card space-y-4" aria-label="{{ $heading }}">
        <form method="POST" action="{{ route($submitRoute) }}" class="commerce-form sp-conv-form">
            @csrf
            <label for="lookup-input" class="sp-input-label">Link sản phẩm Shopee</label>
            <div class="sp-input-action-row">
                <input id="lookup-input" name="input" class="field-input" type="text" inputmode="url" maxlength="2048" required autocomplete="off" value="{{ old('input', $input) }}" placeholder="Dán link sản phẩm Shopee" aria-describedby="lookup-hint">
                <button type="submit" class="btn btn-primary sp-conv-submit">{{ $isCashback ? 'Check hoàn tiền' : 'Check giá' }}</button>
            </div>
            <p id="lookup-hint" class="field-hint">Miễn phí, không cần đăng nhập để tra cứu. Thao tác này không tạo link tiếp thị.</p>
            @if ($lookupError || $errors->has('input'))
                <p role="alert" class="converter-error">{{ $lookupError ?: $errors->first('input') }}</p>
            @endif
        </form>
        @if ($result)
            <section class="space-y-3 border-t border-[var(--border)] pt-4" aria-labelledby="lookup-result">
                <h2 class="section-title" id="lookup-result">{{ $result['name'] ?: 'Kết quả tra cứu sản phẩm' }}</h2>
                <dl class="space-y-2">
                    <div><dt>Giá ghi nhận</dt><dd class="font-semibold">{{ $result['price'] !== null ? number_format($result['price'], 0, ',', '.').' đ' : 'Chưa có dữ liệu giá' }}</dd></div>
                    @if ($isCashback)
                        <div><dt>Tiền hoàn dự kiến</dt><dd class="font-semibold">{{ $result['cashback'] !== null ? number_format($result['cashback'], 0, ',', '.').' đ' : 'Chưa đủ dữ liệu để ước tính' }}</dd></div>
                    @endif
                </dl>
                @if ($result['warning'])<p class="field-hint">{{ $result['warning'] }}</p>@endif
                <p class="field-hint">Giá và tiền hoàn có thể thay đổi theo phân loại, voucher, điều kiện tài khoản và đối soát đơn hàng.</p>
                <div class="flex flex-wrap gap-3">
                    <a class="btn btn-primary" href="{{ route('converter.index', ['product' => $result['url']]) }}">Tạo link hoàn tiền</a>
                    @if($result['history_url'])
                        <a class="btn btn-secondary" href="{{ $result['history_url'] }}">Xem lịch sử giá sản phẩm</a>
                    @endif
                    <a class="btn btn-secondary" href="{{ route($isCashback ? 'seo.check-price' : 'seo.check-cashback', ['product' => $result['url']]) }}">{{ $isCashback ? 'Check giá' : 'Check hoàn tiền' }}</a>
                    <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Tìm voucher</a>
                </div>
            </section>
        @endif
    </section>
    <section class="sp-panel-card space-y-3">
        @if ($isCashback)
            <h2 class="section-title">Cách kiểm tra tiền hoàn Shopee trước khi đặt hàng</h2>
            <p>Sao chép link của đúng sản phẩm và dán vào công cụ. Hệ thống ước tính tiền hoàn từ dữ liệu ưu đãi hiện có và chính sách áp dụng cho tài khoản. Nếu thiếu dữ liệu, kết quả sẽ báo chưa thể ước tính thay vì hiển thị số tiền giả định.</p>
            <h2 class="section-title">Tiền hoàn dự kiến có được đảm bảo không?</h2>
            <p>Không. Đơn hàng phải đáp ứng điều kiện của chương trình, được ghi nhận đúng nguồn giới thiệu và được Shopee đối soát. Đăng nhập trước khi tạo link mua hàng để gắn giao dịch với ví của bạn.</p>
            <p><a class="text-link" href="{{ route('seo.cashback-policy') }}">Xem điều kiện hoàn tiền</a> và <a class="text-link" href="{{ route('seo.check-price') }}">kiểm tra giá sản phẩm</a>.</p>
        @else
            <h2 class="section-title">Cách check giá Shopee bằng link sản phẩm</h2>
            <p>Mở đúng sản phẩm trong Shopee, sao chép liên kết chia sẻ và dán vào công cụ. So sánh giá ghi nhận với giá tại bước thanh toán, bao gồm phân loại sản phẩm, voucher và phí vận chuyển.</p>
            <h2 class="section-title">Giá hiện tại và lịch sử giá khác nhau thế nào?</h2>
            <p>Giá ghi nhận là mức giá từ nguồn dữ liệu gần nhất. Lịch sử giá là những mốc quan sát theo thời gian, giúp so sánh mức giảm; dữ liệu thiếu không có nghĩa giá không thay đổi.</p>
            <p><a class="text-link" href="{{ route('seo.price.index') }}">Xem lịch sử giá Shopee</a>, <a class="text-link" href="{{ route('vouchers.index') }}">tìm voucher</a> hoặc <a class="text-link" href="{{ route('seo.check-cashback') }}">check tiền hoàn dự kiến</a>.</p>
        @endif
        <p class="field-hint">Hoàn Tiền Shopee Online là nền tảng độc lập, không phải website chính thức của Shopee.</p>
    </section>
    @include('seo.related-guides', ['guides' => $guides])
</div>
@endsection
