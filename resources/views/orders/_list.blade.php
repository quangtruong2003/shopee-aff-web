@if ($orders->isEmpty())
    <div class="sp-empty-card">
        <x-empty-state
            icon="box"
            title="{{ $activeStatus === 'all' ? 'Chưa có đơn hàng hoàn tiền' : 'Không có đơn hàng ở trạng thái này' }}"
            description="{{ $activeStatus === 'all'
                ? 'Đơn đặt qua link hoàn tiền sẽ xuất hiện sau khi Shopee gửi báo cáo đối soát.'
                : 'Thử chọn trạng thái khác hoặc xem tất cả đơn hàng.' }}"
        >
            <x-slot:actions>
                <a href="{{ route('converter.index') }}" class="btn btn-primary btn-sm"><x-ui-icon name="link" /> Đổi link Shopee</a>
                <a href="{{ route('deals.index') }}" class="btn btn-secondary btn-sm"><x-ui-icon name="spark" /> Săn deal hoàn cao</a>
                <button type="button" class="btn btn-ghost btn-sm"
                    data-copy-text="{{ $trackingCode }}" data-copy-toast="Đã sao chép mã {{ $trackingCode }}.">
                    <x-ui-icon name="copy" /><span data-copy-label>Sao chép mã {{ $trackingCode }}</span>
                </button>
                @if ($supportUrl)
                    <a href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-ghost btn-sm">Báo thiếu đơn</a>
                @endif
            </x-slot:actions>
        </x-empty-state>
    </div>
@else
    <div class="sp-order-feed">
        @foreach ($orders as $order)
            @php
                $status = strtolower((string) $order->payout_status);
                $isVoid = in_array($status, ['cancelled', 'clawback'], true);
                $stepStage = match ($status) {
                    'unlocked' => 3,
                    'ready' => 2,
                    'pending' => 1,
                    default => 0,
                };
            @endphp
            <article class="sp-order-card {{ $isVoid ? 'sp-order-card--void' : '' }}">
                <header class="sp-order-head">
                    <div class="sp-order-id-wrap">
                        <span class="sp-order-brand">Shopee</span>
                        <span class="sp-order-code num-tabular">#{{ $order->order_id }}</span>
                        <button type="button" class="sp-mini-copy" data-copy-text="{{ $order->order_id }}"
                            data-copy-toast="Đã sao chép mã đơn {{ $order->order_id }}."
                            aria-label="Sao chép mã đơn {{ $order->order_id }}" title="Sao chép mã đơn">
                            <x-ui-icon name="copy" />
                        </button>
                        @if ($order->ordered_at)
                            <time class="sp-order-time num-tabular" datetime="{{ $order->ordered_at->toIso8601String() }}">
                                {{ $order->ordered_at->format('d/m/Y H:i') }}
                            </time>
                        @endif
                    </div>
                    <x-status-badge type="order" :status="$order->payout_status" />
                </header>

                <div class="sp-order-body">
                    <div class="sp-order-thumb" aria-hidden="true">
                        <x-ui-icon name="box" />
                    </div>
                    <div class="sp-order-info">
                        <h2 class="sp-order-title">{{ $order->item_name ?: 'Sản phẩm Shopee #'.$order->item_id }}</h2>
                        <div class="sp-order-pills">
                            <span class="sp-order-pill">Shopee: {{ $order->shopee_status ?: 'Đang cập nhật' }}</span>
                            @if (auth()->user()?->is_admin)
                                <span class="sp-order-pill sp-order-pill--rate num-tabular">Hoàn {{ (int) $order->cashback_rate_percent }}%</span>
                            @endif
                            @if ($order->has_clawback)
                                <span class="sp-order-pill sp-order-pill--danger">Đã ghi nhận truy thu</span>
                            @endif
                        </div>
                    </div>
                    <div class="sp-order-price num-tabular">
                        <span class="sp-order-price-label">Giá trị đơn</span>
                        <strong>{{ number_format((int) $order->order_amount_vnd, 0, ',', '.') }}đ</strong>
                    </div>
                </div>

                <footer class="sp-order-foot">
                    @if (! $isVoid)
                        <ol class="sp-order-steps" aria-label="Tiến độ hoàn tiền">
                            <li class="{{ $stepStage >= 1 ? 'is-done' : '' }}"><span>1</span>Đặt đơn</li>
                            <li class="{{ $stepStage >= 2 ? 'is-done' : ($stepStage === 1 ? 'is-current' : '') }}"><span>2</span>Đối soát</li>
                            <li class="{{ $stepStage >= 3 ? 'is-done' : ($stepStage === 2 ? 'is-current' : '') }}"><span>3</span>Cộng ví</li>
                        </ol>
                    @else
                        <span class="sp-order-void-note">
                            {{ $status === 'clawback' ? 'Hoa hồng bị Shopee thu hồi sau đối soát' : 'Đơn đã hủy nên không phát sinh tiền hoàn' }}
                        </span>
                    @endif

                    <div class="sp-order-cashback num-tabular">
                        <span>Tiền hoàn</span>
                        <strong class="{{ $isVoid ? 'is-void' : 'is-credit' }}">
                            +{{ number_format((int) $order->cashback_amount_vnd, 0, ',', '.') }}đ
                        </strong>
                    </div>
                </footer>
            </article>
        @endforeach
    </div>

    @if ($orders->hasPages())
        <div data-ajax-pagination class="pt-4">{{ $orders->links() }}</div>
    @endif
@endif
