@extends('layouts.app')

@section('title', 'Ưu đãi thành viên | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Hoàn Tiền Mua Sắm')))
@section('description', 'Nhập mã ưu đãi, quản lý vé tăng hoàn tiền và theo dõi các mốc thưởng đang mở trên tài khoản của bạn.')

@section('content')
    @php
        $money = static fn (int $amount): string => number_format($amount, 0, ',', '.') . 'đ';
        $schedule = $checkinState['schedule'] ?? [];
        $currentStreak = (int) ($checkinState['current_streak'] ?? 0);
        $checkedInToday = (bool) ($checkinState['checked_in_today'] ?? false);
        $canCheckin = (bool) ($checkinState['can_checkin'] ?? false);
    @endphp

    <div class="account-screen sp-account-page growth-page" data-growth-page="growth">
        <header class="order-page-heading">
            <div>
                <h1 class="page-title">Ưu đãi thành viên</h1>
                <p class="page-description mt-2">
                    Nhập mã ưu đãi, quản lý vé tăng hoàn tiền và theo dõi các mốc thưởng đang mở trên tài khoản của bạn.
                </p>
            </div>
            <div class="inline-actions">
                <a class="btn btn-secondary" href="{{ route('wallet.index') }}"><x-ui-icon name="wallet" /> Ví tiền</a>
                @if($appSetting->isReferralEnabled())
                    <a class="btn btn-secondary" href="{{ route('referrals.index') }}"><x-ui-icon name="users" /> Mời bạn bè</a>
                @endif
            </div>
        </header>

        @if($flashDealsEnabled && $flashCampaigns->isNotEmpty())
            @include('partials.flash-campaign-banner', ['flashCampaigns' => $flashCampaigns])
        @endif

        @if($missionsEnabled)
        {{-- 7-Day Daily Check-In Streak --}}
        <section class="finance-balance growth-checkin-card" aria-labelledby="checkin-heading">
            <div class="finance-main-balance">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 id="checkin-heading" class="section-title">Chuỗi điểm danh 7 ngày</h2>
                        <span class="growth-streak-pill num-tabular">
                            <x-ui-icon name="flame" /> {{ $currentStreak }}/7 ngày
                        </span>
                    </div>
                    <p class="field-hint mt-1">
                        Điểm danh liên tiếp để nhận thưởng vào ví Khả dụng và mở khóa vé tăng hoàn tiền mốc Ngày 3 &amp; Ngày 7.
                    </p>
                </div>
                <div>
                    @if($canCheckin)
                        <form method="POST" action="{{ route('growth.checkin') }}">
                            @csrf
                            <button type="submit" class="btn btn-primary">
                                <x-ui-icon name="sparkles" /> Điểm danh hôm nay
                            </button>
                        </form>
                    @elseif($checkedInToday)
                        <span class="record-status" data-tone="success">
                            <span class="record-status-dot" aria-hidden="true"></span>
                            <span>Đã điểm danh hôm nay</span>
                        </span>
                    @endif
                </div>
            </div>

            @if(! $missionsEnabled)
                <div class="account-notice" data-tone="warning">
                    <x-ui-icon name="info" />
                    <span>Tính năng điểm danh và nhiệm vụ hiện đang tạm dừng.</span>
                </div>
            @elseif(! empty($checkinState['is_locked']))
                <div class="account-notice" data-tone="danger" role="alert">
                    <x-ui-icon name="shield-alert" />
                    <span>Tài khoản của bạn hiện đang tạm khóa chức năng nhận thưởng.</span>
                </div>
            @elseif(empty($checkinState['eligible_account']))
                <div class="account-notice" data-tone="warning">
                    <x-ui-icon name="info" />
                    <span>
                        Vui lòng <a class="text-link" href="{{ route('profile.edit', ['section' => 'connections']) }}">liên kết Google hoặc Telegram</a> để kích hoạt điểm danh và nhận thưởng nhiệm vụ.
                    </span>
                </div>
            @endif

            <ol class="growth-streak-grid" aria-label="Lịch thưởng chuỗi 7 ngày điểm danh">
                @foreach($schedule as $cell)
                    <li class="growth-streak-day {{ ! empty($cell['is_completed']) ? 'is-completed' : (! empty($cell['is_today']) ? 'is-today' : '') }}">
                        <span class="growth-streak-day-label">{{ $cell['label'] }}</span>
                        <strong class="growth-streak-day-reward num-tabular">+{{ $money((int) $cell['reward_vnd']) }}</strong>
                        @if(! empty($cell['has_boost_badge']))
                            <span class="growth-boost-mini num-tabular">+{{ (int) $cell['boost_percent'] }}% Vé</span>
                        @elseif(! empty($cell['is_completed']))
                            <span class="growth-day-done"><x-ui-icon name="check" /> Đã nhận</span>
                        @else
                            <span class="field-hint">Thưởng ví</span>
                        @endif
                    </li>
                @endforeach
            </ol>
        </section>
        @endif

        {{-- Promo Code Redemption + Active Boost Tickets --}}
        <div class="growth-two-col">
            <section class="sp-panel-card growth-promo-card" aria-labelledby="promo-redeem-heading">
                <div>
                    <h2 id="promo-redeem-heading" class="section-title">Nhập mã khuyến mãi</h2>
                    <p class="field-hint mt-1">Đổi mã thưởng tiền ví hoặc vé tăng hoàn tiền trực tiếp vào tài khoản của bạn.</p>
                </div>

                @if($promoCodesEnabled)
                    <form method="POST" action="{{ route('promos.redeem') }}" class="commerce-form">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}" data-idempotency-input>
                        <div class="form-field">
                            <label for="growth-promo-code">Mã khuyến mãi</label>
                            <div class="growth-copy-row">
                                <input id="growth-promo-code" name="code" type="text" required minlength="2" maxlength="64"
                                    value="{{ old('code') }}" placeholder="Nhập mã ưu đãi của bạn"
                                    autocomplete="off" autocapitalize="characters" spellcheck="false" class="field-input"
                                    aria-invalid="{{ $errors->has('promo_code') || $errors->has('code') ? 'true' : 'false' }}"
                                    aria-describedby="growth-promo-error">
                                <button type="submit" class="btn btn-primary">Áp dụng mã</button>
                            </div>
                            <p id="growth-promo-error" class="account-form-error" @if(! $errors->has('promo_code') && ! $errors->has('code')) hidden @endif role="alert">
                                {{ $errors->first('promo_code') ?: $errors->first('code') }}
                            </p>
                        </div>
                    </form>
                @else
                    <div class="account-notice">
                        <x-ui-icon name="info" />
                        <span>Tính năng nhập mã khuyến mãi hiện đang tạm đóng.</span>
                    </div>
                @endif

                @if($recentRedemptions->isNotEmpty())
                    <div class="growth-sublist">
                        <h3 class="text-sm font-semibold">Lịch sử đổi mã gần đây</h3>
                        <ul>
                            @foreach($recentRedemptions as $redemption)
                                <li class="growth-sublist-row">
                                    <div>
                                        <strong class="num-tabular">{{ $redemption->promoCode?->code ?: 'Mã #' . $redemption->promo_code_id }}</strong>
                                        <span class="field-hint"> · {{ $redemption->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</span>
                                    </div>
                                    <span class="field-hint num-tabular">
                                        @if((int) $redemption->reward_amount_vnd > 0)
                                            +{{ $money((int) $redemption->reward_amount_vnd) }}
                                        @else
                                            {{ $redemption->statusLabel() }}
                                        @endif
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </section>

            <section class="sp-panel-card growth-tickets-card" aria-labelledby="boost-tickets-heading">
                <div class="sp-panel-head">
                    <h2 id="boost-tickets-heading" class="section-title">Vé tăng hoàn tiền đang có</h2>
                    <span class="field-hint num-tabular">{{ $activeBoostTickets->count() }} vé</span>
                </div>

                @if($activeBoostTickets->isEmpty())
                    <div class="account-empty">
                        <x-ui-icon name="ticket" class="empty-icon" />
                        <div class="empty-copy">
                            <h3>Chưa có vé tăng hoàn tiền khả dụng</h3>
                            <p>Điểm danh đạt mốc Ngày 3, Ngày 7, nhập mã khuyến mãi hoặc hoàn thành nhiệm vụ để nhận vé tự động cộng thêm hoàn tiền cho đơn mua sắm tiếp theo.</p>
                        </div>
                    </div>
                @else
                    <div class="growth-tickets-list">
                        @foreach($activeBoostTickets as $ticket)
                            <article class="growth-ticket-item">
                                <div class="growth-ticket-badge num-tabular">
                                    <x-ui-icon name="zap" /> +{{ (int) $ticket->boost_percent }}%
                                </div>
                                <div class="growth-ticket-info">
                                    <strong>Vé tăng +{{ (int) $ticket->boost_percent }}% hoàn tiền</strong>
                                    <p class="field-hint">
                                        {{ $ticket->sourceLabel() }}
                                        @if((int) $ticket->max_bonus_vnd > 0)
                                            · Tối đa <span class="num-tabular">{{ $money((int) $ticket->max_bonus_vnd) }}</span>
                                        @endif
                                    </p>
                                    @if($ticket->expires_at)
                                        <p class="field-hint num-tabular">
                                            Còn lại:
                                            <time datetime="{{ $ticket->expires_at->toIso8601String() }}" data-countdown-end="{{ $ticket->expires_at->toIso8601String() }}">
                                                {{ $ticket->expires_at->timezone('Asia/Ho_Chi_Minh')->format('d/m H:i') }}
                                            </time>
                                        </p>
                                    @endif
                                </div>
                                <x-status-badge type="ticket" :status="$ticket->status" />
                            </article>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>

        @if($missionsEnabled)
        {{-- High-Intent Shopping Missions Grid --}}
        <section class="sp-panel-card growth-missions-section" aria-labelledby="missions-heading">
            <div class="sp-panel-head">
                <div>
                    <h2 id="missions-heading" class="section-title">Mốc thưởng thành viên</h2>
                    <p class="field-hint mt-1">Hoàn thành từng mốc mua sắm hoặc thiết lập bảo mật để nhận thưởng trực tiếp vào ví.</p>
                </div>
            </div>

            @if($missions === [])
                <div class="account-empty">
                    <x-ui-icon name="gift" class="empty-icon" />
                    <div class="empty-copy">
                        <h3>Chưa có nhiệm vụ đang mở</h3>
                        <p>Các nhiệm vụ thưởng định kỳ sẽ tự động hiển thị tại đây khi được kích hoạt.</p>
                    </div>
                </div>
            @else
                <div class="growth-missions-grid">
                    @foreach($missions as $item)
                        @php
                            /** @var \App\Models\Mission $mission */
                            $mission = $item['mission'];
                            $rewardLabel = match ($mission->reward_type) {
                                \App\Models\Mission::REWARD_WALLET_BONUS => '+' . $money((int) $mission->reward_value) . ' vào ví',
                                \App\Models\Mission::REWARD_BOOST_TICKET => 'Vé tăng +' . (int) $mission->reward_value . '% hoàn tiền',
                                \App\Models\Mission::REWARD_VIP_TRIAL_DAYS => (int) $mission->reward_value . ' ngày VIP miễn phí',
                                default => $mission->rewardTypeLabel(),
                            };
                            [$ctaHref, $ctaText] = match ($mission->mission_type) {
                                \App\Models\Mission::TYPE_LINK_TELEGRAM => [route('profile.edit', ['section' => 'connections']), 'Liên kết Telegram'],
                                \App\Models\Mission::TYPE_PROFILE_BANK_SETUP => [route('profile.edit', ['section' => 'bank']), 'Cập nhật ngân hàng'],
                                \App\Models\Mission::TYPE_FIRST_QUALIFIED_REFERRAL => [route('referrals.index'), 'Mời bạn ngay'],
                                default => [route('converter.index'), 'Đổi link mua sắm'],
                            };
                        @endphp
                        <article class="growth-mission-card {{ ! empty($item['is_claimed']) ? 'is-claimed' : '' }}">
                            <div class="growth-mission-head">
                                <div>
                                    <h3>{{ $mission->title }}</h3>
                                    @if($mission->description)
                                        <p class="field-hint mt-1">{{ $mission->description }}</p>
                                    @endif
                                </div>
                                <span class="growth-reward-chip num-tabular">{{ $rewardLabel }}</span>
                            </div>

                            <div class="growth-mission-progress">
                                <div class="finance-threshold-head">
                                    <span class="field-hint">{{ $mission->periodLabel() }}</span>
                                    <span class="field-hint num-tabular">{{ (int) $item['current_count'] }}/{{ (int) $item['target_count'] }} · {{ (int) $item['progress_percent'] }}%</span>
                                </div>
                                <progress class="sp-progress" max="100" value="{{ (int) $item['progress_percent'] }}" aria-label="Tiến độ mốc thưởng {{ $mission->title }}"></progress>
                                @if((int) ($item['min_net_commission_vnd'] ?? 0) > 0)
                                    <p class="field-hint num-tabular">
                                        Mốc giá trị đối soát: {{ $money((int) ($item['current_comm_vnd'] ?? 0)) }} / {{ $money((int) $item['min_net_commission_vnd']) }}
                                    </p>
                                @endif
                            </div>

                            <div class="growth-mission-foot">
                                @if(! empty($item['is_claimed']))
                                    <button type="button" class="btn btn-secondary btn-sm w-full" disabled>
                                        <x-ui-icon name="check" /> Đã nhận thưởng
                                    </button>
                                @elseif(! empty($item['can_claim']))
                                    <form method="POST" action="{{ route('growth.mission.claim', $mission) }}" class="w-full">
                                        @csrf
                                        <button type="submit" class="btn btn-primary btn-sm w-full">
                                            <x-ui-icon name="gift" /> Nhận thưởng ngay
                                        </button>
                                    </form>
                                @else
                                    <a class="btn btn-secondary btn-sm w-full" href="{{ $ctaHref }}">
                                        {{ $ctaText }} <x-ui-icon name="arrow" />
                                    </a>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
        @endif
    </div>
@endsection
