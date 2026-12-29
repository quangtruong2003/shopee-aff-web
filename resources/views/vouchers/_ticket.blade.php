@php
    $cleanZeroClauses = static function (?string $text): string {
        $value = trim((string) $text);
        if ($value === '') {
            return '';
        }
        $zeroNum = '(?<!\d)0(?:[.,]0+)?(?:\s*(?:vnđ|vnd|đồng|₫|đ|k|triệu))?(?!\p{L}|\d|[.,]\d)';
        $value = (string) preg_replace('/\s*\(\s*tối\s+đa\s+'.$zeroNum.'\s*\)/iu', '', $value);
        $value = (string) preg_replace('/\s*[-–—,:·]?\s*tối\s+đa\s*[: ]*\s*'.$zeroNum.'/iu', '', $value);
        $value = (string) preg_replace('/\s*[-–—,:·]?\s*(?:cho\s+|áp\s+dụng\s+cho\s+)?đơn(?:\s+hàng)?\s+(?:tối\s+thiểu|từ)\s*[: ]*\s*'.$zeroNum.'/iu', '', $value);
        $value = (string) preg_replace('/\s{2,}/u', ' ', $value);

        return trim($value, " \t\n\r\0\x0B-–—,·:");
    };
    $cleanedTitle = $cleanZeroClauses($ticketTitle);
    if ($cleanedTitle !== '') {
        $ticketTitle = $cleanedTitle;
    }
    $summary = $cleanZeroClauses($summary);
    if ($summary === '') {
        $summary = $ticketTitle;
    }
    if (is_string($minimum) && $minimum !== '') {
        $cleanedMinimum = $cleanZeroClauses($minimum);
        $minimum = $cleanedMinimum !== '' ? $cleanedMinimum : null;
    }
    $stateLabel = $voucher['status'] === 'expired' ? (($voucher['expired_reason'] ?? '') === 'usage' ? 'Hết lượt' : 'Hết hạn') : $stateLabels[$voucher['status']];
    $compact = $voucher['source'] === 'addlivetag' && $voucher['code'] && ! $discount && ! $minimum && ! $voucher['starts_at'] && ! $voucher['ends_at'];
    $icon = match($voucher['category']) {'shop'=>'store', 'shipping'=>'truck', 'vip'=>'crown', default=>($voucher['coin_percentage'] ?? 0) > 0 ? 'coins' : 'tag'};
    $formatTime = static fn (?int $timestamp, bool $dateOnly): ?string => $timestamp
        ? \Illuminate\Support\Carbon::createFromTimestamp($timestamp, 'Asia/Ho_Chi_Minh')->format($dateOnly ? 'd/m/Y' : 'H:i d/m/Y')
        : null;
    $startTime = $formatTime($voucher['starts_at'], $voucher['start_date_only'] ?? false);
    $endTime = $formatTime($voucher['ends_at'], $voucher['end_date_only'] ?? false);
    $validity = $voucher['status'] === 'upcoming' && $startTime
        ? 'Bắt đầu '.$startTime : ($endTime ? 'HSD '.$endTime : null);
    $noCodeRequired = ! $voucher['code'] && preg_match('/(?:không cần (?:nhập )?mã|không yêu cầu mã)/iu', $voucher['title'].' '.($voucher['description'] ?? '')) === 1;
    $expiresAt = $voucher['ends_at'] && ($voucher['end_date_only'] ?? false)
        ? \Illuminate\Support\Carbon::createFromTimestamp($voucher['ends_at'], 'Asia/Ho_Chi_Minh')->addDay()->startOfDay()->timestamp
        : $voucher['ends_at'];
    $used = is_numeric($voucher['percentage_used']) ? max(0,min(100,(float)$voucher['percentage_used'])) : null;
    $boundaries = array_filter([$voucher['starts_at'], $voucher['ends_at'], $voucher['fresh_until'], $voucher['retain_until']], fn ($v) => $v && $v > now()->timestamp);
    if (($voucher['start_date_only'] ?? false) || ($voucher['end_date_only'] ?? false)) {
        $boundaries[] = now('Asia/Ho_Chi_Minh')->addDay()->startOfDay()->timestamp;
    }
    $brandLogoAlt = $shop ? 'Logo '.$shop : 'Ưu đãi '.$label;
