@if ($orders->isEmpty())
    <x-empty-state
        icon="box"
        title="{{ $activeStatus === 'all' ? 'Chưa có đơn hàng hoàn tiền nào' : 'Không có đơn hàng ở trạng thái này' }}"
        description="{{ $activeStatus === 'all'
            ? 'Sau khi đổi link và đặt hàng trên Shopee, đơn sẽ xuất hiện tại đây sau đợt đối soát gần nhất (24–48 giờ).'
            : 'Thử chọn trạng thái khác hoặc xem tất cả đơn hàng của bạn.' }}"
    >
        <x-slot:actions>
            <a href="{{ route('converter.index') }}" class="btn btn-primary btn-sm">
                Đổi link Shopee ngay
            </a>
            <button
                type="button"
                data-copy-text="{{ $trackingCode }}"
                data-copy-toast="Đã sao chép mã {{ $trackingCode }} để gửi CSKH."
                class="btn btn-secondary btn-sm"
            >
                <span data-copy-label>Sao chép mã {{ $trackingCode }}</span>
            </button>
            @if ($supportUrl)
                <a href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm">
                    Báo thiếu đơn
                </a>
            @endif
        </x-slot:actions>
    </x-empty-state>
@else
    <div class="account-order-list space-y-3">
        @foreach ($orders as $order)
            <article class="account-order fintech-card p-4 sm:p-5 space-y-3">
                <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-2.5">
                    <div class="min-w-0 space-y-1">
                        <div class="account-order-meta flex flex-wrap items-center gap-2">
                            <span class="font-mono text-xs font-semibold text-slate-600 bg-slate-100 px-2 py-0.5 rounded-md">
                                #{{ $order->order_id }}
                            </span>
                            @if ($order->ordered_at)
                                <span class="text-xs text-slate-500">
                                    {{ $order->ordered_at->format('d/m/Y H:i') }}
                                </span>
                            @endif
                            @if ($order->has_clawback)
                                <span class="inline-flex items-center rounded-full bg-[#FEF2F2] border border-[#FECACA] px-2 py-0.5 text-[11px] font-bold text-[#991B1B]">
                                    Clawback
                                </span>
                            @endif
                        </div>

                        <h2 class="text-sm sm:text-[15px] font-semibold text-slate-900 leading-snug">
                            {{ $order->item_name ?: 'Sản phẩm Shopee #' . $order->item_id }}
                        </h2>
                    </div>

                    <div class="shrink-0">
                        <x-status-badge type="order" :status="$order->payout_status" />
                    </div>
                </div>

                <dl class="account-order-metrics grid grid-cols-2 sm:grid-cols-4 gap-3 pt-3 border-t border-slate-100 text-xs">
                    <div>
                        <dt class="text-slate-500">Giá trị đơn</dt>
                        <dd class="mt-0.5 font-semibold text-slate-900 num-tabular">
                            {{ number_format((int) $order->order_amount_vnd, 0, ',', '.') }}đ
                        </dd>
                    </div>
                    <div>
                        <dt class="text-slate-500">Tỷ lệ hoàn (đã khóa)</dt>
                        <dd class="mt-0.5 font-semibold text-slate-900 num-tabular">
                            {{ (int) $order->cashback_rate_percent }}%
                        </dd>
                    </div>
                    <div>
                        <dt class="text-slate-500">Trạng thái Shopee</dt>
                        <dd class="mt-0.5 font-medium text-slate-700 truncate">
                            {{ $order->shopee_status ?: 'Đang cập nhật' }}
                        </dd>
                    </div>
                    <div class="sm:text-right">
                        <dt class="text-slate-500">Tiền hoàn dự kiến / nhận</dt>
                        <dd class="mt-0.5 text-sm font-bold num-tabular {{ in_array($order->payout_status, ['cancelled', 'clawback'], true) ? 'text-slate-400 line-through' : 'text-[#059669]' }}">
                            +{{ number_format((int) $order->cashback_amount_vnd, 0, ',', '.') }}đ
                        </dd>
                    </div>
                </dl>
            </article>
        @endforeach
    </div>

    @if ($orders->hasPages())
        <div data-ajax-pagination class="pt-3">
            {{ $orders->links() }}
        </div>
    @endif
@endif
