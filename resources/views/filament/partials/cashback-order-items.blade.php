@php
    $money = fn ($value): string => number_format((int) $value, 0, ',', '.').'đ';
@endphp
<div class="cashback-order-group-items" style="display:grid;gap:12px;min-width:0">
    @foreach($items as $item)
        @php
            $imageUrl = $item['item_image_url'] ?? null;
            $name = trim((string) ($item['item_name'] ?? '')) ?: ($item['item_id'] ? 'Sản phẩm #'.$item['item_id'] : 'Sản phẩm');
        @endphp
        <div class="cashback-order-group-item" style="display:flex;gap:12px;align-items:flex-start;padding:12px;border:1px solid rgba(148,163,184,.35);border-radius:10px;min-width:0">
            <div style="width:56px;height:56px;flex:none;border-radius:8px;overflow:hidden;background:rgba(148,163,184,.18);display:grid;place-items:center">
                @if($imageUrl)
                    <img src="{{ $imageUrl }}" alt="{{ $name }}" width="56" height="56" loading="lazy" decoding="async" style="width:100%;height:100%;object-fit:cover;display:block">
                @else
                    <span style="font-size:11px;opacity:.7">Không ảnh</span>
                @endif
            </div>
            <div style="display:grid;gap:4px;min-width:0;flex:1">
                <strong style="overflow-wrap:anywhere">{{ $name }}</strong>
                <div style="display:flex;flex-wrap:wrap;gap:6px;font-size:12px;opacity:.85">
                    <span>SL: {{ max(1, (int) ($item['quantity'] ?? 1)) }}</span>
                    <span>· {{ $item['payout_label'] }}</span>
                    @if(! empty($item['shopee_status_label']))
                        <span>· Sàn: {{ $item['shopee_status_label'] }}</span>
                    @endif
                    @if(! empty($item['item_status_label']) && $item['item_status_label'] !== $item['shopee_status_label'])
                        <span>· SP: {{ $item['item_status_label'] }}</span>
                    @endif
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:6px 12px;font-size:12px">
                    <span>Tổng HH: <strong>{{ ($item['gross_commission_vnd'] ?? null) !== null ? $money($item['gross_commission_vnd']) : '—' }}</strong></span>
                    <span>Shopee: <strong>{{ ($item['shopee_commission_vnd'] ?? null) !== null ? $money($item['shopee_commission_vnd']) : '—' }}</strong></span>
                    <span>Xtra: <strong>{{ ($item['xtra_commission_vnd'] ?? null) !== null ? $money($item['xtra_commission_vnd']) : '—' }}</strong></span>
                    <span>Phí MCN: <strong>{{ $money($item['mcn_fee_vnd'] ?? 0) }}</strong></span>
                    <span>Ròng: <strong>{{ $money($item['net_commission_vnd'] ?? 0) }}</strong></span>
                    <span>Hoàn thành viên: <strong>{{ $money($item['cashback_amount_vnd'] ?? 0) }}</strong></span>
                    <span>Đã cộng: <strong>{{ $money($item['unlocked_amount_vnd'] ?? 0) }}</strong></span>
                </div>
                <div style="font-size:12px;opacity:.85">
                    Xác nhận hoa hồng: <strong>{{ $item['certainty_label'] }}</strong>
                    @if(! empty($item['certainty_reason']))
                        · {{ $item['certainty_reason'] }}
                    @endif
                    @if(! empty($item['last_reconciled_checked_at']))
                        · Kiểm tra gần nhất: {{ $item['last_reconciled_checked_at'] }}
                    @endif
                </div>
                @if(! empty($item['invalid_reason']))
                    <div style="font-size:12px;color:#b91c1c">Lý do: {{ $item['invalid_reason'] }}</div>
                @endif
            </div>
        </div>
    @endforeach
</div>
