@php
    $money = fn ($value): string => number_format((int) $value, 0, ',', '.').'đ';
@endphp
<div class="cashback-order-group-items">
    @foreach($items as $item)
        @php
            $imageUrl = $item['item_image_url'] ?? null;
            $name = trim((string) ($item['item_name'] ?? '')) ?: ($item['item_id'] ? 'Sản phẩm #'.$item['item_id'] : 'Sản phẩm');
        @endphp
        <div class="cashback-order-group-item">
            <div class="cashback-order-group-item__thumb" @if(! $imageUrl) title="Chưa có ảnh sản phẩm" @endif>
                @if($imageUrl)
                    <img src="{{ $imageUrl }}" alt="{{ $name }}" width="56" height="56" loading="lazy" decoding="async">
                @else
                    <x-filament::icon icon="heroicon-o-shopping-bag" class="cashback-order-group-item__thumb-icon" aria-hidden="true" />
                    <span class="fi-sr-only">Chưa có ảnh sản phẩm</span>
                @endif
            </div>
            <div class="cashback-order-group-item__body">
                <strong class="cashback-order-group-item__name">{{ $name }}</strong>
                <div class="cashback-order-group-item__meta">
                    <span>SL: {{ max(1, (int) ($item['quantity'] ?? 1)) }}</span>
                    <span>· {{ $item['payout_label'] }}</span>
                    @if(! empty($item['shopee_status_label']))
                        <span>· Sàn: {{ $item['shopee_status_label'] }}</span>
                    @endif
                    @if(! empty($item['item_status_label']) && $item['item_status_label'] !== $item['shopee_status_label'])
                        <span>· SP: {{ $item['item_status_label'] }}</span>
                    @endif
                </div>
                <div class="cashback-order-group-item__metrics">
                    <span>Tổng HH: <strong>{{ ($item['gross_commission_vnd'] ?? null) !== null ? $money($item['gross_commission_vnd']) : '—' }}</strong></span>
                    <span>Shopee: <strong>{{ ($item['shopee_commission_vnd'] ?? null) !== null ? $money($item['shopee_commission_vnd']) : '—' }}</strong></span>
                    <span>Xtra: <strong>{{ ($item['xtra_commission_vnd'] ?? null) !== null ? $money($item['xtra_commission_vnd']) : '—' }}</strong></span>
                    <span>Phí MCN: <strong>{{ $money($item['mcn_fee_vnd'] ?? 0) }}</strong></span>
                    <span>Ròng: <strong>{{ $money($item['net_commission_vnd'] ?? 0) }}</strong></span>
                    <span>Hoàn thành viên: <strong>{{ $money($item['cashback_amount_vnd'] ?? 0) }}</strong></span>
                    <span>Đã cộng: <strong>{{ $money($item['unlocked_amount_vnd'] ?? 0) }}</strong></span>
                </div>
                <div class="cashback-order-group-item__certainty">
                    Xác nhận hoa hồng: <strong>{{ $item['certainty_label'] }}</strong>
                    @if(! empty($item['certainty_reason']))
                        · {{ $item['certainty_reason'] }}
                    @endif
                    @if(! empty($item['last_reconciled_checked_at']))
                        · Kiểm tra gần nhất: {{ $item['last_reconciled_checked_at'] }}
                    @endif
                </div>
                @if(! empty($item['invalid_reason']))
                    <div class="cashback-order-group-item__invalid">Lý do: {{ $item['invalid_reason'] }}</div>
                @endif
            </div>
        </div>
    @endforeach
</div>
