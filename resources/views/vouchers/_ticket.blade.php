@php
    $stateLabel = $voucher['status'] === 'expired' ? (($voucher['expired_reason'] ?? '') === 'usage' ? 'Hết lượt' : 'Hết hạn') : $stateLabels[$voucher['status']];
    $missing = $voucher['source'] === 'addlivetag' && ! $discount;
    $icon = match($voucher['category']) {'shop'=>'store', 'shipping'=>'truck', 'vip'=>'crown', default=>($voucher['coin_percentage'] ?? 0) > 0 ? 'coins' : 'tag'};
    $validity = null;
    if ($voucher['status'] === 'upcoming' && $voucher['starts_at']) {
        $validity = 'Bắt đầu '.\Illuminate\Support\Carbon::createFromTimestamp($voucher['starts_at'], 'Asia/Ho_Chi_Minh')->format(($voucher['start_date_only'] ?? false) ? 'd/m/Y' : 'H:i d/m/Y').(($voucher['start_date_only'] ?? false) ? ' · Chưa rõ giờ' : '');
    } elseif ($voucher['ends_at']) {
        $validity = 'Hết hạn '.\Illuminate\Support\Carbon::createFromTimestamp($voucher['ends_at'], 'Asia/Ho_Chi_Minh')->format(($voucher['end_date_only'] ?? false) ? 'd/m/Y' : 'H:i d/m/Y').(($voucher['end_date_only'] ?? false) ? ' · Chưa rõ giờ' : '');
    }
    $noCodeRequired = ! $voucher['code'] && preg_match('/(?:không cần (?:nhập )?mã|không yêu cầu mã)/iu', $voucher['title'].' '.($voucher['description'] ?? '')) === 1;
    $expiresAt = $voucher['ends_at'] && ($voucher['end_date_only'] ?? false)
        ? \Illuminate\Support\Carbon::createFromTimestamp($voucher['ends_at'], 'Asia/Ho_Chi_Minh')->addDay()->startOfDay()->timestamp
        : $voucher['ends_at'];
    $used = is_numeric($voucher['percentage_used']) ? max(0,min(100,(float)$voucher['percentage_used'])) : null;
    $boundaries = array_filter([$voucher['starts_at'], $voucher['ends_at'], $voucher['fresh_until'], $voucher['retain_until']], fn ($v) => $v && $v > now()->timestamp);
    if (($voucher['start_date_only'] ?? false) || ($voucher['end_date_only'] ?? false)) {
        $boundaries[] = now('Asia/Ho_Chi_Minh')->addDay()->startOfDay()->timestamp;
    }
@endphp
<article class="voucher-ticket" data-voucher-id="{{ $voucher['id'] }}" data-category="{{ $voucher['category'] }}" data-type="{{ ($voucher['coin_percentage'] ?? 0) > 0 ? 'coin' : 'discount' }}" data-status="{{ $voucher['status'] }}" data-voucher-refresh-at="{{ $boundaries ? min($boundaries) : '' }}" data-voucher-retain-until="{{ $voucher['retain_until'] }}" data-voucher-expires-at="{{ $expiresAt }}">
    <div class="voucher-ticket-head">
        <div class="voucher-brand-icon"><x-ui-icon :name="$icon" /></div>
        <div class="voucher-ticket-content">
            <div class="voucher-ticket-top"><span class="voucher-kind">{{ $shop ?: $label }}</span><span class="voucher-state">{{ $stateLabel }}</span></div>
            <h2 class="voucher-ticket-title">{{ $missing ? 'Chưa có thông tin ưu đãi' : ($discount ?? $summary) }}</h2>
            @if ($discount && $summary !== $discount)<p class="voucher-ticket-sub">{{ $summary }}</p>@endif
            @if ($minimum)<p class="voucher-ticket-sub">{{ mb_strtoupper(mb_substr($minimum, 0, 1)).mb_substr($minimum, 1) }}</p>@endif
            @if ($missing)<p class="voucher-ticket-sub">Chưa xác định mức giảm, điều kiện và thời hạn.</p>@endif
            @if (($voucher['coin_cap'] ?? 0) > 0)<p class="voucher-ticket-sub">Hoàn xu tối đa: {{ number_format($voucher['coin_cap'], 0, ',', '.') }}</p>@endif
            @if($voucher['stale'])<p class="voucher-stale">Dữ liệu cũ</p>@endif
            @if($voucher['conflicting_dates'] ?? false)<p class="voucher-stale">Thời hạn giữa các bản ghi không thống nhất.</p>@endif
        </div>
    </div>
    @if ($used !== null)
        <div class="voucher-usage"><span>{{ $used >= 100 ? 'Đã hết lượt theo nguồn' : 'Đã sử dụng theo nguồn: '.number_format($used,0,',','.').'%' }}</span><progress max="100" value="{{ $used }}" aria-label="Tỷ lệ sử dụng theo nguồn"></progress></div>
    @endif
    <div class="voucher-ticket-action">
        @if ($voucher['code'])
            <code class="voucher-code">{{ $voucher['code'] }}</code>
            @if ($voucher['status'] !== 'expired')
                <button type="button" class="voucher-copy-btn btn btn-primary" data-copy-text="{{ $voucher['code'] }}" data-voucher-copy data-copy-done="Đã sao chép" aria-label="Sao chép mã {{ $voucher['code'] }}"><span data-copy-label>Sao chép</span></button>
            @else<span class="voucher-disabled">{{ $stateLabel }}</span>@endif
        @else
            <span class="voucher-ticket-sub">{{ $noCodeRequired ? 'Không cần mã (theo nguồn)' : 'Chưa có thông tin mã' }}</span>
            <a class="voucher-copy-btn btn btn-secondary" href="https://shopee.vn/m/ma-giam-gia" target="_blank" rel="noopener noreferrer">Kiểm tra <x-ui-icon name="external" /></a>
        @endif
    </div>
    <div class="voucher-ticket-foot"><div class="voucher-validity"><x-ui-icon name="clock" /><span>{{ $validity ?: 'Chưa xác minh thời hạn' }}</span></div></div>
    <details class="voucher-terms">
        <summary>Điều kiện sử dụng <x-ui-icon name="chevron" /></summary>
        <div class="voucher-terms-body">
            @if($shop)<p><strong>Shop:</strong> {{ $shop }}</p>@endif
            <p>{{ $voucher['title'] }}</p>
            @if($voucher['description'] && $voucher['description'] !== $voucher['title'])<p>{{ $voucher['description'] }}</p>@endif
            <p>Nguồn: {{ $voucher['source'] === 'accesstrade' ? 'ACCESSTRADE' : 'AddLiveTag' }}</p>
            <p>Kiểm tra điều kiện và lượt sử dụng trên Shopee trước khi đặt hàng.</p>
        </div>
    </details>
</article>
