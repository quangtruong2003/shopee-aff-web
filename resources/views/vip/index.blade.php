@extends('layouts.app')

@section('title', 'Gói thành viên VIP | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))
@section('description', 'So sánh các gói thành viên VIP với bảng minh họa số tiền hoàn thực tế và điều kiện áp dụng minh bạch.')

@section('content')
    @php
        $money = static fn (int $amount): string => number_format($amount, 0, ',', '.') . 'đ';
        $vietQrActive = $vietQrEnabled && $vietQrConfigured;
        $canCheckout = $user !== null && ($walletConversionEnabled || $vietQrActive);
        $baseWithdrawalFeeVnd = (int) $appSetting->withdrawal_fee_vnd;
        $usedBoostThisMonth = $activeSubscription !== null
            ? (int) ($monthlyBoostUsedVnd ?? 0)
            : 0;
        $monthlyCapVnd = $activeSubscription !== null ? max(1, (int) $activeSubscription->monthly_boost_cap_vnd_snapshot) : 1;
        $capProgress = $activeSubscription !== null
            ? min(100, (int) floor(($usedBoostThisMonth * 100) / $monthlyCapVnd))
            : 0;
        $pendingVietQrExpiresAt = $pendingVietQrOrder?->created_at?->copy()->addHours(24);
        $paymentSummaryParts = [];
        if ($walletConversionEnabled) {
            $paymentSummaryParts[] = $walletDiscountPercent > 0
                ? "quy đổi từ số dư ví (giảm {$walletDiscountPercent}%)"
                : 'quy đổi từ số dư ví';
        }
        if ($vietQrActive) {
            $paymentSummaryParts[] = 'chuyển khoản VietQR 0% phí';
        }
        $paymentSummaryText = $paymentSummaryParts !== []
            ? ' Hỗ trợ ' . implode(' hoặc ', $paymentSummaryParts) . '.'
            : '';
    @endphp

    <div class="account-screen sp-account-page growth-page" data-growth-page="vip">
        <header class="growth-hero">
            <div class="growth-hero-copy">
                <h1 class="page-title">Gói thành viên VIP</h1>
                <p class="page-description">
                    Tùy chọn cộng thêm thưởng hoàn tiền trên các đơn mua sắm đặt trong thời gian gói còn hạn. Tài khoản miễn phí vẫn đổi link và rút tiền bình thường.{{ $paymentSummaryText }}
                </p>
                @auth
                    <div class="growth-hero-actions">
                        <a class="btn btn-secondary" href="{{ route('wallet.index') }}">
                            <x-ui-icon name="wallet" /> Số dư ví: <span class="num-tabular">{{ $money($availableBalance) }}</span>
                        </a>
                    </div>
                @endauth
            </div>
            <img class="growth-hero-art"
                src="{{ \App\Support\PublicAsset::url('brand/wallet.webp') }}"
                srcset="{{ \App\Support\PublicAsset::url('brand/wallet-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/wallet.webp') }} 540w"
                sizes="(max-width: 639px) 132px, 192px"
                width="540" height="270" alt="" decoding="async" fetchpriority="high">
        </header>

        {{-- Active VIP Status (Authenticated VIP members only) --}}
        @if($activeSubscription !== null)
            <section class="finance-balance growth-vip-active" aria-labelledby="vip-active-heading">
                <div class="finance-main-balance">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 id="vip-active-heading" class="section-title">{{ $activeSubscription->plan?->name ?: 'Thành viên VIP' }}</h2>
                            <x-status-badge type="vip" status="active" />
                        </div>
                        <p class="growth-vip-boost-headline num-tabular mt-1">
                            +{{ (int) $activeSubscription->cashback_boost_percent_snapshot }}% thưởng hoàn tiền VIP
                        </p>
                        <p class="field-hint mt-1">
                            Hiệu lực đến <strong class="num-tabular">{{ $activeSubscription->ends_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') ?: 'Không giới hạn' }}</strong>.
                            Nâng cấp gói cao hơn sẽ có hiệu lực ngay.
                        </p>
                    </div>
                    <div class="growth-vip-perks-badges">
                        @if($activeSubscription->plan?->priority_withdrawal)
                            <span class="record-status" data-tone="success"><x-ui-icon name="check" /><span>Ưu tiên duyệt lệnh rút</span></span>
                        @endif
                        @if($activeSubscription->plan?->zero_withdrawal_fee && $baseWithdrawalFeeVnd > 0)
                            <span class="record-status" data-tone="success"><x-ui-icon name="check" /><span>Phí rút 0đ</span></span>
                        @endif
                    </div>
                </div>
                <div class="finance-threshold">
                    <div class="finance-threshold-head">
                        <h3>Hạn mức thưởng thêm tháng {{ now('Asia/Ho_Chi_Minh')->format('m/Y') }}</h3>
                        <span class="field-hint num-tabular">{{ $money($usedBoostThisMonth) }} / {{ $money((int) $activeSubscription->monthly_boost_cap_vnd_snapshot) }}</span>
                    </div>
                    <progress class="sp-progress" max="100" value="{{ $capProgress }}" aria-label="Tiến độ hạn mức thưởng thêm VIP trong tháng"></progress>
                    <p class="field-hint">Hạn mức thưởng thêm tự động làm mới vào ngày 01 hàng tháng.</p>
                </div>
            </section>
        @endif

        {{-- Pending VietQR Payment Instruction Card --}}
        @if($pendingVietQrOrder !== null && $pendingVietQrDetails !== null && $vietQrActive)
            <section id="vip-vietqr-payment" class="sp-panel-card growth-vietqr-card" aria-labelledby="vip-vietqr-heading">
                <div class="sp-panel-head">
                    <div>
                        <h2 id="vip-vietqr-heading" class="section-title">Chuyển khoản VietQR kích hoạt {{ $pendingVietQrOrder->plan?->name ?: 'VIP' }}</h2>
                        <p class="field-hint mt-1">Chuyển đúng số tiền và nội dung bên dưới. Lệnh chưa thanh toán sẽ tự hủy sau 24 giờ.</p>
                    </div>
                    <div class="growth-vietqr-badges">
                        @if($pendingVietQrExpiresAt)
                            <span class="growth-streak-pill num-tabular">
                                <x-ui-icon name="clock" />
                                <time datetime="{{ $pendingVietQrExpiresAt->toIso8601String() }}" data-countdown-end="{{ $pendingVietQrExpiresAt->toIso8601String() }}">
                                    {{ $pendingVietQrExpiresAt->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m') }}
                                </time>
                            </span>
                        @endif
                        <x-status-badge type="vip" :status="$pendingVietQrOrder->status" />
                    </div>
                </div>
                <div class="growth-vietqr-layout">
                    @if(! empty($pendingVietQrDetails['qr_url']))
                        <div class="growth-vietqr-image-wrap">
                            <img src="{{ $pendingVietQrDetails['qr_url'] }}" alt="Mã VietQR chuyển khoản thanh toán gói VIP {{ $pendingVietQrDetails['transfer_code'] }}" width="220" height="220" loading="eager">
                        </div>
                    @endif
                    <dl class="growth-vietqr-details">
                        <div class="growth-vietqr-row">
                            <dt>Ngân hàng</dt>
                            <dd>{{ $pendingVietQrDetails['bank_label'] }}</dd>
                        </div>
                        <div class="growth-vietqr-row">
                            <dt>Số tài khoản</dt>
                            <dd class="growth-vietqr-copy">
                                <strong class="num-tabular">{{ $pendingVietQrDetails['account_number'] }}</strong>
                                <button type="button" class="btn btn-secondary btn-sm"
                                    data-copy-text="{{ $pendingVietQrDetails['account_number'] }}"
                                    data-copy-toast="Đã sao chép số tài khoản nhận thanh toán VIP.">
                                    <x-ui-icon name="copy" /> <span data-copy-label>Chép</span>
                                </button>
                            </dd>
                        </div>
                        <div class="growth-vietqr-row">
                            <dt>Chủ tài khoản</dt>
                            <dd><strong>{{ $pendingVietQrDetails['account_name'] }}</strong></dd>
                        </div>
                        <div class="growth-vietqr-row">
                            <dt>Số tiền chính xác</dt>
                            <dd class="growth-vietqr-copy">
                                <strong class="num-tabular growth-amount-accent">{{ $money((int) $pendingVietQrDetails['amount_vnd']) }}</strong>
                                <button type="button" class="btn btn-secondary btn-sm"
                                    data-copy-text="{{ (int) $pendingVietQrDetails['amount_vnd'] }}"
                                    data-copy-toast="Đã sao chép số tiền thanh toán.">
                                    <x-ui-icon name="copy" /> <span data-copy-label>Chép</span>
                                </button>
                            </dd>
                        </div>
                        <div class="growth-vietqr-row">
                            <dt>Nội dung chuyển khoản</dt>
                            <dd class="growth-vietqr-copy">
                                <strong class="num-tabular">{{ $pendingVietQrDetails['transfer_code'] }}</strong>
                                <button type="button" class="btn btn-primary btn-sm"
                                    data-copy-text="{{ $pendingVietQrDetails['transfer_code'] }}"
                                    data-copy-toast="Đã sao chép nội dung chuyển khoản {{ $pendingVietQrDetails['transfer_code'] }}.">
                                    <x-ui-icon name="copy" /> <span data-copy-label>Chép mã</span>
                                </button>
                            </dd>
                        </div>
                    </dl>
                </div>
                <div class="growth-vietqr-cancel">
                    <p class="field-hint">Tạo nhầm đơn hoặc muốn đổi gói khác? Chỉ hủy nếu bạn <strong>chưa chuyển khoản</strong>.</p>
                    <details class="growth-cancel-confirm">
                        <summary class="btn btn-secondary btn-sm">Hủy lệnh VietQR</summary>
                        <div class="stone-alert mt-2" data-tone="warning" role="alert">
                            <div>
                                <p><strong>Chỉ hủy khi bạn chưa chuyển khoản.</strong> Nếu đã chuyển đúng số tiền và nội dung, vui lòng không hủy, hãy chờ quản trị viên xác nhận. Lệnh đã hủy sẽ không thể duyệt tự động.</p>
                                <form method="POST" action="{{ route('vip.cancel-vietqr', $pendingVietQrOrder) }}" class="mt-2">
                                    @csrf
                                    <button type="submit" class="btn btn-secondary btn-sm">Xác nhận hủy lệnh VietQR</button>
                                </form>
                            </div>
                        </div>
                    </details>
                </div>
            </section>
        @endif

        {{-- Pricing Grid: Structured equal-baseline columns, 1 CTA per card, badge only on is_popular --}}
        <section aria-labelledby="vip-plans-heading" class="space-y-4">
            <h2 id="vip-plans-heading" class="section-title">Các gói hiện có</h2>

            @if($plans->isEmpty())
                <div class="sp-empty-card">
                    <div class="growth-empty">
                        <img class="growth-empty-art"
                            src="{{ \App\Support\PublicAsset::url('brand/empty-state.webp') }}"
                            srcset="{{ \App\Support\PublicAsset::url('brand/empty-state-sm.webp') }} 160w, {{ \App\Support\PublicAsset::url('brand/empty-state.webp') }} 320w"
                            sizes="72px" width="320" height="320" alt="" loading="lazy" decoding="async">
                        <div class="empty-copy">
                            <h3>Chưa có gói VIP đang mở</h3>
                            <p>Quay lại sau hoặc tiếp tục sử dụng công cụ đổi link miễn phí.</p>
                        </div>
                    </div>
                </div>
            @else
                <div class="growth-pricing-grid">
                    @foreach($plans as $plan)
                        @php
                            $durationDays = (int) $plan->duration_days;
                            $monthlyEffective = $plan->effectiveMonthlyPriceVnd();
                            $hasOriginal = $plan->original_price_vnd !== null && (int) $plan->original_price_vnd > (int) $plan->price_vnd;
                            $discountPct = $hasOriginal ? (int) round((1 - ((int) $plan->price_vnd / (int) $plan->original_price_vnd)) * 100) : 0;
                            $isCurrentPlan = $activeSubscription !== null && (int) $activeSubscription->vip_plan_id === (int) $plan->id;
                        @endphp
                        <article class="growth-plan-card {{ $plan->is_popular ? 'is-popular' : '' }} {{ $isCurrentPlan ? 'is-current-plan' : '' }}">
                            <div class="growth-plan-head">
                                <div>
                                    <h3>{{ $plan->name }}</h3>
                                    @if($plan->tagline)
                                        <p class="field-hint mt-1">{{ $plan->tagline }}</p>
                                    @endif
                                </div>
                                @if($isCurrentPlan)
                                    <span class="growth-plan-badge">{{ $plan->badge_text ?: 'Gói hiện tại' }}</span>
                                @elseif($plan->is_popular)
                                    <span class="growth-plan-badge">{{ $plan->badge_text ?: 'Phổ biến' }}</span>
                                @endif
                            </div>

                            <div class="growth-plan-price-block">
                                <div class="growth-plan-price-row">
                                    <strong class="growth-plan-price num-tabular">{{ $money((int) $plan->price_vnd) }}</strong>
                                    <span class="field-hint">/ {{ $durationDays }} ngày</span>
                                </div>
                                @if($hasOriginal || $durationDays > 30)
                                    <div class="growth-plan-subprice">
                                        @if($hasOriginal)
                                            <s class="num-tabular">{{ $money((int) $plan->original_price_vnd) }}</s>
                                            <span class="growth-discount-tag num-tabular">-{{ $discountPct }}%</span>
                                        @endif
                                        @if($durationDays > 30)
                                            <span class="field-hint num-tabular">~{{ $money($monthlyEffective) }}/tháng</span>
                                        @endif
                                    </div>
                                @endif
                            </div>

                            <ul class="growth-plan-perks">
                                <li>
                                    <x-ui-icon name="check" />
                                    <span>Cộng thêm <strong class="num-tabular">+{{ (int) $plan->cashback_boost_percent }}%</strong> thưởng trên khoản hoàn tiền đối soát của đơn đặt trong kỳ VIP</span>
                                </li>
                                <li>
                                    <x-ui-icon name="check" />
                                    <span>Hạn mức thưởng thêm tối đa <strong class="num-tabular">{{ $money((int) $plan->monthly_boost_cap_vnd) }}/tháng</strong></span>
                                </li>
                                @if($plan->first_withdrawal_min_vnd !== null && (int) $plan->first_withdrawal_min_vnd > 0 && (int) $plan->first_withdrawal_min_vnd < (int) $appSetting->first_withdrawal_min_vnd)
                                    <li>
                                        <x-ui-icon name="check" />
                                        <span>Giảm mốc rút lần đầu xuống <strong class="num-tabular">{{ $money((int) $plan->first_withdrawal_min_vnd) }}</strong></span>
                                    </li>
                                @endif
                                @if($plan->zero_withdrawal_fee && $baseWithdrawalFeeVnd > 0)
                                    <li>
                                        <x-ui-icon name="check" />
                                        <span>Miễn phí rút tiền về ngân hàng (0đ)</span>
                                    </li>
                                @endif
                                @if($plan->priority_withdrawal)
                                    <li>
                                        <x-ui-icon name="check" />
                                        <span>Gắn nhãn ưu tiên trên danh sách duyệt lệnh rút</span>
                                    </li>
                                @endif
                                @foreach((array) ($plan->perks_json ?? []) as $extraPerk)
                                    @php
                                        $perkText = is_array($extraPerk) ? (string) ($extraPerk['perk'] ?? '') : (string) $extraPerk;
                                    @endphp
                                    @if(trim($perkText) !== '')
                                        <li>
                                            <x-ui-icon name="check" />
                                            <span>{{ $perkText }}</span>
                                        </li>
                                    @endif
                                @endforeach
                            </ul>

                            <div class="growth-plan-cta">
                                @auth
                                    @if($canCheckout)
                                        <button type="button"
                                            class="btn {{ $plan->is_popular ? 'btn-primary' : 'btn-secondary' }} w-full"
                                            data-vip-checkout-open
                                            data-plan-id="{{ $plan->id }}"
                                            data-plan-name="{{ $plan->name }}"
                                            data-plan-price="{{ (int) $plan->price_vnd }}"
                                            data-plan-days="{{ $durationDays }}"
                                            data-plan-boost="{{ (int) $plan->cashback_boost_percent }}"
                                            data-plan-cap="{{ (int) $plan->monthly_boost_cap_vnd }}">
                                            {{ $isCurrentPlan ? 'Gia hạn ' . $plan->name : ($activeSubscription !== null ? 'Đổi sang ' . $plan->name : 'Chọn ' . $plan->name) }}
                                        </button>
                                    @else
                                        <button type="button" class="btn btn-secondary w-full" disabled>Tạm đóng thanh toán</button>
                                    @endif
                                @else
                                    <a class="btn {{ $plan->is_popular ? 'btn-primary' : 'btn-secondary' }} w-full" href="{{ route('login') }}">
                                        Đăng nhập để chọn {{ $plan->name }}
                                    </a>
                                @endauth
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- Transparent Worked VND Table --}}
        @if($plans->isNotEmpty())
            <section class="sp-panel-card growth-example-card" aria-labelledby="vip-math-heading">
                <div>
                    <h2 id="vip-math-heading" class="section-title">Minh họa khoản thưởng thêm thực tế mỗi tháng</h2>
                    <p class="field-hint mt-1">
                        Thưởng VIP được tính theo tỷ lệ phần trăm của gói trên tổng giá trị đối soát hàng tháng (giới hạn trong hạn mức tối đa của từng gói). Cân nhắc mức mua sắm thường xuyên của bạn trước khi đăng ký.
                    </p>
                </div>
                <div class="growth-compare-table-wrap" role="region" tabindex="0" aria-label="Bảng so sánh quyền lợi gói VIP">
                    <table class="growth-compare-table">
                        <caption class="sr-only">Bảng minh họa mức thưởng cộng thêm theo VNĐ của các gói VIP</caption>
                        <thead>
                            <tr>
                                <th scope="col">Giá trị đối soát / tháng</th>
                                @foreach($plans as $plan)
                                    <th scope="col" class="text-right">{{ $plan->name }} (+{{ (int) $plan->cashback_boost_percent }}%)</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach([100_000, 300_000, 1_000_000] as $sampleBaseVnd)
                                <tr>
                                    <td class="num-tabular font-medium">{{ $money($sampleBaseVnd) }}</td>
                                    @foreach($plans as $plan)
                                        @php
                                            $sampleBonus = min(
                                                (int) $plan->monthly_boost_cap_vnd,
                                                (int) floor(($sampleBaseVnd * (int) $plan->cashback_boost_percent) / 100),
                                            );
                                        @endphp
                                        <td class="num-tabular text-right order-positive">+{{ $money($sampleBonus) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        {{-- Calm Transparent FAQ --}}
        <section class="sp-panel-card growth-example-card" aria-labelledby="vip-faq-heading">
            <h2 id="vip-faq-heading" class="section-title">Câu hỏi thường gặp về gói VIP</h2>
            <div class="sp-faq-list">
                <details class="faq-item">
                    <summary>Có cần mua gói VIP mới rút được tiền hoàn không? <x-ui-icon name="chevron" class="faq-chevron" /></summary>
                    <p>Không. Tài khoản miễn phí vẫn sử dụng đầy đủ tính năng đổi link, theo dõi đơn và rút tiền về ngân hàng với phí rút {{ $baseWithdrawalFeeVnd === 0 ? '0đ' : $money($baseWithdrawalFeeVnd) }}.</p>
                </details>
                <details class="faq-item">
                    <summary>Đơn đặt trong thời gian VIP nhưng mở khóa sau khi hết hạn có được tính thưởng không? <x-ui-icon name="chevron" class="faq-chevron" /></summary>
                    <p>Có. Hệ thống kiểm tra trạng thái gói VIP theo thời điểm bạn đặt đơn hàng trên sàn đối tác, nên đơn đặt lúc gói đang hoạt động vẫn được cộng thưởng khi sàn hoàn tất đối soát.</p>
                </details>
                @if($vietQrActive)
                    <details class="faq-item">
                        <summary>Nếu tạo nhầm lệnh chuyển khoản VietQR thì xử lý thế nào? <x-ui-icon name="chevron" class="faq-chevron" /></summary>
                        <p>Bạn có thể bấm nút Hủy lệnh VietQR trong khung hướng dẫn thanh toán phía trên và xác nhận lại. Chỉ hủy khi chưa chuyển khoản. Các lệnh chưa thanh toán cũng tự động hết hạn sau 24 giờ.</p>
                    </details>
                @endif
            </div>
        </section>

        {{-- Subscription History (Authenticated) --}}
        @auth
            @if($recentOrders->isNotEmpty())
                <section class="sp-panel-card growth-history-panel" aria-labelledby="vip-history-heading">
                    <h2 id="vip-history-heading" class="section-title">Lịch sử gói VIP của bạn</h2>
                    <div class="growth-list">
                        @foreach($recentOrders as $order)
                            <article class="growth-list-row">
                                <div class="growth-list-main">
                                    <strong>{{ $order->plan?->name ?: 'Gói VIP #' . $order->vip_plan_id }}</strong>
                                    <p class="field-hint">
                                        {{ $order->paymentMethodLabel() }}
                                        @if($order->transfer_code)
                                            · Mã CK: <span class="num-tabular">{{ $order->transfer_code }}</span>
                                        @endif
                                        @if($order->promoCode)
                                            · Mã KM: {{ $order->promoCode->code }}
                                        @endif
                                    </p>
                                    <p class="field-hint">
                                        Tạo lúc <span class="num-tabular">{{ $order->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</span>
                                        @if($order->starts_at && $order->ends_at)
                                            · Hiệu lực <span class="num-tabular">{{ $order->starts_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</span> đến <span class="num-tabular">{{ $order->ends_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</span>
                                        @endif
                                    </p>
                                </div>
                                <div class="growth-list-meta growth-list-meta--end">
                                    <strong class="num-tabular">{{ $money((int) $order->paid_amount_vnd) }}</strong>
                                    <x-status-badge type="vip" :status="$order->status" />
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>
            @endif

            {{-- Native Checkout Dialog --}}
            @if($canCheckout)
                <dialog id="vip-checkout-dialog"
                    class="order-detail-panel growth-dialog"
                    aria-labelledby="vip-checkout-title"
                    data-quote-url="{{ route('vip.quote') }}"
                    data-wallet-action="{{ route('vip.purchase-wallet') }}"
                    data-vietqr-action="{{ route('vip.create-vietqr') }}"
                    data-available-balance="{{ $availableBalance }}"
                    data-wallet-discount-percent="{{ $walletDiscountPercent }}"
                    data-wallet-enabled="{{ $walletConversionEnabled ? '1' : '0' }}"
                    data-vietqr-enabled="{{ $vietQrActive ? '1' : '0' }}">
                    <header class="order-panel-head">
                        <h2 id="vip-checkout-title">Thanh toán gói VIP</h2>
                        <button type="button" class="btn btn-ghost btn-icon" data-vip-checkout-close aria-label="Đóng cửa sổ thanh toán">
                            <x-ui-icon name="close" />
                        </button>
                    </header>
                    <div class="growth-dialog-body">
                        <div class="growth-checkout-plan-summary">
                            <div>
                                <strong data-vip-plan-name>Gói VIP</strong>
                                <p class="field-hint" data-vip-plan-meta></p>
                            </div>
                            <strong class="num-tabular" data-vip-plan-base-price>0đ</strong>
                        </div>

                        <fieldset class="growth-method-group">
                            <legend class="text-sm font-semibold">Phương thức thanh toán</legend>
                            <div class="growth-method-options">
                                @if($walletConversionEnabled)
                                    <label class="growth-method-option" data-vip-method-card="wallet">
                                        <input type="radio" name="vip_payment_method" value="wallet" data-vip-method-radio checked>
                                        <span>
                                            <strong>Đổi từ Số dư Ví @if($walletDiscountPercent > 0)(Giảm {{ $walletDiscountPercent }}%)@endif</strong>
                                            <small class="field-hint num-tabular">Kích hoạt ngay · Số dư khả dụng: {{ $money($availableBalance) }}</small>
                                        </span>
                                    </label>
                                @endif
                                @if($vietQrActive)
                                    <label class="growth-method-option" data-vip-method-card="vietqr">
                                        <input type="radio" name="vip_payment_method" value="vietqr" data-vip-method-radio @if(! $walletConversionEnabled) checked @endif>
                                        <span>
                                            <strong>Chuyển khoản VietQR (0% phí)</strong>
                                            <small class="field-hint">Tạo mã QR ngân hàng, quản trị viên xác nhận kích hoạt</small>
                                        </span>
                                    </label>
                                @endif
                            </div>
                        </fieldset>

                        @if($promoCodesEnabled)
                            <div class="form-field">
                                <label for="vip-checkout-promo">Mã giảm giá VIP (không bắt buộc)</label>
                                <div class="growth-copy-row">
                                    <input id="vip-checkout-promo" type="text" maxlength="64" autocomplete="off" autocapitalize="characters" spellcheck="false"
                                        placeholder="Nhập mã giảm giá VIP" class="field-input" data-vip-promo-input>
                                    <button type="button" class="btn btn-secondary" data-vip-apply-promo>Áp dụng</button>
                                </div>
                            </div>
                        @endif

                        <p class="stone-alert" data-tone="danger" role="alert" data-vip-quote-error hidden></p>

                        <dl class="growth-quote-box" aria-live="polite">
                            <div class="growth-quote-row">
                                <dt>Giá niêm yết</dt>
                                <dd class="num-tabular" data-vip-quote-price>0đ</dd>
                            </div>
                            <div class="growth-quote-row" data-vip-quote-wallet-row hidden>
                                <dt>Ưu đãi đổi từ ví</dt>
                                <dd class="num-tabular order-positive" data-vip-quote-wallet-discount>-0đ</dd>
                            </div>
                            <div class="growth-quote-row" data-vip-quote-promo-row hidden>
                                <dt>Mã giảm giá VIP</dt>
                                <dd class="num-tabular order-positive" data-vip-quote-promo-discount>-0đ</dd>
                            </div>
                            <div class="growth-quote-row growth-quote-row--total">
                                <dt>Tổng thanh toán</dt>
                                <dd class="num-tabular" data-vip-quote-total>0đ</dd>
                            </div>
                        </dl>

                        <form id="vip-checkout-form" method="POST" action="{{ $walletConversionEnabled ? route('vip.purchase-wallet') : route('vip.create-vietqr') }}">
                            @csrf
                            <input type="hidden" name="vip_plan_id" value="" data-vip-field="plan_id">
                            <input type="hidden" name="promo_code" value="" data-vip-field="promo_code">
                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}" data-vip-field="idempotency_key">
                            <div class="growth-dialog-actions">
                                <button type="button" class="btn btn-secondary" data-vip-checkout-close>Đóng</button>
                                <button type="submit" class="btn btn-primary" data-vip-submit-btn>Xác nhận</button>
                            </div>
                        </form>
                    </div>
                </dialog>
            @endif
        @endauth
    </div>
@endsection
