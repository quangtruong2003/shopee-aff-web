@extends('layouts.app')

@section('title', 'Giới thiệu bạn bè | ' . ($appSetting->brand_name ?: config('app.name')))
@section('description', 'Mời bạn bè mua sắm Shopee hoàn tiền để nhận thưởng kích hoạt và hoa hồng cộng tác viên minh bạch vào ví.')

@section('content')
    @php
        $money = static fn (int $amount): string => number_format($amount, 0, ',', '.') . 'đ';
        $isEnabled = (bool) ($stats['enabled'] ?? false);
        $currentTier = $stats['current_tier'] ?? ['key' => 'bronze', 'label' => 'Đồng', 'order_rate' => 5, 'vip_rate' => 10];
        $nextTier = $stats['next_tier'] ?? null;
        $tiers = $stats['tiers'] ?? [];
        $pendingTotalVnd = (int) ($stats['pending_vnd'] ?? 0) + (int) ($stats['holding_vnd'] ?? 0);
        $availableVnd = (int) ($stats['available_vnd'] ?? 0);
        $shortLink = (string) ($stats['short_link'] ?? url('/r/' . $user->referral_code));
        $referralCode = (string) ($stats['referral_code'] ?? $user->referral_code);
        $telegramDeepLink = $stats['telegram_deep_link'] ?? null;
        $brandName = $appSetting->brand_name ?: config('app.name', 'Hoàn Tiền Shopee');
        $shareText = "Mua Shopee nhận hoàn tiền tự động cùng {$brandName}. Dùng link giới thiệu của mình để nhận ưu đãi chào mừng:";
    @endphp

    <div class="account-screen sp-account-page growth-page" data-growth-page="referrals">
        <header class="order-page-heading">
            <div>
                <h1 class="page-title">Giới thiệu bạn bè</h1>
                <p class="page-description mt-2">
                    Chia sẻ link giới thiệu để nhận hoa hồng cộng tác viên trên đơn Shopee đủ điều kiện
                    @if(! empty($stats['activation_bonus_enabled']) && (int) ($stats['referrer_fixed_bonus_vnd'] ?? 0) > 0)
                        và thưởng kích hoạt <strong class="num-tabular">+{{ $money((int) $stats['referrer_fixed_bonus_vnd']) }}</strong> khi bạn mới hoàn tất đơn hợp lệ.
                    @else
                        và theo dõi minh bạch trong sổ cái ví.
                    @endif
                </p>
            </div>
            <div class="inline-actions">
                <a class="btn btn-secondary" href="{{ route('wallet.index') }}"><x-ui-icon name="wallet" /> Ví tiền</a>
                @if($vipWalletConversionEnabled)
                    <a class="btn btn-primary" href="{{ route('vip.index') }}"><x-ui-icon name="crown" /> Nâng cấp VIP</a>
                @endif
            </div>
        </header>

        @if(! $isEnabled)
            <section class="sp-empty-card" aria-label="Trạng thái chương trình giới thiệu">
                <div class="account-empty">
                    <x-ui-icon name="users" class="empty-icon" />
                    <div class="empty-copy">
                        <h3>Chương trình giới thiệu hiện đang tạm dừng</h3>
                        <p>Hệ thống đang bảo trì hoặc tạm đóng ghi nhận lượt giới thiệu mới. Các khoản hoa hồng đã ghi nhận trước đó vẫn được bảo toàn trong ví của bạn.</p>
                        <div class="inline-actions">
                            <a class="btn btn-primary" href="{{ route('converter.index') }}">Đổi link hoàn tiền</a>
                            <a class="btn btn-secondary" href="{{ route('wallet.index') }}">Xem ví tiền</a>
                        </div>
                    </div>
                </div>
            </section>
        @else
            @if(! empty($stats['is_frozen']))
                <div class="account-notice" data-tone="danger" role="alert">
                    <x-ui-icon name="shield-alert" />
                    <div>
                        <strong>Tài khoản giới thiệu đang tạm đóng băng.</strong>
                        @if(! empty($stats['frozen_reason']))
                            <p class="mt-1">Lý do: {{ $stats['frozen_reason'] }}</p>
                        @else
                            <p class="mt-1">Vui lòng liên hệ bộ phận hỗ trợ để kiểm tra lại trạng thái cộng tác viên.</p>
                        @endif
                    </div>
                </div>
            @endif

            {{-- Hero Share Card + Client QR --}}
            <section class="finance-balance growth-ref-hero" aria-labelledby="ref-share-heading">
                <div class="growth-ref-main">
                    <div class="growth-ref-head">
                        <div>
                            <p class="field-hint">Hạng cộng tác viên hiện tại</p>
                            <h2 id="ref-share-heading" class="section-title mt-1 flex flex-wrap items-center gap-2">
                                <span>Chia sẻ mã giới thiệu</span>
                                <span class="growth-tier-pill" data-tier="{{ $currentTier['key'] }}">
                                    <x-ui-icon name="trophy" /> Hạng {{ $currentTier['label'] }}
                                </span>
                            </h2>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm growth-code-pill"
                            data-copy-text="{{ $referralCode }}"
                            data-copy-toast="Đã sao chép mã giới thiệu {{ $referralCode }}.">
                            <span>Mã: <strong class="num-tabular">{{ $referralCode }}</strong></span>
                            <x-ui-icon name="copy" />
                            <span data-copy-label class="sr-only">Sao chép mã</span>
                        </button>
                    </div>

                    <div class="form-field">
                        <label for="ref-short-link">Link giới thiệu cá nhân</label>
                        <div class="growth-copy-row">
                            <input id="ref-short-link" type="text" readonly class="field-input num-tabular" value="{{ $shortLink }}" aria-label="Link giới thiệu cá nhân">
                            <button type="button" class="btn btn-primary" data-copy-target="#ref-short-link" data-copy-toast="Đã sao chép link giới thiệu.">
                                <x-ui-icon name="copy" />
                                <span data-copy-label>Sao chép link</span>
                            </button>
                        </div>
                        <p class="field-hint">
                            @if(! empty($stats['activation_bonus_enabled']) && (int) ($stats['referee_welcome_bonus_vnd'] ?? 0) > 0)
                                Bạn bè đăng ký qua link này sẽ nhận thưởng chào mừng <strong class="num-tabular">{{ $money((int) $stats['referee_welcome_bonus_vnd']) }}</strong> khi đạt đơn hoàn tiền hợp lệ.
                            @else
                                Lượt giới thiệu được ghi nhận tự động khi bạn bè mở link và đăng ký tài khoản.
                            @endif
                        </p>
                    </div>

                    <div class="growth-share-actions" role="group" aria-label="Kênh chia sẻ nhanh">
                        <button type="button" class="btn btn-secondary btn-sm"
                            data-web-share
                            data-share-title="Hoàn tiền Shopee cùng {{ $brandName }}"
                            data-share-text="{{ $shareText }}"
                            data-share-url="{{ $shortLink }}">
                            <x-ui-icon name="share" /> Chia sẻ nhanh
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm"
                            data-copy-text="{{ $shareText }} {{ $shortLink }}"
                            data-copy-toast="Đã sao chép lời mời kèm link để dán vào Zalo.">
                            <x-ui-icon name="message" /> <span data-copy-label>Chép gửi Zalo</span>
                        </button>
                        <a class="btn btn-secondary btn-sm"
                            href="https://www.facebook.com/sharer/sharer.php?u={{ urlencode($shortLink) }}"
                            target="_blank" rel="noopener noreferrer">
                            <x-ui-icon name="external" /> Facebook
                        </a>
                        <a class="btn btn-secondary btn-sm"
                            href="https://t.me/share/url?url={{ urlencode($shortLink) }}&text={{ urlencode($shareText) }}"
                            target="_blank" rel="noopener noreferrer">
                            <x-ui-icon name="send" /> Telegram
                        </a>
                        @if($telegramDeepLink)
                            <button type="button" class="btn btn-secondary btn-sm"
                                data-copy-text="{{ $telegramDeepLink }}"
                                data-copy-toast="Đã sao chép link mời qua Telegram Bot.">
                                <x-ui-icon name="copy" /> <span data-copy-label>Link Bot Telegram</span>
                            </button>
                        @endif
                        @if($appSetting->isShareCardsEnabled())
                            <button type="button" class="btn btn-primary btn-sm"
                                data-share-card-trigger
                                data-share-kind="referral"
                                data-share-badge="Mời bạn cùng hoàn tiền"
                                data-share-title="Mua Shopee hoàn tiền tự động mỗi đơn"
                                data-share-highlight="{{ ! empty($stats['activation_bonus_enabled']) && (int) ($stats['referee_welcome_bonus_vnd'] ?? 0) > 0 ? 'Tặng ' . $money((int) $stats['referee_welcome_bonus_vnd']) . ' cho bạn mới' : 'Mã mời: ' . $referralCode }}"
                                data-share-subtitle="Quét mã QR hoặc nhập mã {{ $referralCode }} khi đăng ký tại {{ $brandName }}"
                                data-share-url="{{ $shortLink }}">
                                <x-ui-icon name="sparkles" /> Tạo thẻ chia sẻ
                            </button>
                        @endif
                    </div>
                </div>

                <aside class="growth-qr-box" aria-label="Mã QR giới thiệu">
                    <div class="growth-qr-frame"
                        data-qr-value="{{ $shortLink }}"
                        data-qr-size="168"
                        data-qr-label="Mã QR link giới thiệu {{ $referralCode }}"
                        role="img"
                        aria-label="Mã QR link giới thiệu {{ $referralCode }}">
                        <span class="field-hint">Đang tạo QR…</span>
                    </div>
                    <p class="field-hint text-center">Quét để mở link <strong class="num-tabular">{{ $referralCode }}</strong></p>
                    <button type="button" class="btn btn-secondary btn-sm w-full"
                        data-qr-download
                        data-qr-source="{{ $shortLink }}"
                        data-qr-filename="ma-gioi-thieu-{{ strtolower($referralCode) }}.png">
                        <x-ui-icon name="download" /> Tải QR PNG
                    </button>
                </aside>
            </section>

            {{-- 5 FinTech Ledger KPI Cards + Dual CTA --}}
            <section class="sp-panel-card growth-kpi-panel" aria-labelledby="ref-kpi-heading">
                <div class="sp-panel-head">
                    <h2 id="ref-kpi-heading" class="section-title">Hiệu suất &amp; Sổ cái hoa hồng</h2>
                    <span class="field-hint">Tạm giữ đối soát: <strong class="num-tabular">{{ (int) ($stats['hold_days'] ?? 7) }} ngày</strong></span>
                </div>
                <dl class="growth-kpi-grid">
                    <div class="growth-kpi-card">
                        <dt>Lượt click</dt>
                        <dd class="num-tabular">{{ number_format((int) ($stats['clicks_count'] ?? 0), 0, ',', '.') }}</dd>
                        <p class="field-hint">Lượt mở link hợp lệ</p>
                    </div>
                    <div class="growth-kpi-card">
                        <dt>Đã đăng ký</dt>
                        <dd class="num-tabular">{{ number_format((int) ($stats['signups_count'] ?? 0), 0, ',', '.') }}</dd>
                        <p class="field-hint">Bạn bè đã tạo tài khoản</p>
                    </div>
                    <div class="growth-kpi-card">
                        <dt>Đủ điều kiện</dt>
                        <dd class="num-tabular">{{ number_format((int) ($stats['qualified_count'] ?? 0), 0, ',', '.') }}</dd>
                        <p class="field-hint">Đã hoàn tất đơn đối soát</p>
                    </div>
                    <div class="growth-kpi-card">
                        <dt>Chờ duyệt &amp; Tạm giữ</dt>
                        <dd class="num-tabular">{{ $money($pendingTotalVnd) }}</dd>
                        <p class="field-hint">Chờ: {{ $money((int) ($stats['pending_vnd'] ?? 0)) }} · Giữ: {{ $money((int) ($stats['holding_vnd'] ?? 0)) }}</p>
                    </div>
                    <div class="growth-kpi-card growth-kpi-card--highlight">
                        <dt>Hoa hồng khả dụng</dt>
                        <dd class="num-tabular order-positive">{{ $money($availableVnd) }}</dd>
                        <p class="field-hint">Đã cộng vào ví khả dụng</p>
                    </div>
                </dl>
                <div class="growth-dual-cta">
                    <a class="btn btn-primary" href="{{ route('wallet.form') }}">
                        <x-ui-icon name="bank" /> Rút về ngân hàng
                    </a>
                    @if($vipWalletConversionEnabled)
                        <a class="btn btn-secondary" href="{{ route('vip.index') }}">
                            <x-ui-icon name="crown" /> Đổi sang gói VIP tiết kiệm
                            @if($appSetting->effectiveVipWalletDiscountPercent() > 0)
                                (-{{ $appSetting->effectiveVipWalletDiscountPercent() }}%)
                            @endif
                        </a>
                    @endif
                </div>
            </section>

            {{-- 4-Tier Partner Ladder --}}
            <section class="sp-panel-card growth-tier-card" aria-labelledby="ref-tiers-heading">
                <div class="sp-panel-head">
                    <div>
                        <h2 id="ref-tiers-heading" class="section-title">Lộ trình 4 hạng Cộng tác viên</h2>
                        <p class="field-hint mt-1">
                            Hạng hiện tại: <strong>{{ $currentTier['label'] }}</strong> —
                            Thưởng đối tác đơn hàng <strong class="num-tabular">{{ (int) $currentTier['order_rate'] }}%</strong>
                            @if((int) $currentTier['vip_rate'] > 0)
                                · Thưởng giới thiệu VIP VietQR <strong class="num-tabular">{{ (int) $currentTier['vip_rate'] }}%</strong>
                            @endif
                        </p>
                    </div>
                </div>

                @if($nextTier)
                    <div class="growth-tier-progress">
                        <div class="finance-threshold-head">
                            <span class="text-sm font-semibold">Tiến độ lên hạng {{ $nextTier['label'] }}</span>
                            <span class="field-hint num-tabular">{{ (int) $nextTier['progress_percent'] }}%</span>
                        </div>
                        <progress class="sp-progress" max="100" value="{{ (int) $nextTier['progress_percent'] }}" aria-label="Tiến độ nâng hạng {{ $nextTier['label'] }}"></progress>
                        <p class="field-hint">
                            @if((int) $nextTier['remaining_referees'] > 0)
                                Cần thêm <strong class="num-tabular">{{ (int) $nextTier['remaining_referees'] }}</strong> bạn bè đủ điều kiện
                            @else
                                Đã đạt đủ số lượng bạn bè đủ điều kiện
                            @endif
                            @if((int) $nextTier['remaining_comm_vnd'] > 0)
                                · Cần thêm doanh số đối soát đủ điều kiện từ bạn bè để thăng hạng {{ $nextTier['label'] }}.
                            @else
                                · Sẵn sàng cập nhật lên hạng {{ $nextTier['label'] }}.
                            @endif
                        </p>
                    </div>
                @else
                    <div class="account-notice" data-tone="success" role="status">
                        <x-ui-icon name="trophy" />
                        <span>Chúc mừng! Bạn đang ở hạng cao nhất <strong>{{ $currentTier['label'] }}</strong> với mức thưởng đối tác tối đa.</span>
                    </div>
                @endif

                <ol class="growth-tier-ladder" aria-label="Danh sách 4 hạng cộng tác viên">
                    @foreach($tiers as $tier)
                        <li class="growth-tier-step {{ ! empty($tier['is_current']) ? 'is-current' : '' }}" data-tier="{{ $tier['key'] }}">
                            <div class="growth-tier-step-head">
                                <strong>{{ $tier['label'] }}</strong>
                                @if(! empty($tier['is_current']))
                                    <span class="record-status" data-tone="success"><span class="record-status-dot" aria-hidden="true"></span><span>Hiện tại</span></span>
                                @endif
                            </div>
                            <p class="growth-tier-rate num-tabular">+{{ (int) $tier['order_rate'] }}% thưởng CTV đơn</p>
                            <p class="field-hint num-tabular">VIP VietQR: +{{ (int) $tier['vip_rate'] }}%</p>
                            <p class="field-hint num-tabular">Mốc: ≥ {{ number_format((int) $tier['min_referees'], 0, ',', '.') }} bạn đủ điều kiện</p>
                        </li>
                    @endforeach
                </ol>
            </section>

            {{-- Post-signup Manual Referral Code Bind (Eligible only) --}}
            @if($canBindPostSignup)
                <section class="sp-panel-card growth-bind-card" aria-labelledby="ref-bind-heading">
                    <div>
                        <h2 id="ref-bind-heading" class="section-title">Nhập mã giới thiệu từ bạn bè</h2>
                        <p class="field-hint mt-1">
                            Bạn có thể gắn mã giới thiệu trong vòng <strong class="num-tabular">{{ (int) ($stats['post_signup_bind_hours'] ?? 24) }} giờ</strong> sau khi tạo tài khoản và trước khi phát sinh đơn hàng đầu tiên.
                        </p>
                    </div>
                    <form method="POST" action="{{ route('referrals.bind') }}" class="growth-inline-form">
                        @csrf
                        <div class="form-field">
                            <label for="post_signup_referral_code">Mã giới thiệu</label>
                            <input id="post_signup_referral_code" name="referral_code" type="text" required minlength="4" maxlength="16"
                                value="{{ old('referral_code') }}" placeholder="Nhập mã giới thiệu (ví dụ: AB12CD34)"
                                autocapitalize="characters" spellcheck="false" class="field-input"
                                aria-invalid="{{ $errors->has('referral_code') ? 'true' : 'false' }}"
                                aria-describedby="post_signup_referral_code_error">
                            <p id="post_signup_referral_code_error" class="account-form-error" @if(! $errors->has('referral_code')) hidden @endif role="alert">
                                {{ $errors->first('referral_code') }}
                            </p>
                        </div>
                        <button type="submit" class="btn btn-primary">Gắn mã giới thiệu</button>
                    </form>
                </section>
            @elseif($referredByUser)
                <div class="account-notice" data-tone="success">
                    <x-ui-icon name="check" />
                    <span>Tài khoản của bạn đã gắn mã giới thiệu từ thành viên <strong>{{ $referredByUser->name }}</strong>.</span>
                </div>
            @endif

            {{-- Tabbed History: Invited Friends & Commission Ledger --}}
            <section class="sp-panel-card growth-history-panel" aria-labelledby="ref-history-heading">
                <h2 id="ref-history-heading" class="section-title">Lịch sử giới thiệu &amp; Hoa hồng</h2>
                <nav class="stone-tabs" aria-label="Chuyển mục lịch sử giới thiệu">
                    <a href="{{ route('referrals.index', ['tab' => 'referrals']) }}"
                        data-active="{{ $activeTab === 'referrals' ? 'true' : 'false' }}"
                        @if($activeTab === 'referrals') aria-current="page" @endif>
                        Bạn bè đã mời <span class="num-tabular">({{ number_format($referrals->total(), 0, ',', '.') }})</span>
                    </a>
                    <a href="{{ route('referrals.index', ['tab' => 'commissions']) }}"
                        data-active="{{ $activeTab === 'commissions' ? 'true' : 'false' }}"
                        @if($activeTab === 'commissions') aria-current="page" @endif>
                        Sổ cái hoa hồng <span class="num-tabular">({{ number_format($commissions->total(), 0, ',', '.') }})</span>
                    </a>
                </nav>

                @if($activeTab === 'referrals')
                    @if($referrals->isEmpty())
                        <div class="account-empty">
                            <x-ui-icon name="users" class="empty-icon" />
                            <div class="empty-copy">
                                <h3>Chưa có bạn bè đăng ký qua link của bạn</h3>
                                <p>Sao chép link giới thiệu hoặc tạo thẻ chia sẻ QR phía trên để gửi cho bạn bè qua Zalo, Facebook hoặc Telegram.</p>
                            </div>
                        </div>
                    @else
                        <div class="growth-list">
                            @foreach($referrals as $referral)
                                <article class="growth-list-row">
                                    <div class="growth-list-main">
                                        <strong>{{ $referral->referredUser?->name ?: 'Thành viên #' . $referral->referred_user_id }}</strong>
                                        <p class="field-hint">
                                            Tham gia {{ $referral->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}
                                            · Nguồn: {{ strtoupper((string) $referral->source) }}
                                            @if($referral->qualified_at)
                                                · Đạt điều kiện {{ $referral->qualified_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}
                                            @endif
                                        </p>
                                    </div>
                                    <div class="growth-list-meta">
                                        <x-status-badge type="referral" :status="$referral->status" />
                                    </div>
                                </article>
                            @endforeach
                        </div>
                        @if($referrals->hasPages())
                            <div class="mt-4">{{ $referrals->links() }}</div>
                        @endif
                    @endif
                @else
                    @if($commissions->isEmpty())
                        <div class="account-empty">
                            <x-ui-icon name="coins" class="empty-icon" />
                            <div class="empty-copy">
                                <h3>Chưa có bản ghi hoa hồng giới thiệu</h3>
                                <p>Khi bạn bè phát sinh đơn Shopee đủ điều kiện hoặc nâng cấp gói VIP qua VietQR, hoa hồng sẽ hiển thị tại đây.</p>
                            </div>
                        </div>
                    @else
                        <div class="growth-list">
                            @foreach($commissions as $commission)
                                <article class="growth-list-row">
                                    <div class="growth-list-main">
                                        <strong>{{ $commission->sourceTypeLabel() }}</strong>
                                        <p class="field-hint">
                                            Từ: {{ $commission->referredUser?->name ?: 'Thành viên #' . $commission->referred_user_id }}
                                            · Hạng {{ $commission->tierLabel() }}
                                            @if((int) $commission->rate_percent > 0)
                                                ({{ (int) $commission->rate_percent }}%)
                                            @endif
                                        </p>
                                        <p class="field-hint">
                                            Ghi nhận {{ $commission->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}
                                            @if($commission->status === \App\Models\ReferralCommission::STATUS_HOLDING && $commission->hold_until)
                                                · Dự kiến mở khóa {{ $commission->hold_until->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}
                                            @elseif($commission->status === \App\Models\ReferralCommission::STATUS_AVAILABLE && $commission->available_at)
                                                · Đã cộng ví {{ $commission->available_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}
                                            @elseif($commission->status === \App\Models\ReferralCommission::STATUS_REVERSED && $commission->reversal_reason)
                                                · {{ $commission->reversal_reason }}
                                            @endif
                                        </p>
                                    </div>
                                    <div class="growth-list-meta growth-list-meta--end">
                                        <strong class="num-tabular {{ $commission->status === \App\Models\ReferralCommission::STATUS_REVERSED ? 'order-negative' : 'order-positive' }}">
                                            {{ $commission->status === \App\Models\ReferralCommission::STATUS_REVERSED ? '-' : '+' }}{{ $money((int) $commission->commission_vnd) }}
                                        </strong>
                                        <x-status-badge type="commission" :status="$commission->status" />
                                    </div>
                                </article>
                            @endforeach
                        </div>
                        @if($commissions->hasPages())
                            <div class="mt-4">{{ $commissions->links() }}</div>
                        @endif
                    @endif
                @endif
            </section>
        @endif
    </div>
@endsection
