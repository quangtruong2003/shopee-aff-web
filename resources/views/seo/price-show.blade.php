@extends('layouts.app')
@section('title', 'Lịch sử giá '.$product->name)
@section('description', 'Các mốc giá đã ghi nhận cho '.$product->name.'. Dữ liệu AddLiveTag, không phải giá trực tiếp tại thời điểm thanh toán.')
@section('content')
@php
    $chronologicalDates = array_keys($points);
    $previousPrices = [];
    $prevPrice = null;
    foreach ($points as $dateKey => $val) {
        $previousPrices[$dateKey] = $prevPrice;
        $prevPrice = $val;
    }
    $formatDate = static fn (string $iso): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $iso) === 1
        ? \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $iso)->format('d/m/Y')
        : $iso;
    $dropFromPeakPct = ($summary['max'] > $summary['latest'] && $summary['max'] > 0)
        ? (int) round(($summary['max'] - $summary['latest']) * 100 / $summary['max'])
        : 0;
@endphp
<article class="mx-auto max-w-4xl space-y-6">
    <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]">
        <ol class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <li><a class="text-link inline-flex min-h-11 items-center" href="{{ route('converter.index') }}">Trang chủ</a></li>
            <li aria-hidden="true">/</li>
            <li><a class="text-link inline-flex min-h-11 items-center" href="{{ route('seo.price.index') }}">Lịch sử giá</a></li>
            <li aria-hidden="true">/</li>
            <li class="min-w-0 truncate text-[var(--foreground)]"><span class="inline-flex min-h-11 items-center" aria-current="page">{{ \Illuminate\Support\Str::limit($product->name, 60) }}</span></li>
        </ol>
    </nav>

    <header class="space-y-3 border-b border-[var(--border)] pb-5">
        <h1 class="page-title">Lịch sử giá {{ $product->name }}</h1>
        <div class="flex flex-wrap items-center gap-3">
            <button type="button" class="btn btn-secondary btn-sm" data-copy-text="{{ rtrim(config('seo.origin'), '/').route('seo.price.show', ['slug' => $product->slug, 'itemId' => $product->item_id], false) }}" data-copy-toast="Đã sao chép đường dẫn lịch sử giá."><x-ui-icon name="copy" /><span data-copy-label>Chia sẻ lịch sử giá</span></button>
            @if(($appSetting ?? \App\Models\AppSetting::current())->isShareCardsEnabled())
                @php
                    $pricePath = route('seo.price.show', ['slug' => $product->slug, 'itemId' => $product->item_id], false);
                @endphp
                <button type="button" class="btn btn-secondary btn-sm"
                    data-share-card-trigger
                    data-share-kind="price"
                    data-share-badge="{{ $dropFromPeakPct >= 5 ? 'Giảm ' . $dropFromPeakPct . '% so với đỉnh' : 'Lịch sử giá Shopee' }}"
                    data-share-title="{{ $product->name }}"
                    data-share-highlight="Giá gần nhất: {{ number_format($summary['latest'], 0, ',', '.') }}đ"
                    data-share-subtitle="Thấp nhất: {{ number_format($summary['min'], 0, ',', '.') }}đ · Cao nhất: {{ number_format($summary['max'], 0, ',', '.') }}đ"
                    data-share-to="{{ $pricePath }}"
                    data-share-url="{{ rtrim(config('seo.origin'), '/') . $pricePath }}">
                    <x-ui-icon name="sparkles" /> Tạo thẻ chia sẻ
                </button>
            @endif
            <p class="text-sm text-[var(--muted-foreground)]">Nguồn: AddLiveTag · Đồng bộ <time datetime="{{ $product->observed_at->toIso8601String() }}">{{ $product->observed_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</time></p>
        </div>
    </header>

    <p class="legal-panel leading-relaxed">
        Giá tại mốc gần nhất (<time datetime="{{ $summary['last'] }}">{{ $summary['last_label'] }}</time>):
        <strong class="tabular-nums text-[var(--primary)]">{{ number_format($summary['latest'], 0, ',', '.') }}đ</strong>@if($dropFromPeakPct >= 5) <span class="text-sm font-medium text-[var(--success)] tabular-nums">(thấp hơn đỉnh {{ $dropFromPeakPct }}%)</span>@endif.
        So sánh <span class="tabular-nums">{{ $summary['count'] }}</span> mốc giá thực tế trước khi mua; dữ liệu không phải giá thanh toán trực tiếp.
    </p>

    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="legal-panel space-y-1.5">
            <dt class="text-sm text-[var(--muted-foreground)]">Thấp nhất ghi nhận</dt>
            <dd class="text-xl font-semibold tabular-nums text-[var(--success)]">{{ number_format($summary['min'], 0, ',', '.') }}đ</dd>
            <p class="text-xs text-[var(--muted-foreground)] tabular-nums">Ngày {{ $summary['min_date_label'] }}</p>
        </div>
        <div class="legal-panel space-y-1.5">
            <dt class="text-sm text-[var(--muted-foreground)]">Cao nhất ghi nhận</dt>
            <dd class="text-xl font-semibold tabular-nums">{{ number_format($summary['max'], 0, ',', '.') }}đ</dd>
            <p class="text-xs text-[var(--muted-foreground)] tabular-nums">Ngày {{ $summary['max_date_label'] }}</p>
        </div>
        <div class="legal-panel space-y-1.5">
            <dt class="text-sm text-[var(--muted-foreground)]">Trung bình các mốc ghi nhận</dt>
            <dd class="text-xl font-semibold tabular-nums">{{ number_format($summary['avg'], 0, ',', '.') }}đ</dd>
            <p class="text-xs text-[var(--muted-foreground)] tabular-nums">{{ $summary['count'] }} mốc quan sát</p>
        </div>
    </dl>

    <figure class="legal-panel space-y-3" data-public-price-chart data-history-points='@json($points)'>
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <figcaption class="section-title">Biến động giá ghi nhận</figcaption>
            <span class="text-xs text-[var(--muted-foreground)] tabular-nums">
                <time datetime="{{ $summary['first'] }}">{{ $summary['first_label'] }}</time> – <time datetime="{{ $summary['last'] }}">{{ $summary['last_label'] }}</time>
            </span>
        </div>
        <p class="history-readout num-tabular" data-public-price-readout aria-live="polite" hidden></p>
        <div class="history-chart-host" data-public-price-host>
            <svg viewBox="0 0 640 200" role="img" aria-label="Biểu đồ giá từ {{ $summary['first_label'] }} đến {{ $summary['last_label'] }}; dữ liệu chi tiết trong bảng bên dưới" class="h-auto w-full">
                <path d="M72 24H616 M72 94H616 M72 164H616" stroke="currentColor" stroke-opacity=".14" stroke-dasharray="3 3" fill="none" />
                <text x="64" y="28" text-anchor="end" fill="#57534e" font-size="12" class="num-tabular">{{ $summary['y_max_label'] }}</text>
                <text x="64" y="98" text-anchor="end" fill="#57534e" font-size="12" class="num-tabular">{{ $summary['y_mid_label'] }}</text>
                <text x="64" y="168" text-anchor="end" fill="#57534e" font-size="12" class="num-tabular">{{ $summary['y_min_label'] }}</text>
                @if($summary['area_path'] !== '')
                    <path d="{{ $summary['area_path'] }}" fill="var(--primary)" fill-opacity=".09" stroke="none" />
                @endif
                @if($summary['count'] > 1)
                    <polyline points="{{ $summary['points'] }}" fill="none" stroke="var(--primary)" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" />
                @endif
                @if(! $summary['is_flat'] && $summary['min_coord'])
                    <circle cx="{{ $summary['min_coord']['x'] }}" cy="{{ $summary['min_coord']['y'] }}" r="4" fill="#166044" stroke="#fff" stroke-width="1.5" />
                @endif
                @if(! $summary['is_flat'] && $summary['max_coord'])
                    <circle cx="{{ $summary['max_coord']['x'] }}" cy="{{ $summary['max_coord']['y'] }}" r="4" fill="#b42318" stroke="#fff" stroke-width="1.5" />
                @endif
                @if($summary['latest_coord'])
                    <circle cx="{{ $summary['latest_coord']['x'] }}" cy="{{ $summary['latest_coord']['y'] }}" r="4.5" fill="var(--primary)" stroke="#fff" stroke-width="1.5" />
                @endif
                <text x="72" y="190" text-anchor="start" fill="#57534e" font-size="12" class="num-tabular">{{ $summary['first_label'] }}</text>
                <text x="616" y="190" text-anchor="end" fill="#57534e" font-size="12" class="num-tabular">{{ $summary['last_label'] }}</text>
            </svg>
        </div>
        <p class="text-sm text-[var(--muted-foreground)]" data-public-price-footnote>Các mốc được nối để dễ quan sát; không suy diễn giá vào những ngày không có dữ liệu.</p>
    </figure>

    <section class="space-y-3" aria-labelledby="price-table-heading">
        <h2 id="price-table-heading" class="section-title">Các mốc giá đã ghi nhận</h2>
        <div class="overflow-x-auto rounded-lg border border-[var(--border)] bg-[var(--card)]">
            <table class="w-full text-left text-sm">
                <caption class="sr-only">Các mức giá theo ngày đã được ghi nhận cho sản phẩm</caption>
                <thead class="bg-[var(--muted)] text-xs uppercase tracking-wide text-[var(--muted-foreground)]">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 font-semibold">Ngày</th>
                        <th scope="col" class="px-4 py-2.5 text-right font-semibold">Giá (VNĐ)</th>
                        <th scope="col" class="px-4 py-2.5 text-right font-semibold">Biến động</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(array_reverse($points, true) as $date => $price)
                        @php
                            $prev = $previousPrices[$date];
                            $delta = $prev !== null ? $price - $prev : null;
                            $deltaPct = ($prev !== null && $prev > 0 && $delta !== 0) ? round($delta * 100 / $prev) : null;
                        @endphp
                        <tr class="border-b border-[var(--border)] last:border-0">
                            <td class="px-4 py-2.5 whitespace-nowrap tabular-nums">
                                <time datetime="{{ $date }}">{{ $formatDate($date) }}</time>
                            </td>
                            <td class="px-4 py-2.5 text-right whitespace-nowrap tabular-nums font-semibold">
                                {{ number_format($price, 0, ',', '.') }}đ
                                @if(! $summary['is_flat'] && $price === $summary['min'])
                                    <span class="ml-1.5 inline-flex items-center rounded bg-[var(--success-soft)] px-1.5 py-0.5 text-[11px] font-semibold text-[var(--success)]">Thấp nhất</span>
                                @elseif(! $summary['is_flat'] && $price === $summary['max'])
                                    <span class="ml-1.5 inline-flex items-center rounded bg-[var(--muted)] px-1.5 py-0.5 text-[11px] font-medium text-[var(--muted-foreground)]">Cao nhất</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-right whitespace-nowrap tabular-nums text-xs">
                                @if($delta === null || $delta === 0)
                                    <span class="text-[var(--muted-foreground)]">—</span>
                                @elseif($delta < 0)
                                    <span class="font-semibold text-[var(--success)]">{{ number_format($delta, 0, ',', '.') }}đ@if($deltaPct) ({{ $deltaPct }}%)@endif</span>
                                @else
                                    <span class="font-medium text-[var(--destructive)]">+{{ number_format($delta, 0, ',', '.') }}đ@if($deltaPct) (+{{ $deltaPct }}%)@endif</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="text-sm text-[var(--muted-foreground)]">Giá ghi nhận không bao gồm mọi voucher, phí vận chuyển hoặc thay đổi phân loại. Kiểm tra giá cuối cùng trước khi đặt hàng.</p>
    </section>

    <div class="flex flex-wrap gap-2">
        <a class="btn btn-primary" href="{{ route('converter.index', ['product' => 'https://shopee.vn/product/'.$product->shop_id.'/'.$product->item_id]) }}">Tạo link hoàn tiền</a>
        <a class="btn btn-secondary" href="https://shopee.vn/product/{{ $product->shop_id }}/{{ $product->item_id }}" target="_blank" rel="noopener noreferrer nofollow">Xem sản phẩm trên Shopee</a>
        <a class="btn btn-secondary" href="{{ route('seo.check-cashback', ['product' => 'https://shopee.vn/product/'.$product->shop_id.'/'.$product->item_id]) }}">Check hoàn tiền</a>
        <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Tìm voucher</a>
    </div>

    @if($relatedProducts->isNotEmpty())
        <section class="space-y-3 border-t border-[var(--border)] pt-6" aria-labelledby="related-prices-heading">
            <h2 id="related-prices-heading" class="section-title">Sản phẩm mới cập nhật giá</h2>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                @foreach($relatedProducts as $rel)
                    @php
                        $relPts = $rel->price_points;
                        ksort($relPts);
                        $relLatest = $relPts !== [] ? (int) end($relPts) : null;
                    @endphp
                    <a class="legal-panel flex min-h-11 items-center justify-between gap-3 transition-colors hover:border-[var(--primary)]" href="{{ route('seo.price.show', ['slug' => $rel->slug, 'itemId' => $rel->item_id]) }}" data-nav-label="{{ $rel->name }}">
                        <span class="min-w-0 line-clamp-2 text-sm font-medium text-[var(--foreground)]">{{ $rel->name }}</span>
                        @if($relLatest !== null)
                            <span class="shrink-0 text-sm font-semibold tabular-nums text-[var(--primary)]">{{ number_format($relLatest, 0, ',', '.') }}đ</span>
                        @endif
                    </a>
                @endforeach
            </div>
        </section>
    @endif
</article>
@endsection
