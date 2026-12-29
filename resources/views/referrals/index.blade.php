@extends('layouts.app')

@section('title', 'Mời bạn bè | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))
@section('description', 'Mời bạn bè dùng công cụ đổi link hoàn tiền mua sắm với cơ chế phẳng 1 cấp, minh bạch mốc đối soát và thời gian mở khóa vào ví.')

@section('content')
    @php
        $money = static fn (int $amount): string => number_format($amount, 0, ',', '.') . 'đ';
        $brandName = $appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền');
        $qualifyingMinVnd = (int) ($program['qualifying_comm_min_vnd'] ?? $appSetting->effectiveReferralQualifyingCommMinVnd());
        $holdDays = (int) ($program['hold_days'] ?? $appSetting->effectiveReferralHoldDays());
        $activationBonusEnabled = (bool) ($program['activation_bonus_enabled'] ?? false);
        $referrerBonusVnd = (int) ($program['referrer_fixed_bonus_vnd'] ?? 0);
        $refereeBonusVnd = (int) ($program['referee_welcome_bonus_vnd'] ?? 0);
        $postSignupBindHours = (int) ($program['post_signup_bind_hours'] ?? 24);
        $withdrawalFeeVnd = (int) ($program['withdrawal_fee_vnd'] ?? $appSetting->withdrawal_fee_vnd);
        $feeLabel = $withdrawalFeeVnd === 0 ? '0đ phí' : 'phí ' . $money($withdrawalFeeVnd);
        $rewardDurationDays = (int) ($program['reward_duration_days'] ?? $appSetting->effectiveReferralRewardDurationDays());
        $statsData = is_array($stats ?? null) ? $stats : [];
        $currentTier = $statsData['current_tier'] ?? null;
        $nextTier = $statsData['next_tier'] ?? null;
        $tiers = $statsData['tiers'] ?? [];
        $currentOrderRate = (int) ($currentTier['order_rate'] ?? 0);
        $currentVipRate = (int) ($currentTier['vip_rate'] ?? 0);
    @endphp

    <div class="account-screen sp-account-page growth-page" data-growth-page="referrals">
        <header class="growth-hero">
            <div class="growth-hero-copy">
                <h1 class="page-title">Mời bạn bè</h1>
                <p class="page-description">
                    Chia sẻ link mời để bạn bè mua sắm online nhận hoàn tiền về ngân hàng. Cơ chế phẳng 1 cấp; tỷ lệ hoa hồng theo hạng, điều kiện, thời hạn hưởng thưởng và số tiền thưởng đều hiển thị rõ.
                </p>
                @auth
                    <div class="growth-hero-actions">
                        <a class="btn btn-secondary" href="{{ route('wallet.index') }}"><x-ui-icon name="wallet" /> Ví tiền</a>
                    </div>
                @endauth
            </div>
        </header>

        @guest
            <section class="finance-balance growth-ref-guest" aria-labelledby="ref-guest-heading">
                <div class="growth-ref-guest-copy">
                    <h2 id="ref-guest-heading" class="section-title">Chia sẻ công cụ hoàn tiền mua sắm miễn phí</h2>
                    <p class="page-description mt-1">
                        Đăng nhập để nhận đường dẫn mời cá nhân và mã QR. Không yêu cầu nạp tiền, không phân tầng nhiều cấp.
                    </p>
                </div>
                <div class="inline-actions">
                    <a class="btn btn-primary" href="{{ route('login') }}">Đăng nhập để lấy link mời <x-ui-icon name="arrow" /></a>
                </div>
            </section>
        @else
            @php
                $pendingTotalVnd = (int) ($stats['pending_vnd'] ?? 0) + (int) ($stats['holding_vnd'] ?? 0);
                $availableVnd = (int) ($stats['available_vnd'] ?? 0);
                $shortLink = (string) ($stats['short_link'] ?? url('/r/' . $user->referral_code));
                $referralCode = (string) ($stats['referral_code'] ?? $user->referral_code);
                $shareText = "Đổi link mua sắm online nhận hoàn tiền trực tiếp về ngân hàng tại {$brandName}. Đăng ký qua link mời của mình:";
                $currentTier = $stats['current_tier'] ?? null;
                $nextTier = $stats['next_tier'] ?? null;
                $tiers = $stats['tiers'] ?? [];
                $currentOrderRate = (int) ($currentTier['order_rate'] ?? 0);
                $currentVipRate = (int) ($currentTier['vip_rate'] ?? 0);
            @endphp

            @if(! empty($stats['is_frozen']))
                <div class="stone-alert" data-tone="danger" role="alert">
                    <x-ui-icon name="shield-alert" />
                    <div>
                        <strong>Chức năng thưởng mời bạn đang tạm giữ để kiểm tra.</strong>
                        @if(! empty($stats['frozen_reason']))
                            <p class="mt-1">Lý do: {{ $stats['frozen_reason'] }}</p>
                        @else
                            <p class="mt-1">Tiền hoàn từ các đơn hàng mua sắm bạn tự mua vẫn rút về ngân hàng bình thường. Liên hệ hỗ trợ nếu cần đối soát thêm.</p>
                        @endif
                    </div>
                </div>
            @endif

            {{-- Share Card + Compact Inline SVG QR --}}
            <section class="finance-balance growth-ref-hero" aria-labelledby="ref-share-heading">
                <div class="growth-ref-main">
                    <div class="growth-ref-head">
                        <div>
                            <h2 id="ref-share-heading" class="section-title">Link mời của bạn</h2>
                            <p class="field-hint mt-1">Gửi link hoặc mã mời cho bạn bè trước khi họ tạo tài khoản.</p>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm growth-code-pill"
                            data-copy-text="{{ $referralCode }}"
                            data-copy-toast="Đã sao chép mã mời {{ $referralCode }}.">
                            <span>Mã mời: <strong class="num-tabular">{{ $referralCode }}</strong></span>
                            <x-ui-icon name="copy" />
                            <span data-copy-label class="sr-only">Sao chép mã mời</span>
                        </button>
                    </div>

                    <div class="form-field">
                        <label for="ref-short-link">Đường dẫn mời cá nhân</label>
                        <input id="ref-short-link" type="text" readonly class="field-input growth-share-input num-tabular" value="{{ $shortLink }}" aria-label="Đường dẫn mời cá nhân">
                    </div>

                    <div class="growth-share-actions" role="group" aria-label="Chia sẻ link mời">
                        <button type="button" class="btn btn-primary" data-copy-target="#ref-short-link" data-copy-toast="Đã sao chép link mời.">
                            <x-ui-icon name="copy" />
                            <span data-copy-label>Sao chép link mời</span>
                        </button>
                        <button type="button" class="btn btn-secondary"
                            data-web-share
                            data-share-title="Hoàn tiền mua sắm cùng {{ $brandName }}"
                            data-share-text="{{ $shareText }}"
                            data-share-url="{{ $shortLink }}">
                            <x-ui-icon name="share" /> Chia sẻ
                        </button>
                    </div>
                </div>

                <aside class="growth-qr-box" aria-label="Mã QR link mời">
                    <div class="growth-qr-frame"
                        data-qr-value="{{ $shortLink }}"
                        data-qr-size="148"
                        data-qr-label="Mã QR link mời {{ $referralCode }}"
                        role="img"
                        aria-label="Mã QR link mời {{ $referralCode }}">
                        <span class="field-hint">Đang tạo QR...</span>
                    </div>
                    <p class="field-hint text-center">Quét QR mở link <strong class="num-tabular">{{ $referralCode }}</strong></p>
                    <a class="field-hint text-center growth-qr-fallback" data-qr-fallback href="{{ $shortLink }}">Không hiển thị được mã QR? Mở link mời</a>
                </aside>
            </section>

            {{-- Tier & Reward Rates (Full-width 3-column KPI grid, right-aligned current tier pill) --}}
            <section class="sp-panel-card growth-tier-panel" aria-labelledby="ref-tier-heading">
                <div class="sp-panel-head">
                    <div>
                        <h2 id="ref-tier-heading" class="section-title">Hạng cộng tác viên &amp; tỷ lệ thưởng</h2>
                        <p class="field-hint mt-1">
                            Thưởng mời bạn được hưởng trong <strong class="num-tabular">{{ $rewardDurationDays }} ngày</strong> kể từ khi bạn bè đăng ký qua link.
                            Hoa hồng tính theo hạng của bạn tại thời điểm đơn hàng hoặc gói VIP hoàn tất đối soát.
                        </p>
                    </div>
                    @if($currentTier)
                        <span class="growth-streak-pill">Hạng hiện tại: {{ $currentTier['label'] }}</span>
                    @endif
                </div>

                @if($currentTier)
                    <dl class="growth-kpi-grid growth-kpi-grid--3">
                        <div class="growth-kpi-card">
                            <dt>Hoa hồng đơn mua sắm</dt>
                            <dd class="num-tabular">{{ $currentOrderRate }}%</dd>
                            <p class="field-hint">Trên hoa hồng đối tác ròng của đơn bạn bè</p>
                        </div>
                        <div class="growth-kpi-card">
                            <dt>Hoa hồng VIP tiền mặt</dt>
                            <dd class="num-tabular">{{ $currentVipRate }}%</dd>
                            <p class="field-hint">Trên giá trị gói VIP thanh toán VietQR</p>
                        </div>
                        <div class="growth-kpi-card">
                            <dt>Thời hạn hưởng thưởng</dt>
                            <dd class="num-tabular">{{ $rewardDurationDays }} ngày</dd>
                            <p class="field-hint">Tính từ lúc bạn bè đăng ký</p>
                        </div>
                    </dl>

                    @if($nextTier)
                        <div class="growth-tier-progress">
                            <p class="field-hint">
                                Tiến độ lên hạng <strong>{{ $nextTier['label'] }}</strong>:
                                bạn bè đạt điều kiện <strong class="num-tabular">{{ number_format((int) ($stats['qualified_count'] ?? 0), 0, ',', '.') }}/{{ (int) $nextTier['min_referees'] }}</strong>
                                (còn <span class="num-tabular">{{ (int) $nextTier['remaining_referees'] }}</span>),
                                doanh số hoa hồng ròng <strong class="num-tabular">{{ $money((int) ($stats['referred_net_commission_vnd'] ?? 0)) }}/{{ $money((int) $nextTier['min_comm_vnd']) }}</strong>
                                (còn <span class="num-tabular">{{ $money((int) $nextTier['remaining_comm_vnd']) }}</span>).
                            </p>
                            <progress class="sp-progress" max="100" value="{{ (int) $nextTier['progress_percent'] }}" aria-label="Tiến độ lên hạng {{ $nextTier['label'] }}"></progress>
                        </div>
                    @else
                        <p class="field-hint">Bạn đang ở hạng cao nhất, tiếp tục duy trì hoa hồng tối đa cho mọi đơn giới thiệu.</p>
                    @endif

                    @if($tiers !== [])
                        <div class="growth-compare-table-wrap" role="region" tabindex="0" aria-label="Bảng hạng cộng tác viên và tỷ lệ hoa hồng">
                            <table class="growth-compare-table">
                                <caption class="sr-only">Bảng hạng cộng tác viên và tỷ lệ hoa hồng</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">Hạng</th>
                                        <th scope="col" class="text-right">Đơn mua sắm</th>
                                        <th scope="col" class="text-right">VIP tiền mặt</th>
                                        <th scope="col" class="text-right">Bạn bè đạt điều kiện</th>
                                        <th scope="col" class="text-right">Hoa hồng ròng tối thiểu</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($tiers as $tier)
                                        <tr class="{{ ! empty($tier['is_current']) ? 'is-current-tier' : '' }}">
                                            <td class="font-medium">
                                                <span class="inline-flex items-center gap-2">
                                                    <span>{{ $tier['label'] }}</span>
                                                    @if(! empty($tier['is_current']))
                                                        <span class="growth-reward-chip">Hạng của bạn</span>
                                                    @endif
                                                </span>
                                            </td>
                                            <td class="num-tabular text-right">{{ (int) $tier['order_rate'] }}%</td>
                                            <td class="num-tabular text-right">{{ (int) $tier['vip_rate'] }}%</td>
                                            <td class="num-tabular text-right">{{ (int) $tier['min_referees'] }}</td>
                                            <td class="num-tabular text-right">{{ $money((int) $tier['min_comm_vnd']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @endif
            </section>

            {{-- Ledger KPI Summary --}}
            <section class="sp-panel-card growth-kpi-panel" aria-labelledby="ref-kpi-heading">
                <div class="sp-panel-head">
                    <div>
                        <h2 id="ref-kpi-heading" class="section-title">Tổng quan mời bạn</h2>
                    </div>
                    <span class="field-hint">Tạm giữ đối soát: <strong class="num-tabular">{{ $holdDays }} ngày</strong></span>
                </div>
                <dl class="growth-kpi-grid">
                    <div class="growth-kpi-card">
                        <dt>Lượt mở link</dt>
                        <dd class="num-tabular">{{ number_format((int) ($stats['clicks_count'] ?? 0), 0, ',', '.') }}</dd>
                        <p class="field-hint">Lượt truy cập hợp lệ</p>
                    </div>
                    <div class="growth-kpi-card">
                        <dt>Đã đăng ký</dt>
                        <dd class="num-tabular">{{ number_format((int) ($stats['signups_count'] ?? 0), 0, ',', '.') }}</dd>
                        <p class="field-hint">Bạn bè đã tạo tài khoản</p>
                    </div>
                    <div class="growth-kpi-card">
                        <dt>Đạt điều kiện</dt>
                        <dd class="num-tabular">{{ number_format((int) ($stats['qualified_count'] ?? 0), 0, ',', '.') }}</dd>
                        <p class="field-hint">Đạt mốc <span class="num-tabular">{{ $money($qualifyingMinVnd) }}</span></p>
                    </div>
                    <div class="growth-kpi-card">
                        <dt>Đang chờ &amp; tạm giữ</dt>
                        <dd class="num-tabular">{{ $money($pendingTotalVnd) }}</dd>
                        <p class="field-hint">Chờ: <span class="num-tabular">{{ $money((int) ($stats['pending_vnd'] ?? 0)) }}</span> · Giữ: <span class="num-tabular">{{ $money((int) ($stats['holding_vnd'] ?? 0)) }}</span></p>
                    </div>
                    <div class="growth-kpi-card growth-kpi-card--highlight">
                        <dt>Đã cộng vào ví</dt>
                        <dd class="num-tabular order-positive">{{ $money($availableVnd) }}</dd>
                        <p class="field-hint">Tổng hoa hồng đã cộng vào ví</p>
                    </div>
                </dl>
                <div class="growth-dual-cta">
                    <a class="btn btn-primary" href="{{ route('wallet.form') }}">
                        <x-ui-icon name="bank" /> Rút về ngân hàng
                    </a>
                </div>
            </section>
        @endguest

        {{-- Transparent Flat 1-Tier Rule & Worked Real-VND Example --}}
        <section class="sp-panel-card growth-example-card" aria-labelledby="ref-rules-heading">
            <h2 id="ref-rules-heading" class="section-title">Cơ chế 1 cấp minh bạch</h2>
            <ul class="growth-rule-list">
                <li>
                    <x-ui-icon name="check" />
                    <span><strong>Chỉ 1 cấp trực tiếp:</strong> Ghi nhận trực tiếp giữa bạn và người bạn mời. Không phân hạng đa cấp và không tính thưởng từ giao dịch nạp tiền.</span>
                </li>
                <li>
                    <x-ui-icon name="check" />
                    <span><strong>Tỷ lệ theo hạng:</strong> Hoa hồng được chia theo % hoa hồng đối tác ròng của đơn bạn bè (và % giá trị gói VIP tiền mặt nếu có), tăng dần theo hạng thành viên. Thời hạn hưởng thưởng là <strong class="num-tabular">{{ $rewardDurationDays }} ngày</strong> kể từ ngày bạn bè đăng ký.</span>
                </li>
                <li>
                    <x-ui-icon name="check" />
                    <span><strong>Mốc đơn đạt điều kiện:</strong> Tài khoản bạn mới cần tích lũy tối thiểu <strong class="num-tabular">{{ $money($qualifyingMinVnd) }}</strong> giá trị đối soát từ các đơn mua sắm hoàn tất hợp lệ.</span>
                </li>
                <li>
                    <x-ui-icon name="check" />
                    <span><strong>Thời gian tạm giữ đối soát:</strong> Khoản thưởng được tạm giữ <strong class="num-tabular">{{ $holdDays }} ngày</strong> sau khi đơn mở khóa để đảm bảo không phát sinh hoàn hủy, rồi tự động cộng vào Ví khả dụng (rút về ngân hàng {{ $feeLabel }}).</span>
                </li>
                @if($activationBonusEnabled && ($referrerBonusVnd > 0 || $refereeBonusVnd > 0))
                    <li>
                        <x-ui-icon name="check" />
                        <span>
                            <strong>Thưởng kích hoạt bạn mới:</strong>
                            @if($referrerBonusVnd > 0)
                                Người mời nhận <strong class="num-tabular">+{{ $money($referrerBonusVnd) }}</strong>
                            @endif
                            @if($referrerBonusVnd > 0 && $refereeBonusVnd > 0)
                                và
                            @endif
                            @if($refereeBonusVnd > 0)
                                bạn mới nhận <strong class="num-tabular">+{{ $money($refereeBonusVnd) }}</strong>
                            @endif
                            ngay khi đạt mốc <strong class="num-tabular">{{ $money($qualifyingMinVnd) }}</strong> đối soát hợp lệ.
                        </span>
                    </li>
                @endif
            </ul>

            <div class="growth-worked-example">
                <h3>Ví dụ minh họa thực tế</h3>
                <p>
                    Bạn gửi link mời cho Minh. Minh đăng ký tài khoản miễn phí, đổi link và mua sắm trên sàn đối tác bình thường.
                    Khi các đơn mua sắm của Minh hoàn tất đối soát và tích lũy đủ mốc <strong class="num-tabular">{{ $money($qualifyingMinVnd) }}</strong>:
                </p>
                <ol class="growth-worked-steps">
                    <li>Minh vẫn nhận đủ <span class="num-tabular">100%</span> tiền hoàn của các đơn mua sắm mình đã mua vào ví cá nhân.</li>
                    @if($currentTier)
                        <li>
                            Với hạng hiện tại <strong>{{ $currentTier['label'] }}</strong> (<span class="num-tabular">{{ $currentOrderRate }}%</span> hoa hồng đơn mua sắm):
                            đơn của Minh có hoa hồng đối tác ròng <span class="num-tabular">100.000đ</span> sẽ ghi nhận cho bạn
                            <strong class="num-tabular">{{ $money(intdiv(100_000 * $currentOrderRate, 100)) }}</strong>.
                        </li>
                    @endif
                    @if($activationBonusEnabled && ($referrerBonusVnd > 0 || $refereeBonusVnd > 0))
                        <li>
                            Hệ thống ghi nhận thưởng kích hoạt
                            @if($referrerBonusVnd > 0)
                                <strong class="num-tabular">+{{ $money($referrerBonusVnd) }}</strong> cho bạn
                            @endif
                            @if($refereeBonusVnd > 0)
                                và <strong class="num-tabular">+{{ $money($refereeBonusVnd) }}</strong> vào ví cho Minh
                            @endif
                            cùng khoản thưởng chia sẻ từ đơn hàng hợp lệ.
                        </li>
                    @else
                        <li>Hệ thống ghi nhận khoản thưởng mời bạn tương ứng từ các đơn hàng đối soát hợp lệ của Minh trong sổ cái.</li>
                    @endif
                    <li>Sau <strong class="num-tabular">{{ $holdDays }} ngày</strong> tạm giữ đối soát, tiền thưởng mở khóa sang Ví khả dụng để rút về ngân hàng với {{ $feeLabel }}.</li>
                </ol>
            </div>
        </section>

        @auth
            {{-- Post-signup Manual Referral Code Bind (Eligible only) --}}
            @if($canBindPostSignup)
                <section class="sp-panel-card growth-bind-card" aria-labelledby="ref-bind-heading">
                    <div>
                        <h2 id="ref-bind-heading" class="section-title">Nhập mã mời từ bạn bè</h2>
                        <p class="field-hint mt-1">
                            Bạn có thể gắn mã mời trong vòng <strong class="num-tabular">{{ $postSignupBindHours }} giờ</strong> sau khi tạo tài khoản và trước khi có đơn hàng đầu tiên.
                        </p>
                    </div>
                    <form method="POST" action="{{ route('referrals.bind') }}" class="growth-inline-form">
                        @csrf
                        <div class="form-field">
                            <label for="post_signup_referral_code">Mã mời</label>
                            <input id="post_signup_referral_code" name="referral_code" type="text" required minlength="4" maxlength="16"
                                value="{{ old('referral_code') }}" placeholder="Ví dụ: AB12CD34"
                                autocapitalize="characters" spellcheck="false" class="field-input"
                                aria-invalid="{{ $errors->has('referral_code') ? 'true' : 'false' }}"
                                aria-describedby="post_signup_referral_code_error">
                            <p id="post_signup_referral_code_error" class="account-form-error" @if(! $errors->has('referral_code')) hidden @endif role="alert">
                                {{ $errors->first('referral_code') }}
                            </p>
                        </div>
                        <button type="submit" class="btn btn-primary">Gắn mã mời</button>
                    </form>
                </section>
            @elseif($referredByUser)
                <div class="stone-alert" data-tone="success">
                    <x-ui-icon name="check" />
                    <span>Tài khoản của bạn đã gắn mã mời từ thành viên <strong>{{ $referredByUser->name }}</strong>.</span>
                </div>
            @endif

            {{-- Tabbed History: Invited Friends & Reward Ledger --}}
            <section class="sp-panel-card growth-history-panel" aria-labelledby="ref-history-heading">
                <h2 id="ref-history-heading" class="section-title">Lịch sử mời bạn &amp; sổ cái thưởng</h2>
                <nav class="stone-tabs" aria-label="Chuyển mục lịch sử mời bạn">
                    <a href="{{ route('referrals.index', ['tab' => 'referrals']) }}"
                        data-active="{{ $activeTab === 'referrals' ? 'true' : 'false' }}"
                        @if($activeTab === 'referrals') aria-current="page" @endif>
                        Bạn bè đã mời <span class="num-tabular">({{ number_format($referrals->total(), 0, ',', '.') }})</span>
                    </a>
                    <a href="{{ route('referrals.index', ['tab' => 'commissions']) }}"
                        data-active="{{ $activeTab === 'commissions' ? 'true' : 'false' }}"
                        @if($activeTab === 'commissions') aria-current="page" @endif>
                        Sổ cái thưởng <span class="num-tabular">({{ number_format($commissions->total(), 0, ',', '.') }})</span>
                    </a>
                </nav>

                @if($activeTab === 'referrals')
                    @if($referrals->isEmpty())
                        <div class="growth-empty">
                            <img class="growth-empty-art"
                                src="{{ \App\Support\PublicAsset::url('brand/empty-state.webp') }}"
                                srcset="{{ \App\Support\PublicAsset::url('brand/empty-state-sm.webp') }} 160w, {{ \App\Support\PublicAsset::url('brand/empty-state.webp') }} 320w"
                                sizes="72px" width="320" height="320" alt="" loading="lazy" decoding="async">
                            <div class="empty-copy">
                                <h3>Chưa có bạn bè đăng ký qua link của bạn</h3>
                                <p>Sao chép đường dẫn mời phía trên và gửi cho bạn bè khi họ cần mua sắm trên sàn đối tác.</p>
                            </div>
                        </div>
                    @else
                        <div class="growth-list">
                            @foreach($referrals as $referral)
                                @php
                                    $sourceLabel = method_exists($referral, 'sourceLabel')
                                        ? $referral->sourceLabel()
                                        : match ((string) $referral->source) {
                                            'web' => 'Website',
                                            'google' => 'Google',
                                            'telegram' => 'Telegram',
                                            'manual' => 'Nhập mã',
                                            default => strtoupper((string) $referral->source),
                                        };
                                @endphp
                                <article class="growth-list-row">
                                    <div class="growth-list-main">
                                        <strong>{{ $referral->referredUser?->name ?: 'Thành viên #' . $referral->referred_user_id }}</strong>
                                        <p class="field-hint">
                                            Tham gia <span class="num-tabular">{{ $referral->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</span>
                                            · Nguồn: {{ $sourceLabel }}
                                            @if($referral->qualified_at)
                                                (đạt điều kiện <span class="num-tabular">{{ $referral->qualified_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</span>)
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
                        <div class="growth-empty">
                            <img class="growth-empty-art"
                                src="{{ \App\Support\PublicAsset::url('brand/empty-state.webp') }}"
                                srcset="{{ \App\Support\PublicAsset::url('brand/empty-state-sm.webp') }} 160w, {{ \App\Support\PublicAsset::url('brand/empty-state.webp') }} 320w"
                                sizes="72px" width="320" height="320" alt="" loading="lazy" decoding="async">
                            <div class="empty-copy">
                                <h3>Chưa có khoản thưởng mời bạn nào</h3>
                                <p>Khi bạn bè phát sinh đơn mua sắm đạt điều kiện đối soát, các khoản thưởng sẽ hiển thị minh bạch tại đây.</p>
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
                                        </p>
                                        <p class="field-hint">
                                            Ghi nhận <span class="num-tabular">{{ $commission->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</span>
                                            @if($commission->status === \App\Models\ReferralCommission::STATUS_HOLDING && $commission->hold_until)
                                                · Dự kiến mở khóa <span class="num-tabular">{{ $commission->hold_until->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</span>
                                            @elseif($commission->status === \App\Models\ReferralCommission::STATUS_AVAILABLE && $commission->available_at)
                                                · Đã cộng ví <span class="num-tabular">{{ $commission->available_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</span>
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
        @endauth
    </div>
@endsection
