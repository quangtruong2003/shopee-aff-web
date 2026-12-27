@if($orders->isEmpty())
    <div class="sp-empty-card"><x-empty-state icon="box" :title="$counts['all'] === 0 ? 'Chưa có đơn hàng hoàn tiền' : 'Không có đơn hàng phù hợp'" :description="$counts['all'] === 0 ? 'Đơn hàng sẽ xuất hiện sau khi Shopee gửi báo cáo ghi nhận giao dịch.' : 'Hãy thử đổi từ khóa, trạng thái hoặc khoảng thời gian.'"><x-slot:actions>@if($counts['all'] === 0)<a href="{{ route('converter.index') }}" class="btn btn-primary">Tạo link hoàn tiền</a><button type="button" data-order-support class="btn btn-ghost">Tại sao chưa thấy đơn hàng?</button>@else<a href="{{ route('orders.index') }}" data-ajax-link data-ajax-target="orders" class="btn btn-secondary">Xem tất cả</a>@endif</x-slot:actions></x-empty-state></div>
@else
    <div class="order-table-wrap" role="table" aria-label="Danh sách đơn hàng">
        <div class="order-table-head" role="row"><span role="columnheader">Đơn hàng / Sản phẩm</span><span role="columnheader">Ngày đặt</span><span role="columnheader">Giá trị đơn</span><span role="columnheader">Trạng thái</span><span role="columnheader">Tiền hoàn</span><span role="columnheader"><span class="sr-only">Chi tiết</span></span></div>
        @foreach($orders as $group)
            @php
                $products = $items->get($group->order_id, collect());
                $statuses = $products->pluck('payout_status')->unique();
                $status = $statuses->count() === 1 ? $statuses->first() : 'mixed';
                $amount = $products->sum('cashback_amount_vnd');
                $credited = $products->sum('unlocked_amount_vnd');
                $remaining = $products->sum('remaining');
                $boostTotal = (int) $products->sum(fn ($product) => max(0, (int) ($product->boost_amount_vnd ?? 0)));
                $totalQty = (int) $products->sum(fn ($product) => max(1, (int) ($product->quantity ?? 1)));
                $shopeeCodes = $products->map(fn ($product) => $product->shopeeStatusCode())->filter(fn ($code) => $code !== 'unknown')->unique()->values();
                $shopeeTagLabel = null;
                $shopeeTagTone = 'neutral';
                $shopeeTagCode = 'unknown';
                if ($shopeeCodes->count() === 1) {
                    $matched = $products->first(fn ($product) => $product->shopeeStatusCode() === $shopeeCodes->first());
                    $shopeeTagCode = $shopeeCodes->first();
                    $shopeeTagLabel = $matched?->shopeeStatusLabel();
                    $shopeeTagTone = $matched?->shopeeStatusTone() ?? 'neutral';
                } elseif ($shopeeCodes->count() > 1) {
                    $shopeeTagCode = 'mixed';
                    $shopeeTagLabel = 'Nhiều trạng thái';
                    $shopeeTagTone = 'neutral';
                } elseif (filled($products->first()?->shopee_status)) {
                    $shopeeTagLabel = $products->first()->shopeeStatusLabel();
                }
                $date = $group->latest_ordered_at ? \Illuminate\Support\Carbon::parse($group->latest_ordered_at)->timezone('Asia/Ho_Chi_Minh') : null;
                $money = fn($value) => number_format($value,0,',','.').'đ';
            @endphp
            <div class="order-table-row" role="row" data-order-id="{{ $group->order_id }}">
                <div class="order-row-identity" role="cell"><div class="order-code-line"><strong>#{{ $group->order_id }}</strong><button class="btn btn-ghost btn-icon order-copy" type="button" data-copy-text="{{ $group->order_id }}" aria-label="Sao chép mã đơn {{ $group->order_id }}"><x-ui-icon name="copy" data-copy-icon /><x-ui-icon name="check" data-copied-icon /></button></div><p>{{ $products->first()?->item_name ?: 'Sản phẩm Shopee' }}</p>@if($products->count()>1)<span class="field-hint">+{{ $products->count()-1 }} sản phẩm khác</span>@elseif($totalQty > 1)<span class="field-hint">Số lượng: {{ $totalQty }}</span>@endif</div>
                <div class="order-row-date" role="cell"><span class="sr-only mobile-table-label">Ngày đặt: </span>@if($date)<time datetime="{{ $date->toIso8601String() }}">{{ $date->format('d/m/Y') }}<span>{{ $date->format('H:i') }}</span></time>@else Chưa rõ @endif</div>
                <div class="order-row-value num-tabular" role="cell"><span class="order-mobile-label">Giá trị đơn</span>{{ $money($products->sum('order_amount_vnd')) }}</div>
                <div class="order-row-status" role="cell">
                    <span class="sr-only mobile-table-label">Trạng thái: </span>
                    <span class="order-status" data-status="{{ $status }}">{{ $tabs[$status] ?? 'Nhiều trạng thái' }}</span>
                    @if($shopeeTagLabel)
                        <span class="order-shopee-tag" data-shopee-status="{{ $shopeeTagCode }}" data-shopee-tone="{{ $shopeeTagTone }}">Shopee: {{ $shopeeTagLabel }}</span>
                    @endif
                </div>
                <div class="order-row-cashback num-tabular" role="cell"><span class="order-mobile-label">Tiền hoàn</span>
                    @if($status === 'pending' || $status === 'ready')<strong class="order-expected">{{ $money($remaining) }}</strong><small>{{ $status === 'pending' ? 'Dự kiến còn chờ' : 'Còn chờ cộng' }}</small>@if($credited !== 0)<small>Đã cộng: {{ $money($credited) }}</small>@endif
                    @elseif($status === 'unlocked')<strong class="order-positive">{{ $money($credited) }}</strong><small>Đã cộng ròng</small>
                    @elseif($status === 'clawback')<strong>{{ $money($credited) }}</strong><small>Đã cộng sau thu hồi</small>
                    @elseif($status === 'cancelled')<strong class="order-cancelled-amount">{{ $money($amount) }}</strong><small>Không áp dụng hoàn tiền</small>
                    @else<strong>{{ $money($amount) }}</strong><small>Hiện tại · cả đơn</small><small>Đã cộng {{ $money($credited) }} · Còn chờ {{ $money($remaining) }}</small>@endif
                    @if($boostTotal > 0 && $status !== 'cancelled')<small class="order-boost-note">+{{ $money($boostTotal) }} thưởng thêm</small>@endif
                </div>
                <div class="order-row-action" role="cell"><a class="btn btn-ghost" href="{{ route('orders.show',['order_id'=>$group->order_id]) }}" data-order-detail>Xem chi tiết <x-ui-icon name="arrow" /></a></div>
            </div>
        @endforeach
    </div>
    <div class="order-pagination"><p class="field-hint">Đơn {{ $orders->firstItem() }}–{{ $orders->lastItem() }} trong {{ $orders->total() }} đơn</p>@if($orders->hasPages())<div data-ajax-pagination>{{ $orders->onEachSide(1)->links() }}</div>@endif</div>
@endif
