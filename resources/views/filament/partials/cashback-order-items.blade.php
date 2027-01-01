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
                    <span>Số lượng: {{ max(1, (int) ($item['quantity'] ?? 1)) }}</span>
                    <span>· {{ $item['payout_label'] }}</span>
                    @if(! empty($item['shopee_status_label']))
                        <span>· Shopee: {{ $item['shopee_status_label'] }}</span>
                    @endif
                    @if(! empty($item['item_status_label']) && $item['item_status_label'] !== $item['shopee_status_label'])
                        <span>· Sản phẩm: {{ $item['item_status_label'] }}</span>
                    @endif
                </div>
                <dl class="cashback-order-group-item__metrics admin-readonly-pairs">
                    <div><dt>Tiền hoàn:</dt> <dd><strong>{{ $money($item['cashback_amount_vnd'] ?? 0) }}</strong></dd></div>
                    <div><dt>Đã cộng ví:</dt> <dd><strong>{{ $money($item['unlocked_amount_vnd'] ?? 0) }}</strong></dd></div>
                </dl>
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
                @if($item['has_clawback'])
                    <div class="cashback-order-group-item__invalid">Có truy thu</div>
                @endif
                <details class="cashback-order-group-item__breakdown">
                    <summary>
                        <x-filament::icon icon="heroicon-o-chevron-right" class="cashback-order-group-item__indicator" aria-hidden="true" />
                        <span>Chi tiết hoa hồng<span class="fi-sr-only">: {{ $name }}</span></span>
                    </summary>
                    <dl class="cashback-order-group-item__metrics admin-readonly-pairs">
                        <div><dt>Hoa hồng gộp:</dt> <dd><strong>{{ ($item['gross_commission_vnd'] ?? null) !== null ? $money($item['gross_commission_vnd']) : '—' }}</strong></dd></div>
                        <div><dt>Shopee:</dt> <dd><strong>{{ ($item['shopee_commission_vnd'] ?? null) !== null ? $money($item['shopee_commission_vnd']) : '—' }}</strong></dd></div>
                        <div><dt>Xtra:</dt> <dd><strong>{{ ($item['xtra_commission_vnd'] ?? null) !== null ? $money($item['xtra_commission_vnd']) : '—' }}</strong></dd></div>
                        <div><dt>Phí MCN:</dt> <dd><strong>{{ $money($item['mcn_fee_vnd'] ?? 0) }}</strong></dd></div>
                        <div><dt>Hoa hồng ròng:</dt> <dd><strong>{{ $money($item['net_commission_vnd'] ?? 0) }}</strong></dd></div>
                    </dl>
                </details>
            </div>
        </div>
    @endforeach
</div>
