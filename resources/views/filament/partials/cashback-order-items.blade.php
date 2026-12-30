@php
    $money = static fn ($value): string => \App\Filament\Support\AdminTable::money($value);
    $currentId = $currentId ?? null;
@endphp
<div class="cashback-order-group-items">
    @foreach($items as $item)
        @php
            $imageUrl = $item['item_image_url'] ?? null;
            $name = trim((string) ($item['item_name'] ?? '')) ?: ($item['item_id'] ? 'Sản phẩm #'.$item['item_id'] : 'Sản phẩm');
            $isCurrent = $currentId !== null && (int) $currentId === (int) ($item['id'] ?? 0);
        @endphp
        <div @class(['cashback-order-group-item', 'cashback-order-group-item--current' => $isCurrent])>
            <div class="cashback-order-group-item__thumb" @if(! $imageUrl) title="Chưa có ảnh sản phẩm" @endif>
                @if($imageUrl)
                    <img
                        src="{{ $imageUrl }}"
                        alt="{{ $name }}"
                        width="56"
                        height="56"
                        loading="lazy"
                        decoding="async"
                        onerror="this.hidden=true; this.nextElementSibling?.removeAttribute('hidden');"
                    >
                    <span class="cashback-order-group-item__thumb-fallback" hidden>
                        <x-filament::icon icon="heroicon-o-shopping-bag" class="cashback-order-group-item__thumb-icon" aria-hidden="true" />
                        <span class="fi-sr-only">Không tải được ảnh, dùng ảnh thay thế</span>
                    </span>
                @else
                    <x-filament::icon icon="heroicon-o-shopping-bag" class="cashback-order-group-item__thumb-icon" aria-hidden="true" />
                    <span class="fi-sr-only">Chưa có ảnh sản phẩm</span>
                @endif
            </div>
            <div class="cashback-order-group-item__body">
                <div class="cashback-order-group-item__title">
                    <strong class="cashback-order-group-item__name">{{ $name }}</strong>
                    @if ($isCurrent)
                        <span class="cashback-order-group-item__current">Dòng đang xem</span>
                    @endif
                </div>
                <div class="cashback-order-group-item__meta">
                    <span>SP #{{ $item['item_id'] ?: '—' }}</span>
                    @if (! empty($item['model_id']))
                        <span>· Model {{ $item['model_id'] }}</span>
                    @endif
                    <span>· SL {{ max(1, (int) ($item['quantity'] ?? 1)) }}</span>
                </div>
                <div class="cashback-order-group-item__statuses">
                    <span><small>Trạng thái hoàn</small><strong>{{ $item['payout_label'] }}</strong></span>
                    @if(! empty($item['shopee_status_label']))
                        <span><small>Shopee</small><strong>{{ $item['shopee_status_label'] }}</strong></span>
                    @endif
                    @if(! empty($item['item_status_label']) && $item['item_status_label'] !== $item['shopee_status_label'])
                        <span><small>Sản phẩm</small><strong>{{ $item['item_status_label'] }}</strong></span>
                    @endif
                    <span><small>Xác nhận hoa hồng</small><strong>{{ $item['certainty_label'] }}</strong></span>
                </div>
                <dl class="cashback-order-group-item__metrics">
                    <div><dt>Tổng HH:</dt><dd>{{ ($item['gross_commission_vnd'] ?? null) !== null ? $money($item['gross_commission_vnd']) : '—' }}</dd></div>
                    <div><dt>Shopee:</dt><dd>{{ ($item['shopee_commission_vnd'] ?? null) !== null ? $money($item['shopee_commission_vnd']) : '—' }}</dd></div>
                    <div><dt>Xtra:</dt><dd>{{ ($item['xtra_commission_vnd'] ?? null) !== null ? $money($item['xtra_commission_vnd']) : '—' }}</dd></div>
                    <div><dt>Phí MCN:</dt><dd>{{ $money($item['mcn_fee_vnd'] ?? 0) }}</dd></div>
                    <div><dt>Ròng:</dt><dd>{{ $money($item['net_commission_vnd'] ?? 0) }}</dd></div>
                    <div><dt>Hoàn thành viên:</dt><dd>{{ $money($item['cashback_amount_vnd'] ?? 0) }}</dd></div>
                    <div><dt>Đã cộng:</dt><dd>{{ $money($item['unlocked_amount_vnd'] ?? 0) }}</dd></div>
                </dl>
                @if(! empty($item['certainty_reason']) || ! empty($item['last_reconciled_checked_at']))
                    <div class="cashback-order-group-item__certainty">
                        @if(! empty($item['certainty_reason']))
                            Lý do chưa đủ căn cứ: {{ $item['certainty_reason'] }}
                        @endif
                        @if(! empty($item['last_reconciled_checked_at']))
                            @if(! empty($item['certainty_reason'])) · @endif
                            Kiểm tra gần nhất: {{ $item['last_reconciled_checked_at'] }}
                        @endif
                    </div>
                @endif
                @if(! empty($item['invalid_reason']))
                    <div class="cashback-order-group-item__invalid">Lý do: {{ $item['invalid_reason'] }}</div>
                @endif
            </div>
        </div>
    @endforeach
</div>