@endphp
<article class="voucher-ticket{{ $compact ? ' voucher-ticket-compact' : '' }}" data-voucher-id="{{ $voucher['id'] }}" data-category="{{ $voucher['category'] }}" data-type="{{ ($voucher['coin_percentage'] ?? 0) > 0 ? 'coin' : 'discount' }}" data-status="{{ $voucher['status'] }}" data-voucher-refresh-at="{{ $boundaries ? min($boundaries) : '' }}" data-voucher-retain-until="{{ $voucher['retain_until'] }}" data-voucher-expires-at="{{ $expiresAt }}" data-voucher-expired-label="{{ $stateLabel }}">
    <div class="voucher-brand-icon">
        <div class="voucher-brand-artwork">
            @if (! empty($voucher['image_url']))
                <img src="{{ $voucher['image_url'] }}" alt="{{ $brandLogoAlt }}" width="62" height="62" loading="lazy" decoding="async"
                     referrerpolicy="no-referrer" data-image-fallback>
                <span data-image-placeholder hidden aria-hidden="true"><x-ui-icon :name="$icon" /></span>
            @else
                <x-ui-icon :name="$icon" />
            @endif
        </div>
        <span>{{ $label }}</span>
    </div>
    <div class="voucher-ticket-content">
        @if ($compact)
            <h2 class="voucher-ticket-title"><code class="voucher-code">{{ $voucher['code'] }}</code></h2>
        @else
            @if ($shop)<span class="voucher-ticket-sub">{{ $shop }}</span>@endif
            <h2 class="voucher-ticket-title">{{ $ticketTitle }}</h2>
            @if ($summary !== $ticketTitle)<p class="voucher-ticket-sub">{{ $summary }}</p>@endif
            @if ($minimum)<p class="voucher-ticket-sub">{{ mb_strtoupper(mb_substr($minimum, 0, 1)).mb_substr($minimum, 1) }}</p>@endif
            @if (($voucher['coin_cap'] ?? 0) > 0)<p class="voucher-ticket-sub">Hoàn xu tối đa: {{ number_format($voucher['coin_cap'], 0, ',', '.') }}</p>@endif
            @if($voucher['conflicting_dates'] ?? false)<p class="voucher-stale">Thời hạn giữa các bản ghi không thống nhất.</p>@endif
            @if ($voucher['code'])<code class="voucher-code">{{ $voucher['code'] }}</code>@endif
        @endif
        <div class="voucher-ticket-meta">
            <span class="voucher-state">{{ $stateLabel }}</span>
            @if ($voucher['stale'])<span class="voucher-stale">Dữ liệu cũ</span>@endif
            @if ($validity)<span class="voucher-validity"><x-ui-icon name="clock" />{{ $validity }}</span>@endif
        </div>
        @if ($used !== null)
            <div class="voucher-usage"><span class="num-tabular">{{ $used >= 100 ? 'Đã hết lượt theo nguồn' : 'Đã sử dụng theo nguồn: '.number_format($used,0,',','.').'%' }}</span><progress max="100" value="{{ $used }}" aria-label="Tỷ lệ sử dụng theo nguồn"></progress></div>
        @endif
        @unless ($compact)
            <button type="button" class="voucher-terms-trigger" data-voucher-terms-open aria-haspopup="dialog" aria-controls="voucher-terms-dialog">Điều kiện <x-ui-icon name="chevron" /></button>
            <details class="voucher-terms" data-voucher-terms>
                <summary>Điều kiện <x-ui-icon name="chevron" /></summary>
                @include('vouchers._terms')
            </details>
        @endunless
    </div>
    <div class="voucher-ticket-action">
        @if ($voucher['code'])
            @if ($voucher['status'] !== 'expired')
                <button type="button" class="voucher-copy-btn btn btn-secondary" data-copy-text="{{ $voucher['code'] }}" data-voucher-copy data-copy-done="Đã sao chép" aria-label="Sao chép mã {{ $voucher['code'] }}"><span data-copy-label aria-live="polite">Sao chép</span></button>
            @else<span class="voucher-disabled">{{ $stateLabel }}</span>@endif
        @else
            <span class="voucher-ticket-sub">{{ $noCodeRequired ? 'Không cần mã (theo nguồn)' : 'Chưa có thông tin mã' }}</span>
            @if (($shopeeVoucherUrl ?? '') !== '')
                <a class="voucher-copy-btn btn btn-secondary" href="{{ $shopeeVoucherUrl }}" target="_blank" rel="noopener noreferrer nofollow sponsored" aria-label="Kiểm tra {{ $ticketTitle }} trên sàn đối tác">Kiểm tra <x-ui-icon name="external" /></a>
            @endif
        @endif
    </div>
</article>
