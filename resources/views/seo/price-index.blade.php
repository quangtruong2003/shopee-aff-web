@extends('layouts.app')
@section('title', 'Lịch sử giá sản phẩm')
@section('description', 'So sánh các mốc giá sản phẩm đã ghi nhận trong 90 ngày gần đây.')
@section('content')
<section class="mx-auto max-w-5xl space-y-6">
    <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]">
        <ol class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <li><a class="text-link inline-flex min-h-11 items-center" href="{{ route('converter.index') }}">Trang chủ</a></li>
            <li aria-hidden="true">/</li>
            <li><span class="inline-flex min-h-11 items-center text-[var(--foreground)]" aria-current="page">Lịch sử giá sản phẩm</span></li>
        </ol>
    </nav>

    <header class="flex flex-wrap items-end justify-between gap-4 border-b border-[var(--border)] pb-5">
        <div class="space-y-2">
            <h1 class="page-title">Lịch sử giá sản phẩm</h1>
            <p class="page-description max-w-2xl">So sánh các mốc giá ghi nhận trong 90 ngày gần đây. Giá có thể khác theo phân loại, voucher và thời điểm thanh toán.</p>
        </div>
        <a class="btn btn-primary" href="{{ route('seo.check-price') }}">Kiểm tra giá bằng link sản phẩm</a>
    </header>

    @if($products->isEmpty())
        <div class="legal-panel space-y-3">
            <p>Chưa có sản phẩm đủ dữ liệu lịch sử để công bố. Bạn có thể kiểm tra sản phẩm trực tiếp bằng công cụ tạo link hoặc check giá.</p>
            <div class="flex flex-wrap gap-2">
                <a class="btn btn-primary" href="{{ route('seo.check-price') }}">Check giá sản phẩm</a>
                <a class="btn btn-secondary" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
            </div>
        </div>
    @else
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            @foreach($products as $product)
                @php
                    $pts = $product->price_points;
                    ksort($pts);
                    $vals = array_values($pts);
                    $latestPrice = $vals !== [] ? (int) end($vals) : null;
                    $minPrice = $vals !== [] ? (int) min($vals) : null;
                    $maxPrice = $vals !== [] ? (int) max($vals) : null;
                    $dropPct = ($maxPrice && $latestPrice !== null && $maxPrice > $latestPrice)
                        ? (int) round(($maxPrice - $latestPrice) * 100 / $maxPrice)
                        : 0;
                    $isAtLow = $latestPrice !== null && $minPrice !== null && $maxPrice !== null && $minPrice < $maxPrice && $latestPrice <= $minPrice;
                    $detailUrl = route('seo.price.show', ['slug' => $product->slug, 'itemId' => $product->item_id]);
                @endphp
                <article class="legal-panel flex flex-col justify-between gap-3 transition-colors hover:border-[var(--input)]">
                    <div class="space-y-2">
                        <h2 class="text-base font-semibold leading-snug">
                            <a class="text-link inline-block py-1" href="{{ $detailUrl }}" data-nav-label="{{ $product->publicName() }}">{{ $product->publicName() }}</a>
                        </h2>
                        @if($latestPrice !== null)
                            <div class="flex flex-wrap items-baseline gap-2">
                                <span class="text-lg font-bold tabular-nums text-[var(--primary)]">{{ number_format($latestPrice, 0, ',', '.') }}đ</span>
                                @if($isAtLow)
                                    <span class="inline-flex items-center rounded-full bg-[var(--success-soft)] px-2.5 py-0.5 text-xs font-semibold text-[var(--success)]">Đang ở mức thấp nhất</span>
                                @elseif($dropPct >= 5)
                                    <span class="inline-flex items-center rounded-full bg-[var(--accent)] px-2.5 py-0.5 text-xs font-semibold tabular-nums text-[var(--accent-foreground)]">Thấp hơn đỉnh {{ $dropPct }}%</span>
                                @elseif($minPrice === $maxPrice)
                                    <span class="inline-flex items-center rounded-full bg-[var(--muted)] px-2.5 py-0.5 text-xs font-medium text-[var(--muted-foreground)]">Giá ổn định</span>
                                @endif
                            </div>
                            <p class="text-xs text-[var(--muted-foreground)] tabular-nums">
                                Biên độ: {{ number_format($minPrice, 0, ',', '.') }}đ – {{ number_format($maxPrice, 0, ',', '.') }}đ
                            </p>
                        @endif
                    </div>
                    <footer class="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--border)] pt-2.5 text-xs text-[var(--muted-foreground)]">
                        <span class="tabular-nums">{{ count($pts) }} mốc giá</span>
                        <span>Đồng bộ <time datetime="{{ $product->observed_at->toIso8601String() }}">{{ $product->observed_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</time></span>
                    </footer>
                </article>
            @endforeach
        </div>
        {{ $products->links() }}
    @endif

    <section class="space-y-4 border-t border-[var(--border)] pt-6" aria-labelledby="price-guide">
        <h2 id="price-guide" class="section-title">Cách kiểm tra lịch sử giá sản phẩm trước khi mua?</h2>
        <ol class="list-decimal space-y-2.5 pl-5 leading-relaxed marker:font-semibold marker:text-[var(--accent-foreground)]">
            <li>Sao chép liên kết sản phẩm từ sàn đối tác, mở công cụ tạo link hoặc check giá và dán liên kết để so sánh các mốc giá ghi nhận cùng shop và phân loại trước khi thanh toán.</li>
            <li>Nếu có dữ liệu lịch sử, đối chiếu mức giá hiện tại với giá thấp nhất, cao nhất và trung bình trong giai đoạn quan sát.</li>
            <li>Đối chiếu tổng tiền tại bước thanh toán, bao gồm voucher và phí vận chuyển. Tiền hoàn dự kiến không phải khoản giảm chắc chắn.</li>
        </ol>
        <h2 class="section-title pt-2">Lịch sử giá có phải giá bán hiện tại không?</h2>
        <p class="leading-relaxed text-[var(--muted-foreground)]">Không. Lịch sử giá chỉ phản ánh các mốc dữ liệu đã ghi nhận; không thể suy ra giá cho những ngày thiếu dữ liệu và có thể khác theo phân loại, voucher hoặc phí vận chuyển.</p>
        <nav class="flex flex-wrap gap-x-5 gap-y-2 pt-1 text-sm" aria-label="Công cụ liên quan">
            <a class="text-link inline-flex min-h-11 items-center" href="{{ route('seo.check-price') }}">Check giá sản phẩm</a>
            <a class="text-link inline-flex min-h-11 items-center" href="{{ route('vouchers.index') }}">Tra cứu voucher mua sắm</a>
            <a class="text-link inline-flex min-h-11 items-center" href="{{ route('deals.index') }}">Săn deal</a>
            <a class="text-link inline-flex min-h-11 items-center" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a>
        </nav>
    </section>
</section>
@endsection
