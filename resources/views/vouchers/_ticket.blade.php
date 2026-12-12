@php
    $stateLabel = $voucher['status'] === 'expired' ? (($voucher['expired_reason'] ?? '') === 'usage' ? 'Hết lượt' : 'Hết hạn') : $stateLabels[$voucher['status']];
    $compact = $voucher['source'] === 'addlivetag' && $voucher['code'] && ! $discount && ! $minimum && ! $voucher['starts_at'] && ! $voucher['ends_at'];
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
<article class="voucher-ticket{{ $compact ? ' voucher-ticket-compact' : '' }}" data-voucher-id="{{ $voucher['id'] }}" data-category="{{ $voucher['category'] }}" data-type="{{ ($voucher['coin_percentage'] ?? 0) > 0 ? 'coin' : 'discount' }}" data-status="{{ $voucher['status'] }}" data-voucher-refresh-at="{{ $boundaries ? min($boundaries) : '' }}" data-voucher-retain-until="{{ $voucher['retain_until'] }}" data-voucher-expires-at="{{ $expiresAt }}">
    <div class="voucher-brand-icon">
        @if ($label === 'Shopee')
            <svg viewBox="0 0 40 44" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                <path d="M4 12h32l-2 26a3 3 0 0 1-3 3H9a3 3 0 0 1-3-3zM12 12a8 9 0 0 1 16 0"/>
                <path d="M25 20c-4-3-10-2-10 2 0 5 11 3 10 9 0 4-7 5-11 1"/>
            </svg>
        @else
            <x-ui-icon :name="$icon" />
        @endif
        <span>{{ $label }}</span>
    </div>
    <div class="voucher-ticket-content">
        @if ($compact)
            <h2 class="voucher-ticket-title"><code class="voucher-code">{{ $voucher['code'] }}</code></h2>
        @else
            @if ($shop)<span class="voucher-ticket-sub">{{ $shop }}</span>@endif
            <h2 class="voucher-ticket-title">{{ $discount ?? $summary }}</h2>
            @if ($discount && $summary !== $discount)<p class="voucher-ticket-sub">{{ $summary }}</p>@endif
            @if ($minimum)<p class="voucher-ticket-sub">{{ mb_strtoupper(mb_substr($minimum, 0, 1)).mb_substr($minimum, 1) }}</p>@endif
            @if (($voucher['coin_cap'] ?? 0) > 0)<p class="voucher-ticket-sub">Hoàn xu tối đa: {{ number_format($voucher['coin_cap'], 0, ',', '.') }}</p>@endif
            @if($voucher['conflicting_dates'] ?? false)<p class="voucher-stale">Thời hạn giữa các bản ghi không thống nhất.</p>@endif
            @if ($voucher['code'])<code class="voucher-code">{{ $voucher['code'] }}</code>@endif
        @endif
        <div class="voucher-ticket-meta">
            <span class="voucher-state">{{ $stateLabel }}</span>
            @if ($voucher['stale'])<span class="voucher-stale">Dữ liệu cũ</span>@endif
            @if ($validity)<span>{{ $validity }}</span>@endif
        </div>
        @if ($used !== null)
            <div class="voucher-usage"><span>{{ $used >= 100 ? 'Đã hết lượt theo nguồn' : 'Đã sử dụng theo nguồn: '.number_format($used,0,',','.').'%' }}</span><progress max="100" value="{{ $used }}" aria-label="Tỷ lệ sử dụng theo nguồn"></progress></div>
        @endif
        @unless ($compact)
            <details class="voucher-terms">
                <summary>Điều kiện <x-ui-icon name="chevron" /></summary>
                <div class="voucher-terms-body">
                    @if($shop)<p><strong>Shop:</strong> {{ $shop }}</p>@endif
                    <p>{{ $voucher['title'] }}</p>
                    @if($voucher['description'] && $voucher['description'] !== $voucher['title'])<p>{{ $voucher['description'] }}</p>@endif
                    <p>Nguồn: {{ $voucher['source'] === 'accesstrade' ? 'ACCESSTRADE' : 'AddLiveTag' }}</p>
                    <p>Kiểm tra điều kiện và lượt sử dụng trên Shopee trước khi đặt hàng.</p>
                </div>
            </details>
        @endunless
    </div>
    <div class="voucher-ticket-action">
        @if ($voucher['code'])
            @if ($voucher['status'] !== 'expired')
                <button type="button" class="voucher-copy-btn btn btn-secondary" data-copy-text="{{ $voucher['code'] }}" data-voucher-copy data-copy-done="Đã sao chép" aria-label="Sao chép mã {{ $voucher['code'] }}"><span data-copy-label>Sao chép</span></button>
            @else<span class="voucher-disabled">{{ $stateLabel }}</span>@endif
        @else
            <span class="voucher-ticket-sub">{{ $noCodeRequired ? 'Không cần mã (theo nguồn)' : 'Chưa có thông tin mã' }}</span>
            <a class="voucher-copy-btn btn btn-secondary" href="https://shopee.vn/m/ma-giam-gia" target="_blank" rel="noopener noreferrer">Kiểm tra <x-ui-icon name="external" /></a>
        @endif
    </div>
</article>
