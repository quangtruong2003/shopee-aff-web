@props(['user'=>null,'eligibility'=>null,'held'=>null,'settings'=>null,'orderSummary'=>null])
@php
    $money = fn($v) => number_format($v,0,',','.').'đ';
    $available = $user?->available_balance;
    $can = $eligibility['can_withdraw'] ?? false;
    $hasBank = (bool) ($eligibility['has_bank_info'] ?? false);
    $bankCooling = (bool) ($eligibility['bank_in_cooldown'] ?? false);
    $hasMethod = (bool) ($eligibility['has_verification_method'] ?? false);
    $ready = $can && $hasBank && ! $bankCooling && $hasMethod;
@endphp
<section class="finance-balance" aria-label="Số dư và hạn mức rút">
    <div class="finance-main-balance">
        <div>
            <p class="field-hint">Số dư khả dụng</p>
            <div class="finance-amount num-tabular {{ $available < 0 ? 'order-negative':'' }}">@if($user){{ $money($available) }}@else<span class="shimmer page-skel-amount"></span>@endif</div>
            <p class="field-hint">{{ $available < 0 ? 'Đang bù trừ tiền hoàn' : 'Số tiền có thể yêu cầu rút khi đủ điều kiện' }}</p>
        </div>
        <div class="finance-hero-actions">
            <img src="{{ \App\Support\PublicAsset::url('brand/wallet.webp') }}"
                srcset="{{ \App\Support\PublicAsset::url('brand/wallet-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/wallet.webp') }} 540w"
                sizes="(max-width: 639px) 88px, 112px" width="540" height="270" alt="" decoding="async" fetchpriority="high" class="finance-hero-art">
            @if($user)<a class="btn btn-primary" href="{{ route('wallet.form') }}">Rút tiền <x-ui-icon name="arrow" /></a>@else<span class="btn btn-primary" aria-disabled="true">Rút tiền <x-ui-icon name="arrow" /></span>@endif
        </div>
    </div>
    <div class="finance-secondary">
        <div>
            <div class="finance-secondary-head">
                <p class="field-hint">Số dư chờ duyệt</p>
                <a href="{{ route('orders.index') }}" class="text-link">Xem đơn hàng <x-ui-icon name="arrow" /></a>
            </div>
            <strong class="num-tabular">@if($user){{ $money($user->pending_balance) }}@else<span class="shimmer page-skel-amount"></span>@endif</strong>
            @if($orderSummary !== null)
                <p class="finance-secondary-meta num-tabular">Dự kiến {{ $money($orderSummary['pending'] ?? 0) }} · Chờ xác nhận {{ $money($orderSummary['ready'] ?? 0) }}</p>
            @elseif($user === null)
                <p class="finance-secondary-meta"><span class="shimmer-soft page-skel-line"></span></p>
            @endif
            <p class="field-hint">Chưa thể rút cho đến khi sàn xác nhận hoa hồng.</p>
        </div>
        <div>
            <div class="finance-secondary-head">
                <p class="field-hint">Đang tạm giữ</p>
                @if($user)<a href="{{ route('wallet.index', ['tab' => 'withdrawals']) }}" data-ajax-link data-ajax-target="wallet" class="text-link">Lệnh rút <x-ui-icon name="arrow" /></a>@endif
            </div>
            <strong class="num-tabular">@if($held !== null){{ $money($held) }}@else<span class="shimmer page-skel-amount"></span>@endif</strong>
            @if($eligibility !== null)
                <p class="finance-secondary-meta num-tabular">Đã hoàn tất {{ number_format((int) ($eligibility['paid_withdrawals_count'] ?? 0), 0, ',', '.') }} lần rút tiền</p>
            @elseif($user === null)
                <p class="finance-secondary-meta"><span class="shimmer-soft page-skel-line"></span></p>
            @endif
            <p class="field-hint">Đã trừ khỏi số dư khả dụng khi gửi lệnh rút.</p>
        </div>
    </div>
    <div class="finance-threshold">
        @if($eligibility)
            <div class="finance-threshold-head"><h2 class="num-tabular">{{ $eligibility['is_first_withdrawal'] ? 'Mốc rút tiền lần đầu':'Mốc rút tiền tiếp theo' }}: {{ $money($eligibility['min_amount_vnd']) }}</h2><span class="field-hint num-tabular">Phí: {{ $money($eligibility['fee_vnd']) }}</span></div>
            @if($eligibility['shortfall_vnd'] > 0)<progress max="100" value="{{ $eligibility['progress_percent'] }}" class="sp-progress" aria-label="Tiến độ đạt hạn mức"></progress><p class="field-hint num-tabular">Cần thêm {{ $money($eligibility['shortfall_vnd']) }} · {{ $eligibility['progress_percent'] }}%</p>@elseif($ready)<p class="finance-ready-pill"><x-ui-icon name="check" /><span>Đủ điều kiện rút tiền</span></p>@endif
            @if($eligibility['needs_verification'] ?? false)<p class="wallet-condition">Vui lòng <a href="{{ route('profile.edit', ['section' => 'connections']) }}" class="text-link">liên kết Google hoặc Telegram</a> trước khi rút tiền.</p>@elseif($eligibility['is_locked'])<p class="wallet-condition order-negative">Tài khoản đang tạm khóa rút tiền. @if($settings?->support_url)<a class="text-link" href="{{ $settings->support_url }}" target="_blank" rel="noopener noreferrer">Liên hệ hỗ trợ</a>@endif</p>@elseif($eligibility['has_pending_withdrawal'])<p class="wallet-condition">Bạn có lệnh rút đang chờ duyệt. <a class="text-link" href="{{ route('wallet.index',['tab'=>'withdrawals']) }}">Xem lệnh rút</a></p>@elseif(!$hasBank)<p class="wallet-condition">Vui lòng <a href="{{ route('profile.edit', ['section' => 'bank']) }}" class="text-link">thêm tài khoản ngân hàng nhận tiền</a> trước khi rút tiền.</p>@elseif($bankCooling)<p class="wallet-condition">Tài khoản nhận tiền mới khả dụng từ {{ $eligibility['bank_cooldown_ends_at'] }}.</p>@elseif(!$hasMethod)<p class="wallet-condition">Vui lòng <a href="{{ route('profile.edit', ['section' => 'connections']) }}" class="text-link">thêm phương thức xác minh Google hoặc Telegram</a> trước khi rút tiền.</p>@elseif($available < 0)<p class="wallet-condition">Tiền hoàn khả dụng phát sinh tiếp theo sẽ bù vào số dư âm. <a class="text-link" href="{{ route('wallet.index',['type'=>'clawback_deduct']) }}">Xem giao dịch thu hồi</a></p>@elseif(!$can && $eligibility['shortfall_vnd'] === 0)<p class="wallet-condition">Số tiền thực nhận sau phí phải lớn hơn 0đ.</p>@endif
            @if($eligibility['is_first_withdrawal'])<p class="field-hint num-tabular">Các lần sau từ {{ $money(max(1000,(int) ($settings?->subsequent_withdrawal_min_vnd ?? 0),$eligibility['fee_vnd']+1)) }} sau khi rút thành công.</p>@endif
        @else<div class="finance-threshold-head"><h2>Mốc rút tiền tối thiểu <span class="shimmer-soft page-skel-count"></span></h2><span class="field-hint">Phí: <span class="shimmer-soft page-skel-count"></span></span></div><div class="shimmer-soft page-skel-progress"></div><p class="field-hint">Điều kiện rút tiền</p>@endif
    </div>
</section>
