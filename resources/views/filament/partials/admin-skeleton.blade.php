@if (filament()->auth()->check())
    @php
        $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();
    @endphp

    <template id="admin-spa-skeleton-templates">
        {{-- Shared single live status region (one per mounted portal) --}}
        <div data-archetype="status" class="admin-skel-status fi-sr-only" role="status" aria-live="polite" aria-atomic="true">Đang tải nội dung trang…</div>

        {{-- Dashboard placeholders use the same overview, report and rail components as the
             destination. The notice slot carries no status text, icon colour or data. --}}
        <div data-archetype="dashboard" class="admin-skel-stack admin-skel-overview admin-overview" aria-hidden="true" inert>
            <div class="admin-ov-cols">
                <div class="admin-ov-main">
                    <div class="admin-page-head admin-ov-head admin-skel-head">
                        <div class="admin-page-head__main">
                            <div class="admin-page-title"><span class="admin-skel-ink">Tổng quan vận hành</span></div>
                            <div class="admin-page-meta admin-ov-meta"><span class="admin-skel-ink">Cập nhật hoạt động gần nhất</span><i class="admin-ico-btn admin-refresh-btn admin-skel-icon"></i></div>
                        </div>
                    </div>
                    <div class="admin-notice admin-skel-notice-slot" data-skel-notice>
                        <i class="admin-notice__icon admin-skel-icon"></i><strong><span class="admin-skel-ink">Trạng thái kết nối dịch vụ</span></strong>
                        <span class="admin-jump admin-notice__link"><span class="admin-skel-ink">Kiểm tra kết nối</span></span>
                    </div>
                    <section class="admin-work-section">
                        <div class="admin-sectionhead between"><h2><span class="admin-skel-ink">Việc cần xử lý</span></h2><span class="admin-jump admin-jump--inline"><span class="admin-skel-ink">Tất cả lệnh rút</span></span></div>
                        <div class="admin-sheet admin-tasks admin-skel-tasks">
                            <div class="admin-task admin-task--hdr"><span class="admin-skel-ink">Công việc</span><span class="admin-skel-ink">Số lượng</span><span class="admin-skel-ink">Chi tiết</span><i></i></div>
                            @foreach (['Lệnh rút', 'Đơn hoàn tiền', 'Đối soát đơn', 'Hoàn trả', 'Yêu cầu riêng tư', 'Đăng ký dịch vụ', 'Hoa hồng'] as $task)
                                <div class="admin-task">
                                    <span class="admin-task__subject"><i class="admin-task__icon admin-skel-icon"></i><span class="admin-skel-ink">{{ $task }}</span></span>
                                    <span class="admin-task__quantity"><span class="admin-skel-ink">Số lượng</span></span>
                                    <span class="admin-task__detail"><span @class(['admin-skel-privacy-detail' => $task === 'Yêu cầu riêng tư'])><span class="admin-skel-ink">Thông tin xử lý</span></span></span>
                                    <i class="admin-task__arr admin-skel-icon"></i>
                                </div>
                            @endforeach
                            <div class="admin-morelist"><div class="admin-skel-disclosure"><span class="admin-skel-ink">Lệnh rút chờ lâu nhất</span></div></div>
                        </div>
                    </section>
                    <section class="admin-report">
                        <div class="admin-reportbar"><h2><span class="admin-skel-ink">Hoạt động</span></h2>
                            <div class="admin-segment admin-period-segment">@foreach (['7 ngày','14 ngày','30 ngày','90 ngày'] as $periodLabel)<span class="admin-seg-btn"><span class="admin-skel-ink">{{ $periodLabel }}</span></span>@endforeach</div>
                        </div>
                        <div class="admin-report__dates between muted small"><span class="admin-skel-ink">Khoảng thời gian</span><span class="admin-jump admin-jump--inline"><span class="admin-skel-ink">Xem báo cáo</span></span></div>
                        <div class="admin-report__body">
                            @foreach (['Tiền hoàn đã cộng ví', 'Link đã đổi'] as $metric)
                                <div class="admin-sheet admin-plotbox"><div class="admin-plotbox__metric"><div class="admin-small"><span class="admin-skel-ink">{{ $metric }}</span></div><div class="admin-metric"><span class="admin-skel-ink">Giá trị</span></div></div><div class="admin-plot admin-shimmer"></div></div>
                            @endforeach
                            <div class="admin-sheet admin-profitbox between"><div><span class="admin-small admin-skel-ink">Lợi nhuận ròng</span><div class="admin-metric"><span class="admin-skel-ink">Giá trị</span></div></div><span class="admin-jump admin-jump--inline"><span class="admin-skel-ink">Báo cáo</span></span></div>
                        </div>
                    </section>
                </div>
                <aside class="admin-rail">
                    @foreach (['Trạng thái dịch vụ' => 4, 'Số dư ví thành viên' => 3] as $section => $count)
                        <section data-skel-rail><h2><span class="admin-skel-ink">{{ $section }}</span></h2>
                            @for ($r = 0; $r < $count; $r++)
                                <div class="admin-rail-stat"><span class="admin-skel-ink">Thông tin vận hành</span><span class="admin-skel-ink">Trạng thái</span></div>
                            @endfor
                            @if ($loop->first)
                                <div class="admin-statusinfo"><span class="admin-skel-ink">Kiểm tra phiên lúc</span></div>
                            @endif
                            <span class="admin-jump admin-space"><span class="admin-skel-ink">Xem chi tiết</span></span>
                        </section>
                    @endforeach
                    <section data-skel-rail data-skel-shortcuts>
                        <h2><span class="admin-skel-ink">Truy cập nhanh</span></h2>
                        @foreach (app(\App\Services\AdminOverviewService::class)->quickAccessData() as $shortcut)
                            <span class="admin-jump admin-jump--quick"><i class="admin-jump__lead admin-skel-icon"></i><span class="admin-skel-ink">{{ $shortcut['label'] }}</span><i class="admin-jump__tail admin-skel-icon"></i></span>
                        @endforeach
                    </section>
                    <section data-skel-rail data-skel-privacy>
                        <h2><span class="admin-skel-ink">Thời hạn phản hồi</span></h2>
                        <p class="admin-small"><span class="admin-skel-ink">Trạng thái các yêu cầu đang mở.</span></p>
                        <div class="admin-space"><span class="admin-jump admin-jump--inline"><span class="admin-skel-ink">Xem yêu cầu</span></span></div>
                    </section>
                </aside>
            </div>
        </div>

        {{-- 2. Table (All 21 Resource index routes — desktop table + <=760px stacked label-value cards) --}}
        <div data-archetype="table" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13.5rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs" data-admin-skel-tabs hidden>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 5.5rem; height: 2.05rem;"></div>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 7rem; height: 2.05rem;"></div>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 6.5rem; height: 2.05rem;"></div>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 7rem; height: 2.05rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-table-card">
                <div class="admin-skel-table-toolbar">
                    <div class="admin-shimmer" style="width: min(17.5rem, 100%); height: 2.15rem;"></div>
                    <div class="admin-skel-head-actions">
                        <div class="admin-shimmer" style="width: 5.5rem; height: 2.15rem;"></div>
                        <div class="admin-shimmer" style="width: 5.5rem; height: 2.15rem;"></div>
                    </div>
                </div>
                <div class="admin-skel-table-desktop">
                    <div class="admin-skel-table-head">
                        <div class="admin-shimmer" style="width: 58%; height: 0.75rem;"></div>
                        <div class="admin-shimmer" style="width: 66%; height: 0.75rem;"></div>
                        <div class="admin-shimmer" style="width: 56%; height: 0.75rem;"></div>
                        <div class="admin-shimmer" data-align="right" style="width: 52%; height: 0.75rem;"></div>
                        <div class="admin-shimmer" style="width: 58%; height: 0.75rem;"></div>
                        <div class="admin-shimmer" data-align="right" style="width: 48%; height: 0.75rem;"></div>
                    </div>
                    @foreach ([80, 72, 86, 68, 76, 70] as $rowW)
                        <div class="admin-skel-table-row">
                            <div class="admin-shimmer" style="width: {{ $rowW }}%; height: 0.88rem;"></div>
                            <div class="admin-shimmer" style="width: {{ max(54, $rowW - 8) }}%; height: 0.88rem;"></div>
                            <div class="admin-shimmer" style="width: 64%; height: 0.88rem;"></div>
                            <div class="admin-shimmer" data-align="right" style="width: 5.25rem; height: 0.88rem;"></div>
                            <div class="admin-shimmer" style="width: 62%; height: 0.84rem;"></div>
                            <div class="admin-shimmer" data-align="right" style="width: 4.5rem; height: 1.65rem;"></div>
                        </div>
                    @endforeach
                </div>
                <div class="admin-skel-table-mobile">
                    @for ($m = 0; $m < 4; $m++)
                        <div class="admin-skel-mobile-card" data-admin-skel-mobile-card>
                            <div class="admin-skel-mobile-card__head">
                                <div class="admin-shimmer" style="width: 46%; height: 0.95rem;"></div>
                                <div class="admin-shimmer admin-shimmer--pill" style="width: 5.25rem; height: 1.35rem;"></div>
                            </div>
                            <div class="admin-skel-mobile-card__kv">
                                <div class="admin-shimmer" style="width: 34%; height: 0.78rem;"></div>
                                <div class="admin-shimmer" style="width: 48%; height: 0.86rem;"></div>
                            </div>
                            <div class="admin-skel-mobile-card__kv">
                                <div class="admin-shimmer" style="width: 30%; height: 0.78rem;"></div>
                                <div class="admin-shimmer" style="width: 40%; height: 0.86rem;"></div>
                            </div>
                            <div class="admin-skel-mobile-card__kv">
                                <div class="admin-shimmer" style="width: 36%; height: 0.78rem;"></div>
                                <div class="admin-shimmer" style="width: 38%; height: 0.86rem;"></div>
                            </div>
                            <div class="admin-skel-mobile-card__foot">
                                <div class="admin-shimmer" style="width: 5.5rem; height: 1.8rem;"></div>
                            </div>
                        </div>
                    @endfor
                </div>
                <div class="admin-skel-table-footer">
                    <div class="admin-shimmer" style="width: 10.5rem; height: 0.82rem;"></div>
                    <div class="admin-skel-head-actions">
                        <div class="admin-shimmer" style="width: 5.5rem; height: 1.9rem;"></div>
                        <div class="admin-shimmer" style="width: 8.5rem; height: 1.9rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Presentation-only finance metadata. Defaults follow each resource's table and list tabs.
             Do not resolve records, counts or external services to construct a placeholder. --}}
        @php
            $financialListProfiles = [
                'withdrawals' => [
                    'title' => 'Lệnh rút tiền', 'tabs' => ['Chờ duyệt', 'Đã chuyển khoản', 'Đã từ chối', 'Tất cả'],
                    'primary' => 'VietQR & Duyệt', 'menu' => 'Thao tác',
                    'optional' => ['fee_vnd', 'processed_at'], 'columns' => [
                        ['transfer_code', 'Mã CK', 'code', 1.1], ['user.name', 'Thành viên', 'text', 0.92],
                        ['amount_vnd', 'Số tiền rút', 'amount', 1.02], ['fee_vnd', 'Phí', 'amount', 0.9],
                        ['net_amount_vnd', 'Thực chuyển', 'amount', 1.16], ['bank_code', 'Ngân hàng thụ hưởng', 'bank', 1.5],
                        ['risk_badges', 'Cảnh báo rủi ro', 'risk', 1.32], ['status', 'Trạng thái', 'badge', 1.0],
                        ['created_at', 'Ngày tạo', 'date', 1.0], ['processed_at', 'Ngày xử lý', 'date', 1.0],
                    ],
                ],
                'referrals' => [
                    'title' => 'Lượt giới thiệu', 'tabs' => ['Tất cả', 'Nghi ngờ gian lận', 'Chờ kiểm duyệt', 'Bị đánh dấu'],
                    'primary' => 'Xem', 'menu' => 'Kiểm duyệt',
                    'pairs' => [['referrer.name', 'referredUser.name'], ['referral_code_used', 'source'], ['fraud_score', 'created_at']],
                    'optional' => ['qualified_at'], 'columns' => [
                    ['referrer.name', 'Người mời', 'description', 1.14],
                    ['referredUser.name', 'Người được mời', 'text', 1.36],
                    ['referral_code_used', 'Mã giới thiệu', 'badge', 1.08],
                    ['source', 'Nguồn', 'badge', 0.75],
                    ['status', 'Trạng thái', 'badge', 1.35],
                    ['fraud_status', 'Kiểm duyệt rủi ro', 'risk', 1.5],
                    ['fraud_score', 'Điểm rủi ro', 'badge', 1.13],
                    ['qualified_at', 'Đủ điều kiện', 'date', 1],
                    ['created_at', 'Ngày đăng ký', 'date', 1.35],
                ],
                ],
                'vip-plans' => [
                    'title' => 'Gói VIP', 'tabs' => [],
                    'primary' => 'Chỉnh sửa', 'menu' => 'Xóa', 'create' => 'Tạo mới Gói VIP',
                    'pairs' => [['name', 'is_active'], ['cashback_boost_percent', 'monthly_boost_cap_vnd']],
                    'optional' => ['duration_days', 'subscriptions_count', 'zero_withdrawal_fee', 'is_popular', 'badge_text', 'slug', 'sort_order'],
                    'columns' => [
                        ['name', 'Tên gói', 'description', 1.12], ['is_active', 'Trạng thái', 'badge', 1.02],
                        ['price_vnd', 'Giá bán', 'amount', 1.25], ['duration_days', 'Thời hạn', 'text', 0.95],
                        ['cashback_boost_percent', 'Tăng hoàn', 'amount', 0.92],
                        ['monthly_boost_cap_vnd', 'Trần mỗi tháng', 'amount', 1.14],
                        ['subscriptions_count', 'Lượt mua', 'text', 0.8],
                        ['zero_withdrawal_fee', 'Miễn phí rút tiền', 'badge', 1.1],
                        ['is_popular', 'Gói phổ biến', 'badge', 0.95],
                        ['badge_text', 'Nhãn', 'text', 0.8], ['slug', 'Mã gói (slug)', 'text', 1.1],
                        ['sort_order', 'Thứ tự hiển thị', 'amount', 1],
                    ],
                ],
                'missions' => [
                    'title' => 'Nhiệm vụ thành viên', 'tabs' => [], 'create' => 'Tạo mới Nhiệm vụ',
                    'primary' => 'Chỉnh sửa', 'menu' => 'Xóa',
                    'pairs' => [['title', 'is_active'], ['mission_type', 'target_count'], ['reward_type', 'reward_value'], ['period', 'claims_count']],
                    'optional' => ['reward_type', 'sort_order'], 'columns' => [
                        ['title', 'Nhiệm vụ', 'description', 1.5],
                        ['is_active', 'Trạng thái', 'badge', 1.1],
                        ['mission_type', 'Loại nhiệm vụ', 'badge', 1.45],
                        ['target_count', 'Mục tiêu', 'amount-note', .9],
                        ['reward_type', 'Loại thưởng', 'badge', 1.2],
                        ['reward_value', 'Phần thưởng', 'amount-note', 1.1],
                        ['period', 'Chu kỳ', 'badge', .9],
                        ['claims_count', 'Lượt nhận', 'amount', .9],
                        ['sort_order', 'Thứ tự hiển thị', 'amount', .95],
                    ],
                ],
                'promo-codes' => [
                    'title' => 'Mã khuyến mãi', 'tabs' => [], 'create' => 'Tạo mới Mã khuyến mãi',
                    'primary' => 'Chỉnh sửa', 'menu' => 'Xóa',
                    'pairs' => [['reward_type', 'reward_value'], ['used_count', 'budget_spent_vnd'], ['is_active', 'ends_at'], ['starts_at', 'ends_at']],
                    'optional' => ['name', 'reward_type', 'starts_at'], 'toggleable' => ['ends_at'], 'columns' => [
                        ['code', 'Mã KM', 'description', 1.35],
                        ['name', 'Tên chương trình', 'text', 1.3],
                        ['reward_type', 'Loại ưu đãi', 'badge', 1.2],
                        ['reward_value', 'Giá trị ưu đãi', 'amount-note', 1.25],
                        ['used_count', 'Lượt dùng', 'amount-note', 1.1],
                        ['budget_spent_vnd', 'Ngân sách đã chi', 'amount-note', 1.4],
                        ['is_active', 'Trạng thái', 'badge', 1.05],
                        ['starts_at', 'Bắt đầu', 'date', 1.12],
                        ['ends_at', 'Kết thúc', 'date', 1.12],
                    ],
                ],
                'flash-campaigns' => [
                    'title' => 'Chiến dịch Flash Boost', 'tabs' => [], 'create' => 'Tạo mới Chiến dịch Flash Boost',
                    'primary' => 'Chỉnh sửa', 'menu' => 'Xóa',
                    'pairs' => [['boost_percent', 'max_bonus_per_order_vnd'], ['claimed_count', 'budget_spent_vnd'], ['starts_at', 'ends_at']],
                    'optional' => ['slug'], 'columns' => [
                        ['title', 'Chiến dịch', 'description-long', 1.45],
                        ['slug', 'Slug', 'badge', 1.1],
                        ['boost_percent', 'Tăng hoàn', 'badge', .95],
                        ['max_bonus_per_order_vnd', 'Trần/đơn', 'amount', .95],
                        ['claimed_count', 'Suất đã dùng', 'amount-note', 1.15],
                        ['budget_spent_vnd', 'Ngân sách đã chi', 'amount-note', 1.3],
                        ['is_active', 'Trạng thái', 'badge', 1.05],
                        ['starts_at', 'Bắt đầu', 'date', 1.2],
                        ['ends_at', 'Kết thúc', 'date', 1.2],
                    ],
                ],
                'cashback-orders' => [
                    'title' => 'Đơn hoàn tiền', 'tabs' => ['Tất cả', 'Chờ xác nhận hoa hồng', 'Cần đối soát', 'Có truy thu'],
                    'primary' => 'Xem', 'menu' => 'Xử lý đơn',
                    'optional' => ['shopee_item_status', 'commission_certainty', 'sync_source', 'attribution_review', 'has_clawback', 'gross_commission_vnd', 'shopee_commission_vnd', 'xtra_commission_vnd', 'mcn_fee_vnd', 'cashback_rate_percent', 'boost_amount_vnd', 'ordered_at', 'last_synced_at', 'last_reconciled_checked_at'], 'columns' => [
                    ['group_image_url', 'Ảnh', 'thumb', 0.8],
                    ['order_id', 'Mã đơn', 'code', 1.1],
                    ['item_name', 'Sản phẩm', 'product', 1.2],
                    ['user.name', 'Thành viên', 'text', 1],
                    ['shopee_status', 'Trạng thái Shopee', 'badge', 1.45],
                    ['shopee_item_status', 'Trạng thái SP', 'badge', 1],
                    ['payout_status', 'Trạng thái hoàn', 'badge', 1.65],
                    ['commission_certainty', 'Xác nhận hoa hồng', 'badge', 1],
                    ['sync_source', 'Nguồn đồng bộ', 'badge', 1],
                    ['attribution_review', 'Cần đối soát', 'badge', 1],
                    ['has_clawback', 'Truy thu', 'badge', 1],
                    ['gross_commission_vnd', 'Tổng HH', 'amount', 1],
                    ['shopee_commission_vnd', 'Shopee', 'amount', 1],
                    ['xtra_commission_vnd', 'Xtra', 'amount', 1],
                    ['mcn_fee_vnd', 'Phí MCN', 'amount', 1],
                    ['net_commission_vnd', 'Hoa hồng ròng', 'amount', 1.1],
                    ['cashback_rate_percent', 'Tỷ lệ hoàn', 'amount', 1],
                    ['cashback_amount_vnd', 'Tiền hoàn', 'amount-note', 1.1],
                    ['boost_amount_vnd', 'Thưởng Boost', 'amount', 1],
                    ['ordered_at', 'Ngày đặt', 'date', 1],
                    ['last_synced_at', 'Đồng bộ lúc', 'date', 1],
                    ['last_reconciled_checked_at', 'Kiểm tra gần nhất', 'date', 1],
                ],
                ],
            ];
        @endphp
        @foreach ($financialListProfiles as $slug => $profile)
        <div data-archetype="{{ $slug }}-list" data-skel-financial="{{ $slug }}" data-skel-pairs="{{ json_encode($profile['pairs'] ?? []) }}" @if (isset($profile['create'])) data-skel-creatable @endif class="admin-skel-stack admin-skel-list-profile" aria-hidden="true" inert>
            <div class="admin-skel-head">
                <div class="admin-skel-title"><span class="admin-page-title admin-skel-ink">{{ $profile['title'] }}</span></div>
                @if ($slug === 'cashback-orders')
                    <span class="fi-btn fi-size-md admin-skel-import"><i class="admin-skel-action-icon"></i><span class="admin-skel-ink">Import báo cáo Shopee</span></span>
                @elseif (isset($profile['create']))
                    <x-filament::button tag="span" color="primary"><span class="admin-skel-ink">{{ $profile['create'] }}</span></x-filament::button>
                @endif
            </div>
            <div class="fi-tabs admin-skel-list-tabs" data-admin-skel-tabs>
                @foreach ($profile['tabs'] as $tab)
                    <span class="fi-tabs-item">
                        <span class="admin-skel-ink">{{ $tab }}</span>
                        @unless ($slug === 'withdrawals' && $loop->index === 2)<i class="admin-shimmer admin-skel-count"></i>@endunless
                    </span>
                @endforeach
            </div>
            <div class="admin-skel-list-group">
                <div class="admin-skel-table-toolbar admin-skel-list-toolbar">
                    <span class="admin-shimmer admin-skel-list-range"></span>
                    <span class="admin-skel-list-tools"><i class="admin-shimmer"></i><i class="admin-shimmer"></i><i class="admin-shimmer"></i></span>
                </div>

                @if ($slug === 'cashback-orders')<div class="admin-skel-pan-hint"><span class="admin-skel-ink">Xem thêm cột</span></div>@endif
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-list-body">
                    <div class="admin-skel-list-sort">
                        @if ($slug === 'cashback-orders')<i class="admin-skel-row-check"></i>@else<i class="admin-shimmer"></i><i class="admin-shimmer"></i>@endif
                    </div>
                    <div class="admin-skel-table-head admin-skel-list-grid">
                        @if ($slug === 'cashback-orders')<i class="admin-skel-row-check"></i>@endif
                        @foreach ($profile['columns'] as [$key, $label, $kind, $track])
                            <span data-column="{{ $key }}" data-field="{{ $kind }}" data-track="{{ $track }}" @if (in_array($key, $profile['optional'], true)) data-optional @elseif (in_array($key, $profile['toggleable'] ?? [], true)) data-toggleable @endif><span class="admin-skel-ink">{{ $label }}</span></span>
                        @endforeach
                        <span></span>
                    </div>
                    <template data-skel-record>
                        <div class="admin-skel-table-row admin-skel-mobile-card admin-skel-list-grid" data-admin-skel-mobile-card>
                            @if ($slug === 'cashback-orders')<i class="admin-skel-row-check"></i>@endif
                            @foreach ($profile['columns'] as [$key, $label, $kind, $track])
                                <div class="admin-skel-list-field" data-column="{{ $key }}" data-field="{{ $kind }}">
                                    <span class="admin-skel-list-label"><span class="admin-skel-ink">{{ $label }}</span></span>
                                    <span class="admin-skel-list-value">
                                        <i class="admin-shimmer"></i>
                                        @if (in_array($kind, ['bank', 'risk', 'description', 'description-long', 'amount-note'], true))
                                            <i class="admin-shimmer admin-skel-list-description"></i>
                                        @endif
                                    </span>
                                </div>
                            @endforeach
                            <span class="admin-skel-list-actions">
                                <i class="fi-ac-link-action fi-link fi-size-sm"><span class="admin-skel-action-icon"></span><span class="fi-link-label admin-skel-ink">{{ $profile['primary'] }}</span></i>
                                @if (isset($profile['create']))
                                    <i class="fi-ac-link-action fi-link fi-size-sm"><span class="admin-skel-action-icon"></span><span class="fi-link-label admin-skel-ink">{{ $profile['menu'] }}</span></i>
                                @else
                                    <i class="fi-ac-btn-group fi-btn fi-size-md"><span class="admin-skel-action-icon"></span><span class="admin-skel-ink">{{ $profile['menu'] }}</span></i>
                                @endif
                            </span>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        @endforeach

        {{-- 3a. Detail (Read-only Resource /{id} infolist) --}}
        <div data-archetype="detail" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 16rem; height: 1.75rem;"></div>
                    <div class="admin-shimmer" style="width: 12rem; height: 0.86rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 7rem; height: 2.2rem;"></div>
                </div>
            </div>
            @for ($s = 0; $s < 2; $s++)
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                    <div class="admin-shimmer" style="width: 12rem; height: 1.05rem;"></div>
                    <div class="admin-skel-kv-grid">
                        @for ($f = 0; $f < 6; $f++)
                            <div class="admin-skel-kv-item">
                                <div class="admin-shimmer" style="width: 42%; height: 0.76rem;"></div>
                                <div class="admin-shimmer" style="width: 76%; height: 0.96rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
            @endfor
        </div>

        {{-- Read-only financial evidence: destination section order and static entry labels.
             Never store actual record values or pre-render a conditional decision action. --}}
        <div data-archetype="wallet-detail" class="admin-skel-stack admin-skel-native-detail fi-resource-view-record-page fi-resource-wallet-transactions" aria-hidden="true" inert>
            <header class="fi-header fi-header-has-subheading">
                <div>
                    <h1 class="fi-header-heading"><span class="admin-skel-ink">Giao dịch sổ cái · </span><span class="admin-skel-detail-id" style="width:4ch"></span></h1>
                    <p class="fi-header-subheading"><span class="admin-skel-ink">Thông tin biến động · </span><span class="admin-skel-report-small"></span></p>
                </div>
            </header>
            <div class="admin-skel-detail-sections">
                @foreach ([
                    ['Biến động số dư', 1, 3, 3, [['Số dư trước giao dịch'], ['Biến động'], ['Số dư sau giao dịch']]],
                    ['Bản ghi sổ cái bất biến', 1, 2, 3, [['Mã giao dịch'], ['Thời gian ghi nhận'], ['Thành viên'], ['Loại nghiệp vụ'], ['Loại ví'], ['Người thực hiện'], ['Chứng từ tham chiếu'], ['Ghi chú / Lý do', 2]]],
                ] as [$heading, $cols, $sm, $lg, $entries])
                    <x-filament::section>
                        <x-slot name="heading"><span class="admin-skel-ink">{{ $heading }}</span></x-slot>
                        <div class="admin-skel-infolist-grid" style="--entry-cols:{{ $cols }};--entry-cols-sm:{{ $sm }};--entry-cols-lg:{{ $lg }}">
                            @foreach ($entries as $entry)
                                <div @class(['fi-in-entry', 'admin-skel-entry-span' => isset($entry[1])])>
                                    <div class="fi-in-entry-label-col"><div class="fi-in-entry-label-ctn"><div class="fi-in-entry-label"><span class="admin-skel-ink">{{ $entry[0] }}</span></div></div></div>
                                    <div class="fi-in-entry-content-col"><div class="fi-in-entry-content-ctn"><div class="fi-in-entry-content"><div class="fi-in-text-item fi-size-sm fi-in-text fi-wrapped"><span class="admin-skel-detail-value"></span></div></div></div></div>
                                </div>
                            @endforeach
                        </div>
                    </x-filament::section>
                @endforeach
            </div>
        </div>

        {{-- Cash back evidence starts with real group amounts, a product shell and
             conditional source metadata. Unknown product and flag counts stay unknown. --}}
        <div data-archetype="cashback-detail" class="admin-skel-stack admin-skel-native-detail fi-resource-view-record-page fi-resource-cashback-orders" aria-hidden="true" inert>
            <header class="fi-header fi-header-has-subheading">
                <div>
                    <h1 class="fi-header-heading"><span class="admin-skel-ink">Đơn hoàn tiền · </span><span class="admin-skel-detail-id" style="width:12ch"></span></h1>
                    <p class="fi-header-subheading"><span class="admin-skel-ink">Trạng thái đơn · Thông tin hoàn tiền</span></p>
                </div>
            </header>
            <div class="admin-skel-detail-sections">
                <x-filament::section>
                    <x-slot name="heading"><span class="admin-skel-ink">Đối soát tiền hoàn</span></x-slot>
                    <x-slot name="description"><span class="admin-skel-ink">… dòng sản phẩm · Tổng theo đơn và người nhận</span></x-slot>
                    <div class="admin-skel-infolist-grid" style="--entry-cols:2;--entry-cols-sm:2;--entry-cols-lg:4">
                        @foreach ([
                            ['Thành viên', null], ['Tổng tiền hoàn', null], ['Đã cộng ví', null], ['Còn chờ', null],
                            ['Cần xác minh người nhận', 'review'], ['Có truy thu', 'clawback'],
                        ] as [$label, $condition])
                            <div class="fi-in-entry" @if ($condition) data-skel-cashback-condition="{{ $condition }}" hidden @endif>
                                <div class="fi-in-entry-label-col"><div class="fi-in-entry-label-ctn"><div class="fi-in-entry-label"><span class="admin-skel-ink">{{ $label }}</span></div></div></div>
                                <div class="fi-in-entry-content-col"><div class="fi-in-entry-content-ctn"><div class="fi-in-entry-content"><div class="fi-in-text-item fi-size-sm fi-in-text fi-wrapped"><span class="admin-skel-detail-value"></span></div></div></div></div>
                            </div>
                        @endforeach
                    </div>
                </x-filament::section>
                <x-filament::section>
                    <x-slot name="heading"><span class="admin-skel-ink">Sản phẩm trong đơn</span></x-slot>
                    <x-slot name="description"><span class="admin-skel-ink">Đối chiếu trạng thái và tiền hoàn của từng sản phẩm.</span></x-slot>
                    <div class="cashback-order-group-items" data-skel-cashback-products>
                        <div class="cashback-order-group-item">
                            <span class="cashback-order-group-item__thumb admin-shimmer"></span>
                            <div class="cashback-order-group-item__body">
                                <strong class="cashback-order-group-item__name"><span class="admin-skel-detail-value" style="width: min(18ch, 100%)"></span></strong>
                                <div class="cashback-order-group-item__meta"><span class="admin-skel-ink">Số lượng:</span><span class="admin-skel-report-small"></span><span class="admin-skel-ink">Trạng thái đơn</span></div>
                                <div class="cashback-order-group-item__metrics"><span><span class="admin-skel-ink">Tiền hoàn:</span> <span class="admin-skel-report-small"></span></span><span><span class="admin-skel-ink">Đã cộng ví:</span> <span class="admin-skel-report-small"></span></span></div>
                                <div class="cashback-order-group-item__certainty"><span class="admin-skel-ink">Xác nhận hoa hồng:</span> <span class="admin-skel-detail-value"></span></div>
                                <details class="cashback-order-group-item__breakdown"><summary tabindex="-1"><x-filament::icon icon="heroicon-o-chevron-right" class="cashback-order-group-item__indicator"/><span class="admin-skel-ink">Chi tiết hoa hồng</span></summary></details>
                            </div>
                        </div>
                    </div>
                </x-filament::section>
                <section class="fi-section fi-section-has-header">
                    <header class="fi-section-header">
                        <div class="fi-section-header-content fi-section-header-content-has-heading">
                            <div class="fi-section-header-text-ctn"><h2 class="fi-section-header-heading"><span class="admin-skel-ink">Nguồn ghi nhận và mã theo dõi</span></h2></div>
                        </div>
                        <span class="admin-skel-icon"></span>
                    </header>
                </section>
                <div class="admin-skel-detail-paired">
                    @foreach ([
                        ['Dòng sản phẩm đang xem', 'Chi tiết Shopee của bản ghi', ['Mã đơn hàng','Mã sản phẩm (Item ID)','Mã phân loại (Model ID)']],
                        ['Kế toán dòng sản phẩm', null, ['Hoa hồng gộp','Hoa hồng ròng','Tỷ lệ hoàn đã khóa']],
                    ] as [$heading,$description,$entries])
                        <x-filament::section>
                            <x-slot name="heading"><span class="admin-skel-ink">{{ $heading }}</span></x-slot>
                            @if ($description)
                                <x-slot name="description"><span class="admin-skel-ink">{{ $description }}</span></x-slot>
                            @endif
                            <div class="admin-skel-infolist-grid" style="--entry-cols:1;--entry-cols-sm:2;--entry-cols-lg:3">
                                @foreach ($entries as $label)
                                    <div class="fi-in-entry">
                                        <div class="fi-in-entry-label-col"><div class="fi-in-entry-label-ctn"><div class="fi-in-entry-label"><span class="admin-skel-ink">{{ $label }}</span></div></div></div>
                                        <div class="fi-in-entry-content-col"><div class="fi-in-entry-content-ctn"><div class="fi-in-entry-content"><div class="fi-in-text-item fi-size-sm fi-in-text fi-wrapped"><span class="admin-skel-detail-value"></span></div></div></div></div>
                                    </div>
                                @endforeach
                            </div>
                        </x-filament::section>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Audit comparison is always first. Cold record contents are unknown, so
             the waiting card does not claim a number or kind of field changes. --}}
        <div data-archetype="audit-detail" class="admin-skel-stack admin-skel-native-detail" aria-hidden="true" inert>
            <header class="fi-header fi-header-has-subheading">
                <div>
                    <h1 class="fi-header-heading"><span class="admin-skel-ink">Nhật ký quản trị · </span><span class="admin-skel-detail-id" style="width:4ch"></span></h1>
                    <p class="fi-header-subheading"><span class="admin-skel-ink">Hành động và thời gian ghi nhận</span></p>
                </div>
            </header>
            <div class="admin-skel-detail-paired">
                <x-filament::section>
                    <x-slot name="heading"><span class="admin-skel-ink">So sánh thay đổi</span></x-slot>
                    <div class="admin-audit-comparison">
                        <p class="admin-audit-comparison__summary"><span class="admin-skel-detail-value" style="width:min(85%,20rem)"></span></p>
                        <div class="admin-skel-stack admin-skel-sheet admin-skel-card-pad">
                            <span class="admin-shimmer" style="width:40%;height:.9rem"></span>
                            <span class="admin-shimmer" style="width:85%;height:.85rem"></span>
                            <span class="admin-shimmer" style="width:68%;height:.85rem"></span>
                        </div>
                    </div>
                </x-filament::section>
                <x-filament::section>
                    <x-slot name="heading"><span class="admin-skel-ink">Thông tin bản ghi</span></x-slot>
                    <div class="admin-skel-infolist-grid" style="--entry-cols:1;--entry-cols-sm:2;--entry-cols-lg:3">
                        @foreach (['Mã nhật ký','Thời gian ghi nhận','Quản trị viên thực hiện','Hành động','Đối tượng tác động','Địa chỉ IP','Lý do / Ghi chú','User-Agent'] as $label)
                            <div @class(['fi-in-entry', 'admin-skel-field-full' => $loop->index >= 6])>
                                <div class="fi-in-entry-label-col"><div class="fi-in-entry-label-ctn"><div class="fi-in-entry-label"><span class="admin-skel-ink">{{ $label }}</span></div></div></div>
                                <div class="fi-in-entry-content-col"><div class="fi-in-entry-content-ctn"><div class="fi-in-entry-content"><div class="fi-in-text-item fi-size-sm fi-in-text fi-wrapped"><span class="admin-skel-detail-value"></span></div></div></div></div>
                            </div>
                        @endforeach
                    </div>
                </x-filament::section>
            </div>
        </div>

        {{-- 3b. Withdrawal Detail (/admin/withdrawals/{id} — R3 safe verification order) --}}
        <div data-archetype="withdrawal-detail" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 17rem; height: 1.75rem;"></div>
                    <div class="admin-shimmer" style="width: 11rem; height: 0.86rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 11rem; height: 1rem;"></div>
                <div class="admin-skel-kv-grid">
                    @for ($f = 0; $f < 3; $f++)
                        <div class="admin-skel-kv-item">
                            <div class="admin-shimmer" style="width: 44%; height: 0.76rem;"></div>
                            <div class="admin-shimmer" style="width: 72%; height: 0.98rem;"></div>
                        </div>
                    @endfor
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12.5rem; height: 1rem;"></div>
                <div class="admin-skel-kv-grid">
                    @for ($f = 0; $f < 3; $f++)
                        <div class="admin-skel-kv-item">
                            <div class="admin-shimmer" style="width: 48%; height: 0.76rem;"></div>
                            <div class="admin-shimmer" style="width: 78%; height: 0.98rem;"></div>
                        </div>
                    @endfor
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 11.5rem; height: 1rem;"></div>
                <div class="admin-skel-amounts-grid">
                    @for ($a = 0; $a < 3; $a++)
                        <div class="admin-skel-kv-item">
                            <div class="admin-shimmer" style="width: 54%; height: 0.78rem;"></div>
                            <div class="admin-shimmer" style="width: 68%; height: 1.25rem;"></div>
                        </div>
                    @endfor
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 13rem; height: 1rem;"></div>
                <div class="admin-skel-vietqr-grid">
                    <div class="admin-skel-stack">
                        <div class="admin-shimmer" style="width: 82%; height: 0.92rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 0.92rem;"></div>
                        <div class="admin-shimmer" style="width: 74%; height: 0.92rem;"></div>
                    </div>
                    <div class="admin-shimmer admin-skel-qr-box"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-decision-bar">
                <div class="admin-shimmer" style="width: 10.5rem; height: 2.35rem;"></div>
                <div class="admin-shimmer" style="width: 11.5rem; height: 2.35rem;"></div>
            </div>
        </div>

        {{-- 3c. Form (Resource /create, /{id}/edit) --}}
        <div data-archetype="form" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 16rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 7.5rem; height: 2.2rem;"></div>
                </div>
            </div>
            @for ($s = 0; $s < 2; $s++)
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                    <div class="admin-skel-head-copy">
                        <div class="admin-shimmer" style="width: 13rem; height: 1.05rem;"></div>
                        <div class="admin-shimmer" style="width: min(26rem, 85%); height: 0.8rem;"></div>
                    </div>
                    <div class="admin-skel-form-grid">
                        @for ($f = 0; $f < 4; $f++)
                            <div class="admin-skel-field">
                                <div class="admin-shimmer" style="width: 44%; height: 0.82rem;"></div>
                                <div class="admin-shimmer" style="width: 100%; height: 2.35rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
            @endfor
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-sticky-bar">
                <div class="admin-shimmer admin-shimmer--pill" style="width: 10.5rem; height: 1.45rem;"></div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 6.5rem; height: 2.25rem;"></div>
                    <div class="admin-shimmer" style="width: 8.5rem; height: 2.25rem;"></div>
                </div>
            </div>
        </div>

        {{-- Cold CreateMission profile: presentation-only schema morphology. Conditional
             reward inputs / operational proof are not inferred from fixture record data. --}}
        <div data-archetype="mission-create" class="admin-skel-stack admin-skel-mission" aria-hidden="true" inert>
            <div class="admin-skel-head">
                <div class="admin-skel-title"><span class="admin-page-title admin-skel-ink">Tạo nhiệm vụ</span></div>
            </div>
            <div class="admin-skel-mission-body">
                <div class="admin-skel-mission-grid">
                    @foreach ([
                        [
                            'Thông tin nhiệm vụ',
                            'Cấu hình các nhiệm vụ có mục tiêu rõ ràng để thúc đẩy thành viên liên kết Telegram, mua đơn đầu tiên hoặc mời bạn bè.',
                            2,
                            [
                                ['Tên nhiệm vụ', 'text', true, null],
                                ['Khóa định danh (key)', 'text', true, 'Chỉ dùng chữ thường không dấu, số, dấu gạch ngang hoặc gạch dưới.'],
                                ['Mô tả điều kiện & phần thưởng', 'textarea', false, null],
                            ],
                        ],
                        [
                            'Điều kiện hoàn thành & Chu kỳ', null, 3,
                            [
                                ['Loại nhiệm vụ', 'select', true, null, 2],
                                ['Mục tiêu số lượng', 'text', true, null],
                                ['Hoa hồng ròng tối thiểu (VNĐ)', 'money', true, null],
                                ['Chu kỳ nhận thưởng', 'select', true, null],
                                ['Thứ tự hiển thị', 'text', true, null],
                                ['Đang kích hoạt', 'toggle', false, null],
                            ],
                        ],
                        [
                            'Phần thưởng nhiệm vụ', null, 3,
                            [
                                ['Loại phần thưởng', 'select', true, null, 2],
                                ['Số tiền thưởng vào ví (VNĐ)', 'money', true, 'Tối đa 5.000.000đ mỗi lượt nhận và chịu giới hạn bởi ngân sách nhiệm vụ & khuyến mãi ngày.'],
                            ],
                        ],
                    ] as [$heading, $description, $columns, $fields])
                        <x-filament::section>
                            <x-slot name="heading"><span class="admin-skel-ink">{{ $heading }}</span></x-slot>
                            @if ($description)
                                <x-slot name="description"><span class="admin-skel-ink">{{ $description }}</span></x-slot>
                            @endif
                            <div class="admin-skel-mission-fields" style="--mission-field-columns: {{ $columns }}">
                                @foreach ($fields as $field)
                                    @php
                                        [$label, $type, $required, $hint] = $field;
                                        $span = $field[4] ?? null;
                                    @endphp
                                    <div @class([
                                        'fi-fo-field',
                                        'admin-skel-field-full' => $type === 'textarea',
                                        'fi-grid-col lg:fi-grid-col-span' => $span !== null,
                                    ]) @if ($span !== null) style="--col-span-default: span 1 / span 1; --col-span-lg: span {{ $span }} / span {{ $span }};" @endif>
                                        <div class="fi-fo-field-label-col"><div class="fi-fo-field-label-ctn">
                                            <span class="fi-fo-field-label"><span class="fi-fo-field-label-content admin-skel-ink">{{ $label }}@if ($required)<sup class="fi-fo-field-label-required-mark" aria-hidden="true">*</sup>@endif</span></span>
                                        </div></div>
                                        <div class="fi-fo-field-content-col">
                                            @switch($type)
                                                @case('textarea')
                                                    <div class="fi-fo-textarea fi-input-wrp admin-shimmer"><div class="fi-input-wrp-content-ctn"><div><textarea rows="3" readonly tabindex="-1"></textarea></div></div></div>
                                                    @break
                                                @case('select')
                                                    <div class="fi-fo-select fi-fo-select-native fi-input-wrp admin-shimmer"><div class="fi-input-wrp-content-ctn"><select class="fi-select-input" tabindex="-1"><option></option></select></div></div>
                                                    @break
                                                @case('toggle')
                                                    <span class="admin-shimmer admin-skel-mission-toggle"></span>
                                                    @break
                                                @default
                                                    <div class="fi-fo-text-input fi-input-wrp admin-shimmer">
                                                        <div class="fi-input-wrp-content-ctn"><input class="fi-input" readonly tabindex="-1"></div>
                                                        @if ($type === 'money')<div class="fi-input-wrp-suffix fi-input-wrp-suffix-has-label"><span class="fi-input-wrp-label admin-skel-ink">đ</span></div>@endif
                                                    </div>
                                            @endswitch
                                            @if ($hint)
                                                <div class="fi-sc fi-inline fi-sc-has-gap fi-sc-dense"><div><div class="fi-sc-component"><span class="fi-sc-text admin-skel-ink">{{ $hint }}</span></div></div></div>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </x-filament::section>
                    @endforeach
                </div>
                <div class="fi-fo-field" data-skel-mission-proof hidden>
                    <div class="fi-fo-field-label-col"><div class="fi-fo-field-label-ctn"><span class="fi-fo-field-label"><span class="fi-fo-field-label-content admin-skel-ink">Mật khẩu quản trị hiện tại<sup class="fi-fo-field-label-required-mark" aria-hidden="true">*</sup></span></span></div></div>
                    <div class="fi-fo-field-content-col"><div class="fi-fo-text-input fi-input-wrp admin-shimmer"><div class="fi-input-wrp-content-ctn"><input class="fi-input" readonly tabindex="-1"></div></div></div>
                </div>
                <div class="fi-ac fi-align-start">
                    @foreach (['Tạo', 'Tạo & tạo thêm', 'Hủy thao tác'] as $label)
                        <x-filament::button tag="span" color="gray"><span class="admin-skel-ink">{{ $label }}</span></x-filament::button>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Known task-led form families. Presentation metadata mirrors the static schemas
             only; dynamic limits, record values and step-up proof are never fetched here. --}}
        @php
            $nativeFormProfiles = [
                'promo-form' => [
                    'slug' => 'promo-codes',
                    'title' => ['Tạo mã khuyến mãi', 'Sửa mã khuyến mãi'],
                    'columns' => 2,
                    'sections' => [
                        [
                            'Nhận diện chương trình', 'Mã thành viên nhập khi đổi ưu đãi và tên hiển thị của chương trình.', 2,
                            [
                                ['Mã khuyến mãi', 'text', true, '3–32 ký tự: chữ không dấu, số, _ hoặc -. Mã tự chuyển thành chữ hoa.'],
                                ['Tên chương trình', 'text', true],
                                ['Mô tả ngắn', 'textarea', false, null, 'full'],
                            ],
                        ],
                        [
                            'Phần thưởng và ngân sách', null, 2,
                            [
                                ['Loại phần thưởng', 'select', true],
                                ['Phần trăm tăng hoàn tiền (%)', 'text', true, 'Nhập tối đa 30%. Trần hệ thống: +…%; dư địa: +…%.', null, '%'],
                                ['Trần ưu đãi mỗi lượt', 'text', false, 'Áp dụng cho vé tăng hoàn hoặc mã giảm giá VIP. Để trống nếu dùng mặc định.', null, 'đ'],
                                ['Hoa hồng ròng tối thiểu', 'text', true, null, null, 'đ'],
                                ['Hạn dùng vé tăng hoàn', 'text', true, null, null, 'giờ', 'promo-ticket'],
                                ['Ngân sách riêng của mã', 'text', false, 'Để trống để dùng ngân sách khuyến mãi chung.', null, 'đ'],
                            ],
                        ],
                        [
                            'Đối tượng và lượt dùng', null, 2,
                            [
                                ['Tổng lượt dùng tối đa', 'text', false, 'Để trống nếu không giới hạn tổng lượt.'],
                                ['Số lượt tối đa / thành viên', 'text', true],
                                ['Chỉ người chưa có đơn hoàn', 'toggle', false],
                                ['Chỉ thành viên VIP', 'toggle', false],
                            ],
                        ],
                        [
                            'Lịch áp dụng', 'Mã chỉ có hiệu lực khi đang bật và trong thời gian áp dụng.', 2,
                            [
                                ['Bắt đầu áp dụng', 'datetime', false],
                                ['Kết thúc áp dụng', 'datetime', false],
                                ['Đang kích hoạt', 'toggle', false],
                            ],
                        ],
                    ],
                ],
                'flash-form' => [
                    'slug' => 'flash-campaigns',
                    'title' => ['Tạo chiến dịch Flash Boost', 'Sửa chiến dịch Flash Boost'],
                    'columns' => 2,
                    'sections' => [
                        [
                            'Nội dung trên trang săn deal', 'Tiêu đề, nhãn và liên kết thành viên nhìn thấy khi chiến dịch đang chạy.', 2,
                            [
                                ['Tiêu đề chiến dịch', 'text', true],
                                ['Mã định danh (slug)', 'text', true],
                                ['Mô tả ngắn hiển thị dưới tiêu đề', 'text', false, null, 'full'],
                                ['Nhãn nổi bật', 'text', false],
                                ['Ngành hàng mục tiêu (tùy chọn)', 'text', false],
                                ['Đường dẫn nút hành động (CTA URL)', 'text', false, null, 'full'],
                            ],
                        ],
                        [
                            'Phần thưởng và ngân sách', null, 2,
                            [
                                ['Tăng tỷ lệ hoàn tiền', 'text', true, 'Nhập tối đa 30%. Trần hệ thống: +…%. Sau hoàn gốc …% và biên tối thiểu …%, còn +…%.', null, '%'],
                                ['Thưởng tối đa mỗi đơn', 'text', true, null, null, 'đ'],
                                ['Giá trị đơn tối thiểu', 'text', true, null, null, 'đ'],
                                ['Giới hạn số suất áp dụng', 'text', false, 'Để trống nếu không giới hạn số suất.'],
                                ['Ngân sách tối đa chiến dịch', 'text', false, 'Để trống để dùng ngân sách khuyến mãi chung.', null, 'đ'],
                            ],
                        ],
                        [
                            'Khung giờ áp dụng', 'Chỉ cộng thưởng cho đơn đặt trong khung giờ này khi chiến dịch đang bật.', 2,
                            [
                                ['Bắt đầu', 'datetime', true],
                                ['Kết thúc', 'datetime', true],
                                ['Đang kích hoạt', 'toggle', false],
                            ],
                        ],
                    ],
                ],
                'settings-security-pane' => [
                    'slug' => null,
                    'title' => null,
                    'columns' => 1,
                    'sections' => [
                        [
                            'Xác minh giao dịch thành viên', 'Giữ ít nhất một kênh để thành viên xác minh khi rút tiền hoặc đổi tài khoản nhận.', 2,
                            [
                                ['Xác minh qua Google', 'toggle', false, 'Thành viên xác minh lại bằng tài khoản Google đã liên kết.'],
                                ['Xác minh qua Telegram OTP', 'toggle', false, 'Gửi mã OTP một lần qua Bot Telegram tới tài khoản đã liên kết.'],
                            ],
                        ],
                        [
                            'Quyền truy cập của thành viên', 'Chọn thao tác cần xác minh và thời hạn duy trì phiên.', 2,
                            [
                                ['Yêu cầu xác minh lại khi sửa ngân hàng', 'toggle', false, 'Khi bật, thành viên phải xác minh danh tính trước khi thay đổi tài khoản nhận tiền (hiệu lực 5 phút).'],
                                ['Chỉ cho tài khoản đã xác minh giao dịch', 'toggle', false, 'Chỉ cho phép các tài khoản đã liên kết/xác minh thực hiện thao tác tài chính.'],
                                ['Thời gian duy trì đăng nhập', 'text', true, '43.200 phút = 30 ngày. Áp dụng từ lần tải trang kế tiếp (ưu tiên hơn .env).', null, 'phút'],
                                ['Mốc phản hồi yêu cầu quyền riêng tư', 'text', false, 'Số ngày mục tiêu nội bộ để phản hồi yêu cầu dữ liệu/khiếu nại trước khi cảnh báo quá hạn. Mặc định: 2 ngày.', null, 'ngày'],
                            ],
                        ],
                        [
                            'Bảo vệ thao tác quản trị', 'Áp dụng khi lưu cấu hình, duyệt rút tiền, chốt kỳ hoặc điều chỉnh ví.', 2,
                            [
                                ['Bắt buộc nhập lại mật khẩu khi thao tác nhạy cảm', 'toggle', false, 'Mặc định bật. Tắt sẽ bỏ lớp xác nhận mật khẩu cho các thao tác trên; chỉ dùng tạm thời khi khẩn cấp.', 'full'],
                                ['Ghi nhớ lần xác thực gần nhất', 'text', false, 'Khoảng thời gian không cần nhập lại mật khẩu cho các thao tác tiền tệ liên tiếp. Mặc định: 10 phút.', null, 'phút'],
                                ['Số lần nhập sai mật khẩu trước khi khóa', 'text', false, 'Vượt ngưỡng này tài khoản quản trị sẽ tạm bị giới hạn thử lại. Mặc định: 5 lần.', null, 'lần'],
                                ['Thời gian tạm khóa khi nhập sai nhiều lần', 'text', false, 'Thời gian chờ trước khi được xác thực mật khẩu lại. Mặc định: 15 phút.', null, 'phút'],
                            ],
                        ],
                        [
                            'Thông báo quản trị', 'Chọn sự kiện xuất hiện ở chuông thông báo và chu kỳ làm mới.', 2,
                            [
                                ['Làm mới chuông thông báo', 'text', false, 'Khoảng thời gian tự động làm mới hộp thông báo ở góc trên phải. Mặc định: 60 giây.', null, 'giây'],
                                ['Thành viên mới đăng ký', 'toggle', false, 'Tạo thông báo trên chuông Admin mỗi khi có tài khoản mới.'],
                                ['Tiến trình nền thất bại', 'toggle', false, 'Cảnh báo ngay trên chuông Admin nếu tác vụ hàng đợi (queue job) thất bại.'],
                            ],
                        ],
                    ],
                ],
            ];
        @endphp
        @foreach ($nativeFormProfiles as $archetype => $profile)
            <div data-archetype="{{ $archetype }}" @class(['admin-skel-stack admin-skel-mission admin-skel-native-form', 'admin-skel-native-settings shopee-admin-settings' => $profile['slug'] === null]) aria-hidden="true" inert>
                @if ($profile['slug'] !== null)
                    <div class="admin-skel-head">
                        <div class="admin-skel-title">
                            <span class="admin-page-title admin-skel-ink" data-skel-form-mode="create">{{ $profile['title'][0] }}</span>
                            <span class="admin-page-title admin-skel-ink" data-skel-form-mode="edit" hidden>{{ $profile['title'][1] }}</span>
                        </div>
                        <div class="admin-skel-head-actions" data-skel-form-mode="edit" hidden>
                            <x-filament::button tag="span" color="gray" icon="heroicon-o-ellipsis-horizontal"><span class="admin-skel-ink">Tùy chọn</span></x-filament::button>
                        </div>
                    </div>
                @else
                    <div class="shopee-settings-jump"><select tabindex="-1"><option></option></select></div>
                @endif
                <div @class(['admin-skel-mission-body', 'shopee-admin-settings__form' => $profile['slug'] === null])>
                    <div class="admin-skel-mission-grid" style="--admin-skel-native-columns: {{ $profile['columns'] }}">
                        @foreach ($profile['sections'] as [$heading, $description, $columns, $fields])
                            <x-filament::section>
                                <x-slot name="heading"><span class="admin-skel-ink">{{ $heading }}</span></x-slot>
                                @if ($description)
                                    <x-slot name="description"><span class="admin-skel-ink">{{ $description }}</span></x-slot>
                                @endif
                                <div class="admin-skel-mission-fields" style="--mission-field-columns: {{ $columns }}">
                                    @foreach ($fields as $field)
                                        @php
                                            [$label, $type, $required] = $field;
                                            $hint = $field[3] ?? null;
                                            $span = $field[4] ?? null;
                                            $suffix = $field[5] ?? null;
                                            $conditional = $field[6] ?? null;
                                        @endphp
                                        <div @class(['fi-fo-field', 'admin-skel-field-full' => $span === 'full']) @if ($conditional) data-skel-field-condition="{{ $conditional }}" @endif @if ($profile['slug'] === 'promo-codes' && str_starts_with($label, 'Phần trăm tăng hoàn')) data-skel-variable-reward @endif>
                                            <div class="fi-fo-field-label-col">
                                                <div class="fi-fo-field-label-ctn">
                                                    <span class="fi-fo-field-label"><span class="fi-fo-field-label-content admin-skel-ink">{{ $label }}@if ($required)<sup class="fi-fo-field-label-required-mark" aria-hidden="true">*</sup>@endif</span></span>
                                                </div>
                                            </div>
                                            <div class="fi-fo-field-content-col">
                                                @switch($type)
                                                    @case('textarea')
                                                        <div class="fi-fo-textarea fi-input-wrp admin-shimmer"><div class="fi-input-wrp-content-ctn"><div><textarea rows="3" readonly tabindex="-1"></textarea></div></div></div>
                                                        @break
                                                    @case('select')
                                                        <div class="fi-fo-select fi-fo-select-native fi-input-wrp admin-shimmer"><div class="fi-input-wrp-content-ctn"><select class="fi-select-input" tabindex="-1"><option></option></select></div></div>
                                                        @break
                                                    @case('toggle')
                                                        <span class="admin-shimmer admin-skel-mission-toggle"></span>
                                                        @break
                                                    @default
                                                        <div @class(['fi-input-wrp admin-shimmer', 'fi-fo-date-time-picker' => $type === 'datetime', 'fi-fo-text-input' => $type !== 'datetime'])>
                                                            <div class="fi-input-wrp-content-ctn"><input class="fi-input" type="{{ $type === 'datetime' ? 'datetime-local' : 'text' }}" readonly tabindex="-1"></div>
                                                            @if ($suffix)
                                                                <div class="fi-input-wrp-suffix fi-input-wrp-suffix-has-label"><span class="fi-input-wrp-label admin-skel-ink">{{ $suffix }}</span></div>
                                                            @endif
                                                        </div>
                                                @endswitch
                                                @if ($hint)
                                                    <div class="fi-sc fi-inline fi-sc-has-gap fi-sc-dense"><div><div class="fi-sc-component"><span class="fi-sc-text admin-skel-ink">{{ $hint }}</span></div></div></div>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </x-filament::section>
                        @endforeach
                    </div>
                    @if ($profile['slug'] !== null)
                        <div class="fi-fo-field" data-skel-resource-proof hidden>
                            <div class="fi-fo-field-label-col"><div class="fi-fo-field-label-ctn"><span class="fi-fo-field-label"><span class="fi-fo-field-label-content admin-skel-ink">Mật khẩu quản trị hiện tại<sup class="fi-fo-field-label-required-mark" aria-hidden="true">*</sup></span></span></div></div>
                            <div class="fi-fo-field-content-col"><div class="fi-fo-text-input fi-input-wrp admin-shimmer"><div class="fi-input-wrp-content-ctn"><input class="fi-input" readonly tabindex="-1"></div></div></div>
                        </div>
                        @foreach (['create' => ['Tạo','Tạo & tạo thêm','Hủy thao tác'], 'edit' => ['Lưu thay đổi','Hủy thao tác']] as $mode => $labels)
                            <div class="fi-ac fi-align-start" data-skel-form-mode="{{ $mode }}" @if ($mode === 'edit') hidden @endif>
                                @foreach ($labels as $label)
                                    <x-filament::button tag="span" color="gray"><span class="admin-skel-ink">{{ $label }}</span></x-filament::button>
                                @endforeach
                            </div>
                        @endforeach
                    @else
                        <div class="shopee-admin-settings__actions" data-settings-command>
                            <div class="shopee-admin-settings__actions-left">
                                <x-filament::button tag="span" color="gray" size="sm" outlined icon="heroicon-o-arrow-uturn-left"><span class="admin-skel-ink">Khôi phục mặc định mục này</span></x-filament::button>
                            </div>
                            <div class="shopee-admin-settings__actions-right">
                                <span class="shopee-admin-settings__saved-pill admin-skel-ink">
                                    <span class="settings-save-status-full">Đang hiển thị cấu hình hiện tại</span>
                                    <span class="settings-save-status-short">Đang dùng</span>
                                </span>
                                <x-filament::button tag="span" color="gray" size="lg" icon="heroicon-o-check-circle" :loading-indicator="false">
                                    <span class="admin-btn-inline">
                                        <span class="admin-btn-inline__label admin-skel-ink">Lưu cài đặt</span>
                                        <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                    </span>
                                </x-filament::button>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        @endforeach

        {{-- Personal preferences do not use the system settings navigation: their live
             preview is a right rail on desktop and precedes the form on mobile. --}}
        <div data-archetype="admin-settings" class="admin-skel-stack admin-settings admin-skel-preferences" aria-hidden="true" inert>
            <div class="admin-skel-head admin-page-head admin-settings-head">
                <div class="admin-page-head__main">
                    <div class="admin-page-title"><span class="admin-skel-ink">Cài đặt admin</span></div>
                    <div class="admin-page-meta"><span class="admin-skel-ink">Các tùy chọn chỉ áp dụng trên trình duyệt này.</span></div>
                </div>
            </div>
            <div class="admin-formgrid">
                <div class="admin-settingsarea"><div>
                    @foreach ([
                        'Giao diện' => [
                            ['Chế độ', 'Tự đổi theo thiết bị khi chọn Theo máy.', 'segment', ['Sáng', 'Tối', 'Theo máy']],
                            ['Cỡ chữ chính', 'Từ 13 đến 20 px.', 'size', []],
                            ['Phông chữ', null, 'select', ['Inter Variable']],
                            ['Khoảng cách', 'Điều chỉnh hàng bảng và biểu mẫu.', 'segment', ['Gọn', 'Tiêu chuẩn', 'Thoáng']],
                            ['Màu nhấn', 'Áp dụng cho nút và liên kết.', 'swatches', ['Xanh dương', 'Chàm', 'Cam đất']],
                        ],
                        'Điều hướng' => [
                            ['Thanh bên', 'Dành cho màn hình máy tính.', 'segment', ['Mở rộng', 'Thu gọn']],
                            ['Nhóm menu', null, 'segment', ['Ghi nhớ', 'Mở tất cả']],
                            ['Trang mở đầu', 'Khi bắt đầu phiên quản trị mới.', 'select', ['Tổng quan']],
                        ],
                        'Bảng dữ liệu' => [
                            ['Số dòng mỗi trang', 'Áp dụng khi mở một bảng mới.', 'select', ['Số dòng']],
                            ['Cột hiển thị', 'Chọn Cột tại từng bảng để ẩn, hiện hoặc đặt lại.', 'hint', []],
                        ],
                    ] as $group => $fields)
                        <section><h2><span class="admin-skel-ink">{{ $group }}</span></h2>
                            @foreach ($fields as [$field, $hint, $control, $labels])
                                <div class="admin-setting">
                                    <div class="admin-setting__desc"><b><span class="admin-skel-ink">{{ $field }}</span></b>@if ($hint)<p><span class="admin-skel-ink">{{ $hint }}</span></p>@endif</div>
                                    @switch($control)
                                        @case('segment')
                                            <div class="admin-segment">@foreach ($labels as $label)<button class="admin-seg-btn" type="button" tabindex="-1"><span class="admin-skel-ink">{{ $label }}</span></button>@endforeach</div>
                                            @break
                                        @case('swatches')
                                            <div class="admin-swatches">@foreach ($labels as $label)<button class="admin-swatch" type="button" tabindex="-1"><i class="admin-skel-icon"></i><span class="admin-skel-ink">{{ $label }}</span></button>@endforeach</div>
                                            @break
                                        @case('size')
                                            <div class="admin-sizes"><button class="admin-ico-btn" type="button" tabindex="-1"><i class="admin-skel-icon"></i></button><span class="admin-skel-ink">00 px</span><button class="admin-ico-btn" type="button" tabindex="-1"><i class="admin-skel-icon"></i></button></div>
                                            @break
                                        @case('select')
                                            <select class="admin-select admin-skel-select" tabindex="-1"><option>{{ $labels[0] }}</option></select>
                                            @break
                                        @default
                                            <span class="admin-small admin-skel-ink">Mở Cột tại từng bảng để ẩn, hiện hoặc đặt lại.</span>
                                    @endswitch
                                </div>
                            @endforeach
                        </section>
                    @endforeach
                </div></div>
                <aside class="admin-preview">
                    <h2><span class="admin-skel-ink">Xem trước</span></h2>
                    <div class="admin-sheet admin-previewbox">
                        <div><h3><span class="admin-skel-ink">Lệnh rút tiền</span></h3><div class="admin-small"><span class="admin-skel-ink">Mã lệnh và thông tin thành viên</span></div></div>
                        <div>
                            <div class="admin-example"><span class="admin-skel-ink">Trạng thái</span><span class="admin-dot"><span class="admin-skel-ink">Trạng thái</span></span></div>
                            <div class="admin-example"><span class="admin-skel-ink">Số tiền</span><strong class="admin-skel-ink">Số tiền</strong></div>
                        </div>
                        <div class="admin-small"><span class="admin-skel-ink">Tìm lệnh mẫu</span><div class="admin-input admin-skel-preview-input"><span class="admin-skel-ink">Mã lệnh</span></div></div>
                        <div class="between"><span class="admin-btn admin-btn--control"><span class="admin-skel-ink">Xem lệnh</span></span><span class="admin-jump admin-jump--inline"><span class="admin-skel-ink">Tất cả lệnh chờ</span></span></div>
                    </div>
                    <p class="admin-small admin-previewhint"><span class="admin-skel-ink">Mẫu dùng cùng cỡ chữ và màu với giao diện hiện tại.</span></p>
                </aside>
            </div>
        </div>

        {{-- 4b. System Settings Full (Navigating INTO /admin/manage-settings* from outside) --}}
        <div data-archetype="settings" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                    <div class="admin-shimmer" style="width: min(32rem, 88%); height: 0.88rem;"></div>
                </div>
            </div>
            <div class="admin-skel-settings-grid">
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-subnav">
                    @for ($g = 0; $g < 4; $g++)
                        <div class="admin-skel-subnav-group">
                            <div class="admin-shimmer" style="width: 60%; height: 0.75rem;"></div>
                            <div class="admin-shimmer" style="width: 92%; height: 2rem;"></div>
                            <div class="admin-shimmer" style="width: 85%; height: 2rem;"></div>
                        </div>
                    @endfor
                </div>
                <div class="admin-skel-stack">
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-status-banner">
                        <div class="admin-shimmer" style="width: 14rem; height: 0.95rem;"></div>
                        <div class="admin-shimmer" style="width: 78%; height: 0.8rem;"></div>
                    </div>
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                        <div class="admin-shimmer" style="width: 14rem; height: 1.05rem;"></div>
                        <div class="admin-skel-form-grid">
                            @for ($f = 0; $f < 4; $f++)
                                <div class="admin-skel-field">
                                    <div class="admin-shimmer" style="width: 48%; height: 0.82rem;"></div>
                                    <div class="admin-shimmer" style="width: 100%; height: 2.35rem;"></div>
                                    <div class="admin-shimmer" style="width: 74%; height: 0.72rem;"></div>
                                </div>
                            @endfor
                        </div>
                    </div>
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-sticky-bar">
                        <div class="admin-shimmer admin-shimmer--pill" style="width: 12rem; height: 1.65rem;"></div>
                        <div class="admin-shimmer" style="width: 9rem; height: 2.35rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 4c. System Settings Inner Pane ONLY (Navigating BETWEEN /admin/manage-settings/* sections) --}}
        <div data-archetype="settings-pane" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-status-banner">
                <div class="admin-shimmer" style="width: 14rem; height: 0.95rem;"></div>
                <div class="admin-shimmer" style="width: 76%; height: 0.8rem;"></div>
            </div>
            @for ($s = 0; $s < 2; $s++)
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                    <div class="admin-skel-head-copy">
                        <div class="admin-shimmer" style="width: 15rem; height: 1.05rem;"></div>
                        <div class="admin-shimmer" style="width: min(30rem, 85%); height: 0.8rem;"></div>
                    </div>
                    <div class="admin-skel-form-grid">
                        @for ($f = 0; $f < 4; $f++)
                            <div class="admin-skel-field">
                                <div class="admin-shimmer" style="width: 46%; height: 0.82rem;"></div>
                                <div class="admin-shimmer" style="width: 100%; height: 2.35rem;"></div>
                                <div class="admin-shimmer" style="width: 70%; height: 0.72rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
            @endfor
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-sticky-bar">
                <div class="admin-shimmer admin-shimmer--pill" style="width: 12rem; height: 1.65rem;"></div>
                <div class="admin-shimmer" style="width: 9rem; height: 2.35rem;"></div>
            </div>
        </div>

        {{-- Use the same Filament section structure and naturally wrapping, redacted text
             blocks as the API workspace; no query is run to create the waiting state. --}}
        <div data-archetype="shopee-api" class="admin-skel-stack admin-skel-api-page" aria-hidden="true" inert>
            <div class="admin-skel-head"><div class="admin-skel-title"><span class="admin-page-title admin-skel-ink">API &amp; Dữ liệu Shopee</span></div></div>
            <div class="space-y-6">
                <x-filament::section icon="heroicon-o-circle-stack">
                    <x-slot name="heading"><span class="admin-skel-ink">Kết nối tra cứu</span></x-slot>
                    <x-slot name="description"><span class="admin-skel-ink">Chọn tác vụ bên dưới. Hệ thống chỉ gọi Shopee khi bạn bấm nút trong từng tác vụ.</span></x-slot>
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="space-y-2">
                            <p class="text-sm font-medium"><span class="admin-skel-ink">Tài khoản kết nối</span></p>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-filament::badge color="gray" class="admin-skel-geometry-badge">Trạng thái Portal Cookie</x-filament::badge>
                                <x-filament::badge color="gray" class="admin-skel-geometry-badge">Trạng thái kết nối Worker</x-filament::badge>
                                <span class="text-xs admin-skel-ink">Kiểm tra lần trước: ngày/tháng/năm giờ:phút</span>
                            </div>
                            <p class="max-w-3xl text-xs leading-relaxed"><span class="admin-skel-ink">Mở Quản lý kết nối Shopee để kiểm tra phiên trước khi truy vấn.</span></p>
                        </div>
                        <x-filament::link tag="span" color="gray" icon="heroicon-o-arrow-right"><span class="admin-skel-ink">Quản lý kết nối Shopee</span></x-filament::link>
                    </div>
                </x-filament::section>
                <div class="alt-tabs" data-skel-api-tabs>@foreach (['Tra ưu đãi','Báo cáo','Bộ dữ liệu','Rút gọn link'] as $tab)<span class="alt-tab"><span class="admin-skel-ink">{{ $tab }}</span></span>@endforeach</div>
                <x-filament::section>
                    <x-slot name="heading"><span class="admin-skel-ink">Tra cứu ưu đãi</span></x-slot>
                    <x-slot name="description"><span class="admin-skel-ink">Chọn gian hàng, chiến dịch hoặc sản phẩm. Ưu đãi sản phẩm cần kết nối Worker.</span></x-slot>
                    <div class="alt-form">
                        <div class="alt-filter-grid">
                            @foreach (['Nhóm ưu đãi','Từ khóa','Shop ID (tùy chọn)','Trang','Số dòng / trang'] as $field)
                                <div class="alt-field"><span><span class="admin-skel-ink">{{ $field }}</span></span><input class="alt-input admin-shimmer" tabindex="-1" aria-hidden="true" readonly></div>
                            @endforeach
                        </div>
                        <x-filament::button tag="span" color="gray" icon="heroicon-o-magnifying-glass"><span class="admin-skel-ink">Tra cứu ưu đãi</span></x-filament::button>
                    </div>
                    <div class="mt-4 space-y-3"><p class="rounded-xl border border-dashed border-gray-300 p-4 text-sm dark:border-white/15"><span class="admin-skel-ink">Chưa có kết quả. Chọn nhóm ưu đãi, rồi bấm Tra cứu ưu đãi.</span></p></div>
                </x-filament::section>
            </div>
        </div>

        {{-- 6. Shopee Commission Check (/admin/shopee-commission-check) --}}
        <div data-archetype="commission-check" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 16rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-skel-list-row">
                    <div class="admin-skel-head-copy">
                        <div class="admin-shimmer" style="width: 11rem; height: 0.92rem;"></div>
                        <div class="admin-shimmer" style="width: 16rem; height: 0.78rem;"></div>
                    </div>
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 9rem; height: 1.4rem;"></div>
                </div>
                <div class="admin-skel-field">
                    <div class="admin-shimmer" style="width: 10rem; height: 0.85rem;"></div>
                    <div class="admin-shimmer" style="width: 100%; height: 2.45rem;"></div>
                </div>
                <div class="admin-shimmer" style="width: 10.5rem; height: 2.3rem;"></div>
                <div class="admin-skel-kv-grid">
                    <div class="admin-skel-kv-item">
                        <div class="admin-shimmer" style="width: 55%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 1.4rem;"></div>
                    </div>
                    <div class="admin-skel-kv-item">
                        <div class="admin-shimmer" style="width: 58%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 1.4rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 7. Analytics & Tools (compat fallback archetype) --}}
        <div data-archetype="analytics-tools" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs">
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 9.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
            </div>
            <div class="admin-skel-kpi-grid">
                @for ($i = 0; $i < 4; $i++)
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-kpi-card">
                        <div class="admin-shimmer" style="width: 60%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 1.5rem;"></div>
                        <div class="admin-shimmer" style="width: 75%; height: 0.75rem;"></div>
                    </div>
                @endfor
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 11rem;"></div>
            </div>
        </div>

        {{-- 8. Compact Card (/admin/gmail-smtp) --}}
        <div data-archetype="compact-card" class="admin-skel-stack admin-skel-compact-wrap" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 8rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 11rem; height: 1.05rem;"></div>
                    <div class="admin-shimmer" style="width: min(30rem, 90%); height: 0.82rem;"></div>
                </div>
                <div class="admin-skel-list-row">
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 7.5rem; height: 1.45rem;"></div>
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 10rem; height: 1.35rem;"></div>
                </div>
                <div class="admin-skel-field">
                    <div class="admin-shimmer" style="width: 9rem; height: 0.85rem;"></div>
                    <div class="admin-shimmer" style="width: 100%; height: 2.4rem;"></div>
                </div>
                <div class="admin-skel-field">
                    <div class="admin-shimmer" style="width: 8rem; height: 0.85rem;"></div>
                    <div class="admin-shimmer" style="width: 100%; height: 2.4rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 10.5rem; height: 2.3rem;"></div>
                </div>
            </div>
        </div>

        {{-- 9. Analytics (/admin/analytics) --}}
        {{-- Analytics cold navigation follows the real range -> trend -> seven metrics flow.
             Plot guides are decorative, never a fabricated curve or bar series. --}}
        <div data-archetype="analytics" data-analytics-report class="admin-skel-stack admin-skel-native-report" aria-hidden="true" inert>
            <header class="fi-header fi-header-has-subheading">
                <div>
                    <h1 class="fi-header-heading"><span class="admin-skel-ink">Thống kê tăng trưởng</span></h1>
                    <p class="fi-header-subheading"><span class="admin-skel-ink">Theo dõi lượt xem công khai, lượt tạo/mở link affiliate, đăng ký mới và tiền hoàn cộng ví theo khoảng thời gian.</span></p>
                </div>
            </header>
            <div class="shopee-admin-analytics">
                <x-filament::section>
                    <x-slot name="heading"><span class="admin-skel-ink">Khoảng thời gian</span></x-slot>
                    <div class="shopee-admin-analytics__range-form">
                        <div class="shopee-admin-analytics__presets">
                            @foreach (['Hôm nay', '7 ngày', '30 ngày', '90 ngày'] as $label)
                                <x-filament::button tag="span" :color="$loop->index === 1 ? 'primary' : 'gray'"><span class="admin-skel-ink">{{ $label }}</span></x-filament::button>
                            @endforeach
                        </div>
                        <div class="shopee-admin-analytics__range-fields">
                            @foreach (['Từ ngày', 'Đến ngày'] as $label)
                                <div class="grid gap-1 text-sm font-medium">
                                    <span class="admin-skel-ink">{{ $label }}</span>
                                    <div class="fi-input-wrp admin-shimmer"><div class="fi-input-wrp-content-ctn"><input class="fi-input" type="date" readonly tabindex="-1"></div></div>
                                </div>
                            @endforeach
                            <x-filament::button tag="span" color="primary"><span class="admin-skel-ink">Áp dụng</span></x-filament::button>
                            <x-filament::button tag="span" color="gray"><span class="admin-skel-ink">Xuất CSV</span></x-filament::button>
                        </div>
                    </div>
                    <p class="shopee-admin-analytics__note"><span class="admin-skel-ink">Múi giờ Việt Nam · </span><span class="admin-skel-report-date"></span><span class="admin-skel-ink"> đến </span><span class="admin-skel-report-date"></span><span class="admin-skel-ink"> · Bộ đếm nội bộ </span><strong class="admin-skel-ink">Trạng thái</strong><span class="admin-skel-ink"> · Cấu hình đo lường →</span></p>
                </x-filament::section>
                <x-filament::section>
                    <x-slot name="heading"><span class="admin-skel-ink">Xu hướng truy cập</span></x-slot>
                    <p class="shopee-admin-analytics__note"><span class="admin-skel-ink">Lượt xem và mở link là số lượt ước tính, không phải số khách duy nhất; không có dữ liệu lịch sử trước khi triển khai bộ đếm.</span></p>
                    <div>
                        <div class="admin-report-plot admin-skel-report-plot">
                            <div class="admin-report-plot__mobile-axis admin-skel-report-axis"></div>
                            <div class="admin-skel-report-guides" style="--plot-aspect:640 / 210"></div>
                        </div>
                        <div class="admin-operations__chart-readout" style="margin-bottom:0.4rem">
                            <span class="admin-skel-ink">Chạm, di chuột hoặc dùng phím mũi tên trên biểu đồ để xem chi tiết từng ngày</span>
                            <strong class="admin-skel-ink">Đỉnh ngày: …</strong>
                        </div>
                    </div>
                    <div class="shopee-admin-analytics__chart-caption">
                        <span class="admin-skel-report-date"></span>
                        <div class="shopee-admin-analytics__chart-legend">
                            @foreach (['Lượt xem','Mở link','Tạo link'] as $label)
                                <span><i class="admin-skel-report-swatch"></i><span class="admin-skel-ink">{{ $label }}</span></span>
                            @endforeach
                        </div>
                        <span class="admin-skel-report-date"></span>
                    </div>
                    <details class="shopee-admin-analytics__details"><summary tabindex="-1"><span class="admin-skel-ink">Xem bảng số liệu theo ngày</span></summary></details>
                </x-filament::section>
                <div class="shopee-admin-analytics__metrics">
                    @foreach (['Lượt xem công khai', 'Đăng ký mới', 'Link đã tạo', 'Lượt mở link quan sát được', 'Đơn ghi nhận lần đầu', 'Đơn được cộng ví lần đầu', 'Tiền đã cộng ví (VND)'] as $label)
                        <x-filament::section class="shopee-admin-analytics__metric">
                            <p class="shopee-admin-analytics__metric-label"><span class="admin-skel-ink">{{ $label }}</span></p>
                            <p class="shopee-admin-analytics__metric-value"><span class="admin-skel-report-value"></span></p>
                            <p class="shopee-admin-analytics__metric-previous"><span class="admin-skel-ink">Kỳ trước:</span> <span class="admin-skel-report-small"></span> <span class="admin-skel-report-small"></span></p>
                        </x-filament::section>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- 10. Executive Profit (/admin/executive-profit) --}}
        <div data-archetype="profit" data-profit-report class="admin-skel-stack admin-skel-native-report" aria-hidden="true" inert>
            <header class="fi-header fi-header-has-subheading">
                <div>
                    <h1 class="fi-header-heading"><span class="admin-skel-ink">Lợi nhuận &amp; Tăng trưởng</span></h1>
                    <p class="fi-header-subheading"><span class="admin-skel-ink">Báo cáo lãi lỗ ròng (P&amp;L), biên lợi nhuận nền tảng, dư nợ ví, ngân sách khuyến mãi, phễu hoàn tiền cốt lõi, phễu giới thiệu và bảng xếp hạng CTV sinh lời.</span></p>
                </div>
            </header>
            <div class="shopee-admin-analytics">
                <div class="shopee-admin-settings__status admin-skel-report-status">
                    <div class="shopee-admin-settings__status-header"><strong><span class="admin-skel-ink">Thông tin biên lợi nhuận ròng</span></strong><span class="shopee-admin-settings__time"><span class="admin-skel-ink">Mục tiêu · Ngưỡng cảnh báo</span></span></div>
                    <div><span class="admin-skel-ink">Thông tin doanh thu gộp, lợi nhuận ròng và ngưỡng biên lợi nhuận trong kỳ báo cáo.</span></div>
                </div>
                <x-filament::section>
                    <x-slot name="heading"><span class="admin-skel-ink">Kỳ báo cáo &amp; Xuất dữ liệu</span></x-slot>
                    <div class="shopee-admin-analytics__range-form">
                        <div class="shopee-admin-analytics__presets">
                            @foreach (['Hôm nay', '7 ngày', '14 ngày', '30 ngày', '90 ngày', 'Tháng này', 'Tùy chỉnh'] as $label)
                                <x-filament::button tag="span" :color="$loop->index === 3 ? 'primary' : 'gray'"><span class="admin-skel-ink">{{ $label }}</span></x-filament::button>
                            @endforeach
                        </div>
                        <div class="shopee-admin-analytics__range-fields">
                            @foreach (['Từ ngày', 'Đến ngày'] as $label)
                                <div class="grid gap-1 text-sm">
                                    <span class="admin-skel-ink">{{ $label }}</span>
                                    <div class="fi-input-wrp admin-shimmer"><div class="fi-input-wrp-content-ctn"><input class="fi-input" type="date" readonly tabindex="-1"></div></div>
                                </div>
                            @endforeach
                            <x-filament::button tag="span" color="primary"><span class="admin-skel-ink">Áp dụng</span></x-filament::button>
                            <x-filament::button tag="span" color="gray" icon="heroicon-o-arrow-down-tray"><span class="admin-skel-ink">Xuất CSV</span></x-filament::button>
                        </div>
                    </div>
                    <p class="shopee-admin-analytics__note"><span class="admin-skel-ink">UTC+7 (Việt Nam) · </span><span class="admin-skel-report-date"></span><span class="admin-skel-ink"> → </span><span class="admin-skel-report-date"></span><span class="admin-skel-ink"> · VNĐ.</span></p>
                </x-filament::section>
                <x-filament::section>
                    <x-slot name="heading"><span class="admin-skel-ink">Xu hướng tài chính theo ngày</span></x-slot>
                    <div>
                        <div class="admin-report-plot admin-skel-report-plot">
                            <div class="admin-report-plot__mobile-axis admin-skel-report-axis"></div>
                            <div class="admin-skel-report-guides" style="--plot-aspect:680 / 218"></div>
                        </div>
                        <div class="admin-operations__chart-readout" style="margin-bottom:0.4rem">
                            <span class="admin-skel-ink">Di chuột, chạm hoặc dùng phím mũi tên trên biểu đồ để xem chi tiết từng ngày</span>
                            <strong class="admin-skel-ink">Đỉnh ngày: …</strong>
                        </div>
                    </div>
                    <div class="shopee-admin-analytics__chart-caption">
                        <span class="admin-skel-report-date"></span>
                        <div class="shopee-admin-analytics__chart-legend">
                            @foreach (['Doanh thu gộp','Chi phí ưu đãi','Lợi nhuận ròng'] as $label)
                                <span><i class="admin-skel-report-swatch"></i><span class="admin-skel-ink">{{ $label }}</span></span>
                            @endforeach
                        </div>
                        <span class="admin-skel-report-date"></span>
                    </div>
                    <details class="shopee-admin-analytics__details"><summary tabindex="-1"><span class="admin-skel-ink">Xem bảng P&amp;L chi tiết theo ngày</span></summary></details>
                </x-filament::section>
                <div class="shopee-admin-analytics__metrics admin-profit-kpis">
                    @foreach (['1. GMV Shopee ghi nhận', '2. Doanh thu gộp nền tảng', '3. Tổng chi phí Hoa hồng & KM', '4. Lợi nhuận Ròng & % Biên LN', '5. Tổng dư nợ & Tạm giữ hiện hành', '6. Ngân sách KM hôm nay đã dùng'] as $label)
                        <x-filament::section class="shopee-admin-analytics__metric">
                            <p class="shopee-admin-analytics__metric-label"><span class="admin-skel-ink">{{ $label }}</span></p>
                            <p class="shopee-admin-analytics__metric-value"><span class="admin-skel-report-value"></span></p>
                            <p class="shopee-admin-analytics__metric-previous"><span class="admin-skel-ink">Thông tin đối soát</span> <span class="admin-skel-report-small"></span> <span class="admin-skel-report-small"></span></p>
                        </x-filament::section>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- 11. SEO Center (/admin/seo-center) --}}
        <div data-archetype="seo-center" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs">
                <div class="admin-shimmer" style="width: 9rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 11.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 9.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 8rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 11rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 6rem;"></div>
            </div>
        </div>

        {{-- 12. Import Report (/admin/import-shopee-report) --}}
        <div data-archetype="import-report" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1.05rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 5.5rem;"></div>
                <div class="admin-skel-list-row">
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 11.5rem; height: 1.45rem;"></div>
                    <div class="admin-shimmer" style="width: 8.5rem; height: 2.25rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 10rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 8.5rem;"></div>
            </div>
        </div>

        {{-- 13. AddLiveTag Tools (/admin/addlivetag-tools) --}}
        <div data-archetype="addlivetag" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs">
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 9.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-skel-api-filters">
                    @for ($f = 0; $f < 3; $f++)
                        <div class="admin-skel-field">
                            <div class="admin-shimmer" style="width: 48%; height: 0.8rem;"></div>
                            <div class="admin-shimmer" style="width: 100%; height: 2.3rem;"></div>
                        </div>
                    @endfor
                </div>
                <div class="admin-shimmer" style="width: 100%; height: 10.5rem;"></div>
            </div>
        </div>

        {{-- 14. Passkeys (/admin/passkeys) --}}
        <div data-archetype="passkeys" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1.05rem;"></div>
                <div class="admin-shimmer" style="width: min(30rem, 90%); height: 0.82rem;"></div>
                <div class="admin-skel-list-row">
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 8rem; height: 1.45rem;"></div>
                    <div class="admin-shimmer" style="width: 9.5rem; height: 2.25rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 10rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 4.5rem;"></div>
            </div>
        </div>

        {{-- 15. Shopee Browser Worker (/admin/shopee-browser-worker) --}}
        <div data-archetype="worker" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 14rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-skel-head">
                    <div class="admin-skel-head-copy">
                        <div class="admin-shimmer" style="width: 12.5rem; height: 1.02rem;"></div>
                        <div class="admin-skel-head-actions">
                            <div class="admin-shimmer admin-shimmer--pill" style="width: 8rem; height: 1.45rem;"></div>
                            <div class="admin-shimmer admin-shimmer--pill" style="width: 7rem; height: 1.45rem;"></div>
                        </div>
                    </div>
                    <div class="admin-skel-head-actions">
                        <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                        <div class="admin-shimmer" style="width: 7.5rem; height: 2.2rem;"></div>
                    </div>
                </div>
                <div class="admin-shimmer" style="width: min(26rem, 90%); height: 0.82rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 11rem; height: 1.02rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 4.5rem;"></div>
            </div>
        </div>

        {{-- 16. Minimal Fallback (unknown admin routes) --}}
        <div data-archetype="minimal" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-page-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-minimal-card">
                <div class="admin-shimmer" style="width: min(22rem, 75%); height: 0.95rem;"></div>
                <div class="admin-shimmer" style="width: min(32rem, 92%); height: 0.82rem;"></div>
                <div class="admin-shimmer" style="width: min(18rem, 60%); height: 0.82rem;"></div>
            </div>
        </div>

        {{-- Error / Timeout / Session-Expired Recovery Template --}}
        <div data-archetype="error" class="admin-skel-recovery" role="alert" tabindex="-1">
            <span class="admin-skel-recovery__badge" data-admin-skel-error-badge>Kết nối bị gián đoạn</span>
            <h2 class="admin-skel-recovery__title" data-admin-skel-error-title>Không thể tải trang</h2>
            <p class="admin-skel-recovery__body" data-admin-skel-error-detail>
                Trang quản trị phản hồi quá lâu hoặc kết nối mạng tạm thời gián đoạn. Vui lòng thử lại hoặc tải lại toàn bộ trang.
            </p>
            <div class="admin-skel-recovery__actions">
                <button type="button" class="admin-skel-recovery__btn admin-skel-recovery__btn--primary" data-admin-skel-retry>
                    Thử lại
                </button>
                <button type="button" class="admin-skel-recovery__btn admin-skel-recovery__btn--primary" data-admin-skel-login hidden>
                    Đăng nhập lại
                </button>
                <button type="button" class="admin-skel-recovery__btn" data-admin-skel-reload>
                    Tải lại trang
                </button>
                <button type="button" class="admin-skel-recovery__btn" data-admin-skel-dismiss>
                    Đóng
                </button>
            </div>
        </div>
    </template>

    <script @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
        (() => {
            if (window.__shopeeAdminSkeletonBound) {
                window.__shopeeAdminSkeleton?.attachTables?.();
                return;
            }
            window.__shopeeAdminSkeletonBound = true;

            const DELAY_MS = 150;
            const TABLE_DELAY_MS = 150;
            const MIN_SHOW_MS = 0;
            const FADE_MS = 120;
            const LONG_LOAD_MS = 5000;
            const TIMEOUT_MS = 15000;
            const PORTAL_ID = 'admin-spa-skeleton-portal';

            const TABBED_TABLE_SLUGS = new Set([
                'cashback-orders',
                'privacy-requests',
                'referrals',
                'vip-subscriptions',
                'withdrawals',
            ]);

            const RESOURCE_SLUGS = new Set([
                'admin-audit-logs',
                'affiliate-accounts',
                'article-categories',
                'articles',
                'cashback-orders',
                'converted-links',
                'flash-campaigns',
                'import-batches',
                'legal-documents',
                'missions',
                'privacy-requests',
                'promo-codes',
                'referral-commissions',
                'referrals',
                'seo-metadata',
                'seo-redirects',
                'users',
                'vip-plans',
                'vip-subscriptions',
                'wallet-transactions',
                'withdrawals',
            ]);

            const SLUG_ARCHETYPES = {
                'admin-settings': 'admin-settings',
                'analytics': 'analytics',
                'executive-profit': 'profit',
                'seo-center': 'seo-center',
                'import-shopee-report': 'import-report',
                'addlivetag-tools': 'addlivetag',
                'passkeys': 'passkeys',
                'shopee-browser-worker': 'worker',
                'shopee-api-data': 'shopee-api',
                'shopee-commission-check': 'commission-check',
                'gmail-smtp': 'compact-card',
            };

            const ARCHETYPE_STATUS_LABELS = {
                'dashboard': 'Đang tải tổng quan vận hành…',
                'table': 'Đang tải danh sách dữ liệu…',
                'detail': 'Đang tải chi tiết bản ghi…',
                'withdrawal-detail': 'Đang tải chi tiết lệnh rút tiền…',
                'form': 'Đang tải biểu mẫu…',
                'admin-settings': 'Đang tải cài đặt admin…',
                'settings': 'Đang tải trung tâm cài đặt…',
                'settings-pane': 'Đang chuyển mục cài đặt…',
                'shopee-api': 'Đang tải API và dữ liệu Shopee…',
                'commission-check': 'Đang tải công cụ tra cứu hoa hồng…',
                'analytics': 'Đang tải thống kê tăng trưởng…',
                'profit': 'Đang tải báo cáo lợi nhuận…',
                'seo-center': 'Đang tải trung tâm SEO…',
                'import-report': 'Đang tải nhập báo cáo Shopee…',
                'addlivetag': 'Đang tải công cụ AddLiveTag…',
                'passkeys': 'Đang tải bảo mật tài khoản…',
                'worker': 'Đang tải trình duyệt Shopee…',
                'compact-card': 'Đang tải cấu hình…',
                'minimal': 'Đang tải nội dung trang…',
            };

            const makeAbortError = (message = 'Admin SPA navigation aborted') => {
                try {
                    return new DOMException(message, 'AbortError');
                } catch {
                    const err = new Error(message);
                    err.name = 'AbortError';
                    return err;
                }
            };

            const isAbortError = (error) => Boolean(error && error.name === 'AbortError');

            const normalizePath = (rawUrl) => {
                try {
                    const parsed = new URL(rawUrl, window.location.origin);
                    const clean = parsed.pathname.replace(/\/+$/, '');
                    return clean === '' ? '/' : clean;
                } catch {
                    return '/admin';
                }
            };

            const normalizeUri = (rawUrl) => {
                try {
                    const parsed = new URL(rawUrl, window.location.origin);
                    const cleanPath = parsed.pathname.replace(/\/+$/, '') || '/';
                    return cleanPath + parsed.search;
                } catch {
                    return '/admin';
                }
            };

            const resolveRoute = (targetUrl, currentUrl = window.location.href) => {
                const targetPath = normalizePath(targetUrl);
                const currentPath = normalizePath(currentUrl);

                if (targetPath === '/admin') {
                    return { archetype: 'dashboard', scope: 'main', hasTabs: false };
                }

                if (targetPath === '/admin/manage-settings' || targetPath.startsWith('/admin/manage-settings/')) {
                    const isSettingsInner = currentPath === '/admin/manage-settings'
                        || currentPath.startsWith('/admin/manage-settings/');
                    return {
                        archetype: isSettingsInner ? 'settings-pane' : 'settings',
                        profile: isSettingsInner && targetPath.endsWith('/security') ? 'settings-security-pane' : null,
                        scope: isSettingsInner ? 'settings-pane' : 'main',
                        hasTabs: false,
                    };
                }

                const match = targetPath.match(/^\/admin\/([^/]+)(?:\/(.+))?$/);
                if (! match) {
                    return { archetype: 'minimal', scope: 'main', hasTabs: false };
                }

                const slug = match[1];
                const rest = match[2] || '';

                if (SLUG_ARCHETYPES[slug]) {
                    return { archetype: SLUG_ARCHETYPES[slug], scope: 'main', hasTabs: false };
                }

                if (RESOURCE_SLUGS.has(slug)) {
                    if (rest === '') {
                        return {
                            archetype: 'table',
                            profile: ['withdrawals', 'referrals', 'cashback-orders', 'vip-plans', 'missions', 'promo-codes', 'flash-campaigns'].includes(slug) ? slug + '-list' : null,
                            mobileSearchOnly: ['article-categories', 'seo-redirects'].includes(slug),
                            scope: 'main',
                            hasTabs: TABBED_TABLE_SLUGS.has(slug),
                        };
                    }
                    if (rest === 'create' || rest.endsWith('/edit')) {
                        return {
                            archetype: 'form',
                            profile: slug === 'missions' && rest === 'create'
                                  ? 'mission-create'
                                  : slug === 'promo-codes' ? 'promo-form'
                                  : slug === 'flash-campaigns' ? 'flash-form'
                                  : 'minimal',
                            formMode: rest === 'create' ? 'create' : 'edit',
                            scope: 'main',
                            hasTabs: false,
                        };
                    }
                    if (slug === 'withdrawals') {
                        return { archetype: 'withdrawal-detail', scope: 'main', hasTabs: false };
                    }
                    const profile = slug === 'wallet-transactions' ? 'wallet-detail'
                        : slug === 'cashback-orders' ? 'cashback-detail'
                        : slug === 'admin-audit-logs' ? 'audit-detail'
                        : 'minimal';
                    return { archetype: 'detail', profile, scope: 'main', hasTabs: false };
                }

                return { archetype: 'minimal', scope: 'main', hasTabs: false };
            };

            const isReducedMotion = () => Boolean(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches);

            const getTemplateNode = (archetype) => {
                const tpl = document.getElementById('admin-spa-skeleton-templates');
                if (! tpl || ! tpl.content) {
                    return null;
                }
                const source = tpl.content.querySelector(`[data-archetype="${archetype}"]`);
                return source ? source.cloneNode(true) : null;
            };

            const getTargetContainer = (scope) => {
                if (scope === 'settings-pane') {
                    const pane = document.querySelector('.fi-page-has-sub-navigation .fi-page-content');
                    if (pane) {
                        return pane;
                    }
                }
                return document.getElementById('fi-main-content')
                    || document.querySelector('main.fi-main')
                    || document.querySelector('.fi-main-ctn');
            };

            const inFlightByUri = new Map();
            const pendingPrefetchFallbacks = new Map();
            const recentPrefetchErrors = new Map();
            const lockedTargets = new Set();

            const state = {
                seq: 0,
                phase: 'idle',
                activeIntent: null,
                targetUrl: '',
                route: null,
                lastCommittedUrl: window.location.href,
                triggerElement: null,
                delayTimer: null,
                longLoadTimer: null,
                timeoutTimer: null,
                fadeTimer: null,
                shownAt: 0,
                resizeObserver: null,
            };

            const clearTimers = () => {
                clearTimeout(state.delayTimer);
                clearTimeout(state.longLoadTimer);
                clearTimeout(state.timeoutTimer);
                clearTimeout(state.fadeTimer);
                state.delayTimer = null;
                state.longLoadTimer = null;
                state.timeoutTimer = null;
                state.fadeTimer = null;
            };

            const disconnectResizeObserver = () => {
                if (state.resizeObserver) {
                    state.resizeObserver.disconnect();
                    state.resizeObserver = null;
                }
            };

            const unlockAllTargets = () => {
                lockedTargets.forEach((el) => {
                    if (! el) {
                        return;
                    }
                    el.inert = false;
                    el.removeAttribute('inert');
                    el.removeAttribute('aria-busy');
                    delete el.dataset.adminSkelLocked;
                    delete el.dataset.adminSkelBusy;
                });
                lockedTargets.clear();

                document.querySelectorAll('[data-admin-skel-locked], [data-admin-skel-busy]').forEach((el) => {
                    el.inert = false;
                    el.removeAttribute('inert');
                    el.removeAttribute('aria-busy');
                    delete el.dataset.adminSkelLocked;
                    delete el.dataset.adminSkelBusy;
                });
            };

            const markBusyOnly = (scope) => {
                const target = getTargetContainer(scope);
                if (! target) {
                    return null;
                }
                target.setAttribute('aria-busy', 'true');
                target.dataset.adminSkelBusy = 'true';
                lockedTargets.add(target);
                return target;
            };

            const lockTargetRegion = (scope, focusTarget) => {
                const target = getTargetContainer(scope);
                if (! target) {
                    return null;
                }

                // Move focus OUT of the covered region BEFORE setting inert = true.
                const active = document.activeElement;
                if (active && target.contains(active)) {
                    if (focusTarget && typeof focusTarget.focus === 'function') {
                        focusTarget.focus({ preventScroll: true });
                    } else if (active instanceof HTMLElement) {
                        active.blur();
                    }
                }

                target.setAttribute('aria-busy', 'true');
                target.dataset.adminSkelBusy = 'true';
                target.dataset.adminSkelLocked = 'true';
                target.inert = true;
                lockedTargets.add(target);
                return target;
            };

            const positionPortal = (portal, scope) => {
                const target = getTargetContainer(scope);
                const topbar = document.querySelector('.fi-topbar-ctn');
                const topbarBottom = topbar ? Math.max(0, Math.round(topbar.getBoundingClientRect().bottom)) : 0;

                if (! target) {
                    portal.style.top = `${topbarBottom}px`;
                    portal.style.left = '0px';
                    portal.style.width = '100vw';
                    portal.style.bottom = '0px';
                    return;
                }

                const rect = target.getBoundingClientRect();
                const top = scope === 'settings-pane'
                    ? Math.max(topbarBottom, Math.round(rect.top))
                    : topbarBottom;
                const left = Math.max(0, Math.round(rect.left));
                const width = Math.max(0, Math.round(rect.width));

                portal.style.top = `${top}px`;
                portal.style.left = `${left}px`;
                portal.style.width = `${width}px`;
                portal.style.bottom = '0px';
            };

            const observeTargetGeometry = (portal, scope) => {
                disconnectResizeObserver();
                if (typeof ResizeObserver !== 'function') {
                    return;
                }
                const target = getTargetContainer(scope);
                if (! target) {
                    return;
                }
                state.resizeObserver = new ResizeObserver(() => {
                    const current = document.getElementById(PORTAL_ID);
                    if (current && state.route) {
                        positionPortal(current, state.route.scope);
                    }
                });
                state.resizeObserver.observe(target);
            };

            const getPortalHost = () => document.body || document.documentElement;

            const getOrCreatePortal = (scope) => {
                let portal = document.getElementById(PORTAL_ID);
                const host = getPortalHost();
                if (! portal) {
                    portal = document.createElement('div');
                    portal.id = PORTAL_ID;
                    portal.className = 'admin-spa-skeleton-portal';
                    portal.setAttribute('tabindex', '-1');
                    host.appendChild(portal);
                } else if (portal.parentNode !== host) {
                    host.appendChild(portal);
                }
                portal.classList.remove('is-leaving');
                delete portal.dataset.adminSkelLong;
                portal.dataset.adminSkeletonScope = scope;
                positionPortal(portal, scope);
                observeTargetGeometry(portal, scope);
                return portal;
            };

            const removePortalImmediately = () => {
                disconnectResizeObserver();
                const portal = document.getElementById(PORTAL_ID);
                if (portal) {
                    portal.remove();
                }
                state.shownAt = 0;
            };

            // Livewire invokes prefetch.whenFailed synchronously after the rejected
            // promise reaches sendNavigateRequest. Suppress that continuation, not
            // a later genuine click (including a retry of the very same URI).
            const suppressRejectedPrefetch = (entry) => {
                if (! entry.startedAsPrefetch || ! entry.intent || entry.fallbackSuppressed) {
                    return;
                }
                entry.fallbackSuppressed = true;
                let tokens = pendingPrefetchFallbacks.get(entry.uri);
                if (! tokens) {
                    tokens = new Set();
                    pendingPrefetchFallbacks.set(entry.uri, tokens);
                }
                const token = Symbol();
                tokens.add(token);
                // The fallback is in this task's microtask queue. If no fallback
                // is attached, do not poison a future input event's prefetch.
                setTimeout(() => {
                    tokens.delete(token);
                    if (! tokens.size && pendingPrefetchFallbacks.get(entry.uri) === tokens) {
                        pendingPrefetchFallbacks.delete(entry.uri);
                    }
                }, 0);
            };

            const consumeFallbackSuppression = (uri) => {
                const tokens = pendingPrefetchFallbacks.get(uri);
                if (! tokens?.size) {
                    return false;
                }
                tokens.delete(tokens.values().next().value);
                if (! tokens.size) {
                    pendingPrefetchFallbacks.delete(uri);
                }
                return true;
            };

            const cancelTrackedEntry = (entry) => {
                if (! entry || entry.cancelled) {
                    return;
                }
                entry.cancelled = true;
                try {
                    entry.controller.abort();
                } catch {
                    // Ignore controller abort errors.
                }
                entry.cancelReject(makeAbortError());
            };

            const cancelIntent = (intent) => {
                if (! intent || intent.cancelled) {
                    return;
                }
                intent.cancelled = true;
                intent.entries.forEach((entry) => cancelTrackedEntry(entry));
                intent.entries.clear();
            };

            const cancelActiveIntent = () => {
                if (state.activeIntent) {
                    cancelIntent(state.activeIntent);
                    state.activeIntent = null;
                }
            };

            const bindExistingPrefetchesToIntent = (intent) => {
                const set = inFlightByUri.get(intent.uri);
                if (! set) {
                    return;
                }
                set.forEach((entry) => {
                    if (! entry.cancelled && ! entry.intent) {
                        entry.intent = intent;
                        intent.entries.add(entry);
                    }
                });
            };

            const recordPrefetchFailure = (uri, info) => {
                recentPrefetchErrors.set(uri, {
                    ...info,
                    expiresAt: performance.now() + 650,
                });
            };

            const consumePrefetchFailure = (uri) => {
                const hit = recentPrefetchErrors.get(uri);
                if (! hit) {
                    return null;
                }
                recentPrefetchErrors.delete(uri);
                if (performance.now() > hit.expiresAt) {
                    return null;
                }
                return hit;
            };

            // Only retain structural hints in this document, never record data, markup or
            // geometry from another account. Re-entering the overview reflects its conditional regions.
            // Presence-only hints from already rendered form controls. No field states,
            // secret values, snapshots, or network reads; bounded by current document.
            const cashbackDetailShapes = new Map();
            const rememberCashbackDetailShape = () => {
                const page = document.querySelector('main .fi-resource-view-record-page.fi-resource-cashback-orders');
                if (!page) return;
                const labels = Array.from(page.querySelectorAll('.fi-in-entry-label'), (label) => label.textContent.trim());
                if (cashbackDetailShapes.size >= 12) cashbackDetailShapes.clear();
                cashbackDetailShapes.set(normalizePath(window.location.href), {
                    review: labels.includes('Cần xác minh người nhận'),
                    clawback: labels.includes('Có truy thu'),
                    products: Math.min(3, page.querySelectorAll('.cashback-order-group-item').length),
                });
            };
            const resourceFormShapes = new Map();
            const rememberResourceFormShape = () => {
                const page = document.querySelector('main .fi-resource-create-record-page:is(.fi-resource-promo-codes, .fi-resource-flash-campaigns), main .fi-resource-edit-record-page:is(.fi-resource-promo-codes, .fi-resource-flash-campaigns)');
                if (!page) return;
                const hasVisible = (selector) => Array.from(page.querySelectorAll(selector))
                    .some((field) => field.getBoundingClientRect().height > 0);
                if (resourceFormShapes.size >= 12) resourceFormShapes.clear();
                resourceFormShapes.set(normalizePath(window.location.href), {
                    proof: hasVisible('input[type=password], input[id$=".confirmation_password"]'),
                    ticket: hasVisible('input[id$=".ticket_ttl_hours"]'),
                });
            };
            let missionCreateHasProof = null;
            const rememberMissionCreateShape = () => {
                const page = document.querySelector('main .fi-resource-create-record-page.fi-resource-missions');
                if (!page) return;
                missionCreateHasProof = Array.from(page.querySelectorAll('input[type=password], input[id$=".confirmation_password"]'))
                    .some((field) => field.getBoundingClientRect().height > 0);
            };
            let overviewShape = null;
            const rememberOverviewShape = () => {
                const page = document.querySelector('main [data-admin-page="overview"]');
                if (!page) return;
                overviewShape = {
                    notice: !!page.querySelector('.admin-ov-main > .admin-notice'),
                    privacy: page.querySelectorAll('.admin-rail > section').length > 3,
                    privacyLink: !!page.querySelector('.admin-task__sublink'),
                };
            };
            const hasOverviewReturn = (targetPath) => {
                if (normalizePath(state.lastCommittedUrl) === '/admin') return true;
                try {
                    const key = window.__ADMIN_PREFS_RUNTIME?.config?.returnKey;
                    const stored = key ? JSON.parse(sessionStorage.getItem(key))?.targetPath : null;
                    return typeof stored === 'string' && (targetPath === stored || targetPath.startsWith(stored + '/'));
                } catch {
                    return false;
                }
            };
            const financialActionShapes = new Map();
            const rememberFinancialActions = () => {
                const path = normalizeUri(window.location.href);
                if (!/^\/admin\/(cashback-orders|withdrawals|referrals)(\?|$)/.test(path)) return;
                const rows = document.querySelectorAll('main .fi-ta-table tbody tr.fi-ta-row');
                if (rows.length === 0) return;
                const shapes = Array.from(rows).slice(0, 3).map((row) => ({
                    link: !!row.querySelector('.fi-ta-actions .fi-link'),
                    menu: !!row.querySelector('.fi-ta-actions .fi-dropdown-trigger'),
                }));
                if (financialActionShapes.size > 12) financialActionShapes.clear();
                financialActionShapes.set(path, shapes);
            };
            const configureFinancialColumns = (visual) => {
                const slug = visual.dataset.skelFinancial;
                const row = visual.querySelector('template[data-skel-record]');
                const seen = financialActionShapes.get(normalizeUri(state.targetUrl));
                for (let i = 0; i < 3; i++) {
                    const record = row.content.cloneNode(true);
                    if (seen?.[i]?.link === false) record.querySelector('.admin-skel-list-actions .fi-link')?.remove();
                    if ((seen?.[i]?.menu ?? slug !== 'cashback-orders') === false) {
                        record.querySelector('.admin-skel-list-actions .fi-btn')?.remove();
                    }
                    row.parentNode.insertBefore(record, row);
                }
                row.remove();
                let prefs = null;
                try {
                    const key = window.__ADMIN_PREFS_RUNTIME?.config?.storageKey;
                    if (key) prefs = JSON.parse(localStorage.getItem(key))?.tablePrefs?.[slug];
                } catch {
                    // Blocked storage uses the same defaults as the table.
                }
                const visible = Array.isArray(prefs?.visibleColumns) ? prefs.visibleColumns : [];
                const hidden = Array.isArray(prefs?.hiddenColumns) ? prefs.hiddenColumns : [];
                const columns = Array.from(visual.querySelectorAll('.admin-skel-table-head [data-column]'));
                const tracks = slug === 'cashback-orders' ? ['3.25rem'] : [];
                columns.forEach((col) => {
                    const key = col.dataset.column;
                    if ((col.hasAttribute('data-optional') && (!visible.includes(key) || hidden.includes(key)))
                        || (col.hasAttribute('data-toggleable') && hidden.includes(key))) {
                        visual.querySelectorAll(`[data-column="${key}"]`).forEach((field) => field.remove());
                    } else {
                        tracks.push('minmax(0,' + col.dataset.track + 'fr)');
                    }
                });
                tracks.push('max-content');
                visual.style.setProperty('--skel-list-tracks', tracks.join(' '));
                let pairs = [];
                try { pairs = JSON.parse(visual.dataset.skelPairs || '[]'); } catch {}
                const pairKeys = new Set(pairs.map((pair) => pair.join('|')));
                visual.querySelectorAll('.admin-skel-table-row').forEach((record) => {
                    const fields = Array.from(record.querySelectorAll(':scope > [data-column]'));
                    fields.forEach((field, i) => {
                        const next = fields[i + 1];
                        if (next && pairKeys.has(field.dataset.column + '|' + next.dataset.column)) {
                            field.dataset.skelPair = 'true';
                            next.dataset.skelPair = 'true';
                        }
                        if (slug === 'promo-codes' || slug === 'missions') {
                            const expanded = (slug === 'promo-codes' && field.dataset.column === 'code' && fields.some((col) => col.dataset.column === 'name'))
                                || (field.dataset.column === 'reward_value' && fields.some((col) => col.dataset.column === 'reward_type'));
                            if (expanded) {
                                field.querySelector('.admin-skel-list-description')?.remove();
                                field.dataset.field = field.dataset.column === 'code' ? 'code' : 'amount';
                            }
                        }
                    });
                });
            };
            const mountArchetype = (route) => {
                const visual = getTemplateNode(route.profile || route.archetype) || getTemplateNode('minimal');
                if (! visual) {
                    return;
                }

                if (visual.hasAttribute('data-skel-financial')) configureFinancialColumns(visual);
                if (route.mobileSearchOnly) visual.dataset.skelSearchOnly = 'true';
                if (route.formMode === 'create') visual.querySelector('.admin-skel-head > .admin-skel-head-actions')?.remove();
                if (visual.querySelector('[data-skel-form-mode]')) {
                    const mode = route.formMode === 'edit' ? 'edit' : 'create';
                    visual.dataset.skelFormOperation = mode;
                    visual.querySelectorAll('[data-skel-form-mode]').forEach((el) => {
                        el.hidden = el.dataset.skelFormMode !== mode;
                    });
                    const seen = resourceFormShapes.get(normalizePath(state.targetUrl));
                    const ticket = visual.querySelector('[data-skel-field-condition="promo-ticket"]');
                    if (ticket) ticket.hidden = mode === 'edit' && seen?.ticket !== true;
                    // The selected reward type is record-dependent on edit. Do not
                    // imply a particular percentage or amount before the record arrives.
                    const reward = visual.querySelector('[data-skel-variable-reward]');
                    if (reward && mode === 'edit') {
                        const helper = reward.querySelector('.fi-sc-text');
                        if (helper) helper.textContent = 'Giới hạn của loại phần thưởng';
                    }

                    const proof = visual.querySelector('[data-skel-resource-proof]');
                    if (proof) proof.hidden = seen?.proof !== true;
                }
                if (route.profile === 'cashback-detail') {
                    const seen = cashbackDetailShapes.get(normalizePath(state.targetUrl));
                    visual.querySelectorAll('[data-skel-cashback-condition]').forEach((el) => {
                        el.hidden = seen?.[el.dataset.skelCashbackCondition] !== true;
                    });
                    const items = visual.querySelector('[data-skel-cashback-products]');
                    for (let i = 1; items && i < (seen?.products || 1); i++) {
                        items.append(items.firstElementChild.cloneNode(true));
                    }
                }
                const proofSlot = visual.querySelector('[data-skel-mission-proof]');
                if (proofSlot) proofSlot.hidden = missionCreateHasProof !== true;
                if (route.archetype === 'dashboard' && overviewShape) {
                    if (!overviewShape.notice) visual.querySelector('[data-skel-notice]')?.remove();
                    if (!overviewShape.privacy) visual.querySelector('[data-skel-privacy]')?.remove();
                    if (!overviewShape.privacyLink) visual.querySelector('.admin-skel-privacy-detail')?.classList.remove('admin-skel-privacy-detail');

                }
                const tabsEl = visual.querySelector('[data-admin-skel-tabs]');
                if (tabsEl) {
                    tabsEl.hidden = ! route.hasTabs;
                }

                const statusNode = getTemplateNode('status') || (() => {
                    const el = document.createElement('div');
                    el.className = 'admin-skel-status fi-sr-only';
                    el.setAttribute('role', 'status');
                    el.setAttribute('aria-live', 'polite');
                    el.setAttribute('aria-atomic', 'true');
                    return el;
                })();
                statusNode.textContent = ARCHETYPE_STATUS_LABELS[route.archetype] || 'Đang tải nội dung trang…';

                const longBanner = document.createElement('div');
                longBanner.className = 'admin-skel-long-banner';
                longBanner.dataset.adminSkelLongBanner = 'true';
                longBanner.hidden = true;
                longBanner.setAttribute('aria-hidden', 'true');
                longBanner.innerHTML = '<span class="admin-skel-long-dot" aria-hidden="true"></span><span>Đang chờ phản hồi từ máy chủ…</span>';

                const frame = document.createElement('div');
                frame.className = 'admin-skel-frame';
                frame.appendChild(longBanner);
                const targetPath = normalizePath(state.targetUrl);
                const backContext = route.scope === 'main' && route.archetype !== 'dashboard' && (
                    route.archetype === 'admin-settings'
                    || hasOverviewReturn(targetPath)
                    || new URL(state.targetUrl, window.location.origin).searchParams.get('from') === 'overview'
                );
                if (backContext) {
                    const back = document.createElement('div');
                    back.className = 'admin-back-slot admin-skel-return';
                    back.setAttribute('aria-hidden', 'true');
                    back.innerHTML = '<span class="admin-back-link"><i class="admin-shimmer"></i></span>';
                    frame.appendChild(back);
                }
                if (route.scope === 'settings-pane') {
                    const section = (path) => normalizePath(path).split('/').pop();
                    const hasAction = section(state.lastCommittedUrl) === 'telegram';
                    visual.dataset.headerActionChange = section(targetPath) === 'telegram' && !hasAction
                        ? 'add' : section(targetPath) !== 'telegram' && hasAction ? 'remove' : 'none';
                }
                frame.appendChild(visual);

                const portal = getOrCreatePortal(route.scope);
                portal.dataset.adminSkeletonArchetype = route.archetype;
                portal.replaceChildren(statusNode, frame);
                if (route.scope === 'settings-pane') {
                    positionPortal(portal, route.scope);
                }

                lockTargetRegion(route.scope, portal);

                if (! state.shownAt) {
                    state.shownAt = performance.now();
                }
            };

            const restoreTriggerFocus = () => {
                const trigger = state.triggerElement;
                state.triggerElement = null;
                if (trigger && trigger.isConnected) {
                    const rect = trigger.getBoundingClientRect();
                    if (rect.width > 0 && rect.height > 0 && ! trigger.closest('[inert]')) {
                        trigger.focus({ preventScroll: true });
                        return;
                    }
                }
                const main = document.getElementById('fi-main-content') || document.querySelector('main.fi-main');
                if (main instanceof HTMLElement) {
                    main.focus({ preventScroll: true });
                }
            };

            const applyOptimisticActiveNav = (rawUrl) => {
                const targetPath = normalizePath(rawUrl);

                const mainNav = document.querySelector('.fi-main-sidebar .fi-sidebar-nav');
                if (mainNav) {
                    const links = Array.from(mainNav.querySelectorAll('.fi-sidebar-item a[href]'));
                    let matchedLink = links.find((link) => normalizePath(link.getAttribute('href') || '') === targetPath);
                    if (! matchedLink && targetPath.startsWith('/admin/manage-settings/')) {
                        matchedLink = links.find((link) => normalizePath(link.getAttribute('href') || '') === '/admin/manage-settings');
                    }
                    if (! matchedLink) {
                        const slugMatch = targetPath.match(/^(\/admin\/[^/]+)\/.+$/);
                        if (slugMatch) {
                            matchedLink = links.find((link) => normalizePath(link.getAttribute('href') || '') === slugMatch[1]);
                        }
                    }

                    mainNav.querySelectorAll('.fi-sidebar-item.fi-active').forEach((item) => {
                        item.classList.remove('fi-active');
                        item.querySelectorAll('a[aria-current]').forEach((link) => link.removeAttribute('aria-current'));
                    });
                    mainNav.querySelectorAll('.fi-sidebar-group.fi-active').forEach((group) => group.classList.remove('fi-active'));

                    if (matchedLink) {
                        const targetItem = matchedLink.closest('.fi-sidebar-item');
                        if (targetItem) {
                            targetItem.classList.add('fi-active');
                            matchedLink.setAttribute('aria-current', 'page');
                        }
                        matchedLink.closest('.fi-sidebar-group')?.classList.add('fi-active');
                    }

                    const footerSettings = document.querySelector('[data-admin-footer-settings]');
                    if (footerSettings) {
                        const isAdminSettings = targetPath === '/admin/admin-settings';
                        footerSettings.classList.toggle('is-active', isAdminSettings);
                        if (isAdminSettings) {
                            footerSettings.setAttribute('aria-current', 'page');
                        } else {
                            footerSettings.removeAttribute('aria-current');
                        }
                    }

                    document.querySelectorAll('.admin-pinned-link').forEach((pinLink) => {
                        const active = normalizePath(pinLink.getAttribute('href') || '') === targetPath;
                        pinLink.classList.toggle('is-active', active);
                        if (active) {
                            pinLink.setAttribute('aria-current', 'page');
                        } else {
                            pinLink.removeAttribute('aria-current');
                        }
                    });

                    window.__shopeeSyncSidebarHierarchy?.();
                }

                const subNav = document.querySelector('.fi-page-sub-navigation-sidebar');
                if (subNav && (targetPath === '/admin/manage-settings' || targetPath.startsWith('/admin/manage-settings/'))) {
                    const effectiveSettingsPath = targetPath === '/admin/manage-settings' ? '/admin/manage-settings/general' : targetPath;
                    const subLinks = Array.from(subNav.querySelectorAll('.fi-sidebar-item a[href]'));
                    const matchedSub = subLinks.find((link) => {
                        const lp = normalizePath(link.getAttribute('href') || '');
                        return lp === targetPath || lp === effectiveSettingsPath;
                    });
                    if (matchedSub) {
                        subNav.querySelectorAll('.fi-sidebar-item.fi-active').forEach((item) => {
                            item.classList.remove('fi-active');
                            item.querySelectorAll('a[aria-current]').forEach((link) => link.removeAttribute('aria-current'));
                        });
                        const targetSub = matchedSub.closest('.fi-sidebar-item');
                        if (targetSub) {
                            targetSub.classList.add('fi-active');
                            matchedSub.setAttribute('aria-current', 'page');
                        }
                    }
                }
            };

            const dismissRecovery = () => {
                cancelActiveIntent();
                clearTimers();
                removePortalImmediately();
                unlockAllTargets();
                state.phase = 'idle';
                state.targetUrl = '';
                state.route = null;
                applyOptimisticActiveNav(state.lastCommittedUrl || window.location.href);
                restoreTriggerFocus();
            };

            const showRecovery = (targetUrl, reasonText, options = {}) => {
                const {
                    badge = 'Kết nối bị gián đoạn',
                    title = 'Không thể tải trang',
                    sessionExpired = false,
                    loginUrl = '/admin/login',
                } = options;
                const activeUrl = targetUrl || state.targetUrl || window.location.href;
                const scope = state.route?.scope || 'main';

                cancelActiveIntent();
                clearTimers();
                state.phase = 'error';

                const node = getTemplateNode('error');
                if (! node) {
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                    return;
                }

                const badgeEl = node.querySelector('[data-admin-skel-error-badge]');
                if (badgeEl) {
                    badgeEl.textContent = badge;
                }

                const titleEl = node.querySelector('[data-admin-skel-error-title]');
                if (titleEl) {
                    titleEl.textContent = title;
                }

                const detail = node.querySelector('[data-admin-skel-error-detail]');
                if (detail && reasonText) {
                    detail.textContent = reasonText;
                }

                const retryBtn = node.querySelector('[data-admin-skel-retry]');
                const loginBtn = node.querySelector('[data-admin-skel-login]');

                if (sessionExpired) {
                    if (retryBtn) {
                        retryBtn.hidden = true;
                    }
                    if (loginBtn) {
                        loginBtn.hidden = false;
                        loginBtn.addEventListener('click', () => {
                            window.location.assign(loginUrl);
                        });
                    }
                } else if (retryBtn) {
                    retryBtn.addEventListener('click', () => {
                        cancelActiveIntent();
                        clearTimers();
                        removePortalImmediately();
                        unlockAllTargets();
                        state.phase = 'idle';
                        const retryUri = normalizeUri(activeUrl);
                        recentPrefetchErrors.delete(retryUri);

                        // Queue on next microtask so any aborted prefetch fallback settles first.
                        queueMicrotask(() => {
                            pendingPrefetchFallbacks.delete(retryUri);
                            if (window.Livewire && typeof window.Livewire.navigate === 'function') {
                                window.Livewire.navigate(activeUrl);
                            } else {
                                window.location.assign(activeUrl);
                            }
                        });
                    });
                }

                const reloadBtn = node.querySelector('[data-admin-skel-reload]');
                if (reloadBtn) {
                    reloadBtn.addEventListener('click', () => {
                        window.location.assign(activeUrl);
                    });
                }

                const dismissBtn = node.querySelector('[data-admin-skel-dismiss]');
                if (dismissBtn) {
                    dismissBtn.addEventListener('click', () => {
                        dismissRecovery();
                    });
                }

                const frame = document.createElement('div');
                frame.className = 'admin-skel-frame';
                frame.appendChild(node);

                const portal = getOrCreatePortal(scope);
                portal.dataset.adminSkeletonArchetype = 'error';
                portal.replaceChildren(frame);

                const primaryFocus = sessionExpired
                    ? (loginBtn || reloadBtn || node)
                    : (retryBtn || reloadBtn || node);
                lockTargetRegion(scope, primaryFocus);
                if (primaryFocus && typeof primaryFocus.focus === 'function') {
                    primaryFocus.focus({ preventScroll: true });
                }
            };

            const fadeOutPortal = (seq, portalEl = null) => {
                const portal = portalEl || document.getElementById(PORTAL_ID);
                if (! portal) {
                    disconnectResizeObserver();
                    state.shownAt = 0;
                    state.phase = 'idle';
                    return;
                }

                if (isReducedMotion() || FADE_MS <= 0) {
                    removePortalImmediately();
                    state.phase = 'idle';
                    return;
                }

                if (portal.classList.contains('is-leaving')) {
                    return;
                }

                portal.classList.add('is-leaving');
                clearTimeout(state.fadeTimer);
                state.fadeTimer = setTimeout(() => {
                    if (seq !== state.seq) {
                        return;
                    }
                    removePortalImmediately();
                    state.phase = 'idle';
                }, FADE_MS);
            };

            const isLivewireNavigateFetch = (input, init) => {
                const method = String(init?.method || (input instanceof Request ? input.method : 'GET')).toUpperCase();
                if (method !== 'GET') {
                    return false;
                }
                const headers = init?.headers ?? (input instanceof Request ? input.headers : null);
                if (! headers) {
                    return false;
                }
                if (typeof Headers !== 'undefined' && headers instanceof Headers) {
                    return headers.get('X-Livewire-Navigate') === '1'
                        || headers.get('x-livewire-navigate') === '1';
                }
                if (Array.isArray(headers)) {
                    return headers.some(([k, v]) => String(k).toLowerCase() === 'x-livewire-navigate' && String(v) === '1');
                }
                if (typeof headers === 'object') {
                    return Object.keys(headers).some((k) => k.toLowerCase() === 'x-livewire-navigate' && String(headers[k]) === '1');
                }
                return false;
            };

            const describeStatusRecovery = (status) => {
                if (status === 401 || status === 419) {
                    return {
                        badge: 'Phiên đã hết hạn',
                        title: 'Phiên đăng nhập quản trị đã hết hạn',
                        reason: 'Vui lòng đăng nhập lại để tiếp tục thao tác an toàn.',
                        sessionExpired: true,
                        loginUrl: '/admin/login',
                    };
                }
                if (status === 403) {
                    return {
                        badge: 'Không đủ quyền',
                        title: 'Không có quyền truy cập trang này',
                        reason: 'Tài khoản quản trị hiện tại không có quyền mở trang yêu cầu (403).',
                        sessionExpired: false,
                    };
                }
                if (status === 404) {
                    return {
                        badge: 'Không tìm thấy',
                        title: 'Trang không tồn tại',
                        reason: 'Đường dẫn quản trị yêu cầu không còn tồn tại hoặc đã bị thay đổi (404).',
                        sessionExpired: false,
                    };
                }
                return {
                    badge: `Lỗi máy chủ (${status})`,
                    title: 'Không thể tải trang',
                    reason: `Máy chủ quản trị gặp lỗi (${status}). Vui lòng thử lại hoặc tải lại toàn bộ trang.`,
                    sessionExpired: false,
                };
            };

            if (! window.__shopeeAdminSkeletonFetchWrapped && typeof window.fetch === 'function') {
                window.__shopeeAdminSkeletonFetchWrapped = true;
                const nativeFetch = window.fetch.bind(window);

                window.fetch = (input, init) => {
                    if (! isLivewireNavigateFetch(input, init)) {
                        return nativeFetch(input, init);
                    }

                    const rawUrl = typeof input === 'string' ? input : (input?.url || '');
                    const uri = normalizeUri(rawUrl);

                    const matchesActiveIntent = Boolean(
                        state.activeIntent
                        && ! state.activeIntent.cancelled
                        && state.phase === 'fetching'
                        && state.activeIntent.uri === uri
                    );

                    // A failed bound prefetch may try another fetch even though
                    // its intent has been abandoned, or a new same-URI intent exists.
                    if (consumeFallbackSuppression(uri)) {
                        return Promise.reject(makeAbortError('Suppressed stale navigate fallback'));
                    }

                    const controller = new AbortController();
                    const upstreamSignal = init?.signal ?? (input instanceof Request ? input.signal : null);
                    if (upstreamSignal) {
                        if (upstreamSignal.aborted) {
                            controller.abort();
                        } else {
                            upstreamSignal.addEventListener('abort', () => controller.abort(), { once: true });
                        }
                    }

                    let cancelReject;
                    const cancelPromise = new Promise((_, reject) => {
                        cancelReject = reject;
                    });
                    // Prevent unhandled rejection if cancelReject fires after nativeFetch already settled.
                    cancelPromise.catch(() => {});

                    const entry = {
                        uri,
                        rawUrl,
                        controller,
                        cancelled: false,
                        startedAsPrefetch: ! matchesActiveIntent,
                        intent: matchesActiveIntent ? state.activeIntent : null,
                        cancelReject,
                    };

                    if (entry.intent) {
                        entry.intent.entries.add(entry);
                    }

                    let uriSet = inFlightByUri.get(uri);
                    if (! uriSet) {
                        uriSet = new Set();
                        inFlightByUri.set(uri, uriSet);
                    }
                    uriSet.add(entry);

                    const cleanupEntry = () => {
                        const set = inFlightByUri.get(uri);
                        if (set) {
                            set.delete(entry);
                            if (set.size === 0) {
                                inFlightByUri.delete(uri);
                            }
                        }
                        if (entry.intent) {
                            entry.intent.entries.delete(entry);
                        }
                    };

                    const mergedInit = { ...(init || {}), signal: controller.signal };
                    const fetchPromise = nativeFetch(input, mergedInit);
                    // Suppress unhandled rejection if cancelPromise wins the race first.
                    fetchPromise.catch(() => {});

                    const entryIsStale = () => entry.cancelled
                        || (entry.intent && (entry.intent.cancelled || entry.intent !== state.activeIntent));

                    const rejectEntry = (error) => {
                        cleanupEntry();
                        suppressRejectedPrefetch(entry);
                        throw error;
                    };

                    const handleNetworkFailure = (error) => {
                        if (entryIsStale()) {
                            return rejectEntry(makeAbortError());
                        }

                        const isActiveNow = Boolean(
                            entry.intent
                            && entry.intent === state.activeIntent
                            && ! entry.intent.cancelled
                            && state.phase === 'fetching'
                        );

                        if (! isAbortError(error) && ! controller.signal.aborted) {
                            const netInfo = {
                                badge: 'Mất kết nối',
                                title: 'Không thể tải trang',
                                reason: navigator.onLine === false
                                    ? 'Thiết bị đang ngoại tuyến. Hãy kết nối lại mạng rồi bấm Thử lại.'
                                    : 'Không thể kết nối tới máy chủ quản trị. Vui lòng kiểm tra mạng và thử lại.',
                                sessionExpired: false,
                            };
                            if (isActiveNow) {
                                showRecovery(entry.intent.targetUrl || rawUrl, netInfo.reason, netInfo);
                                return rejectEntry(makeAbortError('Admin SPA network error handled'));
                            }
                            recordPrefetchFailure(uri, netInfo);
                            return rejectEntry(makeAbortError('Admin SPA prefetch network error'));
                        }

                        return rejectEntry(isAbortError(error) ? error : makeAbortError());
                    };

                    return Promise.race([fetchPromise, cancelPromise]).then((response) => {
                        if (entryIsStale()) {
                            return rejectEntry(makeAbortError());
                        }

                        const isActiveNow = Boolean(
                            entry.intent
                            && entry.intent === state.activeIntent
                            && ! entry.intent.cancelled
                            && state.phase === 'fetching'
                        );

                        if (response && response.redirected) {
                            const finalPath = normalizePath(response.url || '');
                            if (finalPath === '/admin/login' || finalPath.startsWith('/admin/login/')) {
                                if (isActiveNow) {
                                    cancelActiveIntent();
                                    clearTimers();
                                    removePortalImmediately();
                                    unlockAllTargets();
                                    state.phase = 'idle';
                                    window.location.assign(response.url);
                                }
                                return rejectEntry(makeAbortError('Redirecting to admin login'));
                            }
                        }

                        if (response && (response.status === 401 || response.status === 419 || response.status === 403 || response.status === 404 || response.status >= 500)) {
                            const info = describeStatusRecovery(response.status);
                            if (isActiveNow) {
                                showRecovery(entry.intent.targetUrl || rawUrl, info.reason, info);
                            } else {
                                recordPrefetchFailure(uri, info);
                            }
                            return rejectEntry(makeAbortError(`Admin SPA HTTP ${response.status}`));
                        }

                        if (response && typeof response.text === 'function') {
                            const originalText = response.text.bind(response);
                            // Keep the entry linked to the intent for the entire
                            // body read; receiving headers does not mean HTML is ready.
                            response.text = () => Promise.race([
                                Promise.resolve().then(originalText),
                                cancelPromise,
                            ]).then((html) => {
                                if (entryIsStale()) return rejectEntry(makeAbortError());
                                cleanupEntry();
                                return html;
                            }, handleNetworkFailure);
                        } else {
                            cleanupEntry();
                        }

                        return response;
                    }, handleNetworkFailure);
                };
            }

            // Bubble on window so ALL document-level guards (admin-preferences-head capture + Filament unsaved-changes-alert) run first.
            window.addEventListener('livewire:navigate', (event) => {
                if (event.defaultPrevented) {
                    return;
                }

                const detail = event.detail || {};
                if (detail.cached) {
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                    state.targetUrl = '';
                    state.route = null;
                    return;
                }

                const rawUrl = detail.url instanceof URL ? detail.url.href : String(detail.url || '');
                if (! rawUrl) {
                    return;
                }

                let dest;
                try {
                    dest = new URL(rawUrl, window.location.origin);
                    if (dest.origin !== window.location.origin) {
                        return;
                    }
                    if (
                        dest.pathname === window.location.pathname
                        && dest.search === window.location.search
                        && dest.hash !== ''
                    ) {
                        return;
                    }
                    if (dest.pathname !== '/admin' && ! dest.pathname.startsWith('/admin/')) {
                        return;
                    }
                } catch {
                    return;
                }

                const uri = normalizeUri(dest.href);
                rememberOverviewShape();
                rememberFinancialActions();
                rememberMissionCreateShape();
                rememberResourceFormShape();
                rememberCashbackDetailShape();
                const route = resolveRoute(dest.href, window.location.href);

                // If mousedown prefetch for this exact click just failed (500/network/401/419), show recovery immediately without double-fetching.
                const prefetchFailure = consumePrefetchFailure(uri);
                if (prefetchFailure) {
                    event.preventDefault();
                    cancelActiveIntent();
                    state.triggerElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
                    state.targetUrl = dest.href;
                    state.route = route;
                    showRecovery(dest.href, prefetchFailure.reason, prefetchFailure);
                    return;
                }

                cancelActiveIntent();
                clearTimers();

                const seq = ++state.seq;
                const intent = {
                    seq,
                    uri,
                    targetUrl: dest.href,
                    route,
                    fromPath: normalizePath(window.location.pathname),
                    toPath: normalizePath(dest.href),
                    entries: new Set(),
                    cancelled: false,
                };

                state.activeIntent = intent;
                state.phase = 'fetching';
                state.targetUrl = dest.href;
                state.route = route;
                state.triggerElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;

                bindExistingPrefetchesToIntent(intent);
                applyOptimisticActiveNav(dest.href);
                markBusyOnly(route.scope);

                const alreadyVisible = Boolean(document.getElementById(PORTAL_ID)) && state.shownAt > 0;
                if (alreadyVisible) {
                    mountArchetype(route);
                } else {
                    state.delayTimer = setTimeout(() => {
                        if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                            return;
                        }
                        mountArchetype(route);
                    }, DELAY_MS);
                }

                state.longLoadTimer = setTimeout(() => {
                    if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                        return;
                    }
                    const portal = document.getElementById(PORTAL_ID);
                    if (! portal) {
                        return;
                    }
                    portal.dataset.adminSkelLong = 'true';
                    const banner = portal.querySelector('[data-admin-skel-long-banner]');
                    if (banner) {
                        banner.hidden = false;
                    }
                    const statusNode = portal.querySelector('.admin-skel-status');
                    if (statusNode) {
                        statusNode.textContent = 'Đang chờ phản hồi từ máy chủ…';
                    }
                }, LONG_LOAD_MS);

                state.timeoutTimer = setTimeout(() => {
                    if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                        return;
                    }
                    showRecovery(
                        dest.href,
                        'Trang phản hồi quá 15 giây. Bạn có thể thử điều hướng lại hoặc tải lại toàn bộ trang.',
                        {
                            badge: 'Phản hồi quá chậm',
                            title: 'Không thể tải trang',
                        }
                    );
                }, TIMEOUT_MS);
            });

            window.addEventListener('popstate', () => {
                if (state.activeIntent && state.phase === 'fetching') {
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                }
            }, true);

            let lastSwappedIntent = null;

            document.addEventListener('livewire:navigating', (event) => {
                const currentIntent = state.activeIntent;
                lastSwappedIntent = currentIntent;

                if (state.phase === 'fetching') {
                    state.phase = 'swapping';
                    clearTimeout(state.delayTimer);
                    clearTimeout(state.longLoadTimer);
                    clearTimeout(state.timeoutTimer);
                    state.delayTimer = null;
                    state.longLoadTimer = null;
                    state.timeoutTimer = null;
                }

                const existingPortal = document.getElementById(PORTAL_ID);
                const seq = state.seq;

                if (typeof event?.detail?.onSwap === 'function') {
                    event.detail.onSwap(() => {
                        unlockAllTargets();
                        if (! existingPortal) {
                            return;
                        }
                        if (isReducedMotion()) {
                            existingPortal.remove();
                            disconnectResizeObserver();
                            state.shownAt = 0;
                            state.phase = 'idle';
                            return;
                        }
                        const host = getPortalHost();
                        if (existingPortal.parentNode !== host) {
                            host.appendChild(existingPortal);
                        }
                        fadeOutPortal(seq, existingPortal);
                    });
                }
            });

            const placePostNavigationFocus = (intent) => {
                if (! intent || intent.fromPath === intent.toPath) {
                    return;
                }
                const params = new URLSearchParams(window.location.search);
                if (intent.toPath === '/admin/admin-settings' && params.has('section')) {
                    return;
                }
                const active = document.activeElement;
                if (active && active !== document.body && active !== document.documentElement && active.matches?.('[autofocus], input, textarea, select')) {
                    return;
                }
                const container = getTargetContainer(intent.route?.scope || 'main');
                const heading = container?.querySelector('h1') || document.querySelector('main.fi-main h1');
                if (heading instanceof HTMLElement) {
                    if (! heading.hasAttribute('tabindex')) {
                        heading.setAttribute('tabindex', '-1');
                    }
                    heading.focus({ preventScroll: true });
                    return;
                }
                const main = document.getElementById('fi-main-content') || document.querySelector('main.fi-main');
                if (main instanceof HTMLElement) {
                    main.focus({ preventScroll: true });
                }
            };

            document.addEventListener('livewire:navigated', () => {
                const seq = state.seq;
                const finishedIntent = lastSwappedIntent || state.activeIntent;
                lastSwappedIntent = null;

                state.lastCommittedUrl = window.location.href;
                state.activeIntent = null;
                state.triggerElement = null;

                clearTimeout(state.delayTimer);
                clearTimeout(state.longLoadTimer);
                clearTimeout(state.timeoutTimer);
                state.delayTimer = null;
                state.longLoadTimer = null;
                state.timeoutTimer = null;

                unlockAllTargets();

                const portal = document.getElementById(PORTAL_ID);
                if (portal && (state.phase === 'fetching' || state.phase === 'swapping')) {
                    fadeOutPortal(seq, portal);
                } else if (state.phase !== 'error') {
                    clearTimers();
                    removePortalImmediately();
                    state.phase = 'idle';
                    state.targetUrl = '';
                    state.route = null;
                }

                placePostNavigationFocus(finishedIntent);
                cleanupDetachedTables();
                attachAllTables();
            });

            // Keyboard protection while covered by loading overlay or recovery card.
            document.addEventListener('keydown', (event) => {
                const portal = document.getElementById(PORTAL_ID);
                if (! portal) {
                    return;
                }
                if (event.key === 'Escape' && state.phase === 'error') {
                    event.preventDefault();
                    dismissRecovery();
                    return;
                }
                const active = document.activeElement;
                if (state.phase === 'fetching') {
                    if (active === portal && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        return;
                    }
                    const locked = document.querySelector('[data-admin-skel-locked="true"]');
                    if (locked && active && locked.contains(active) && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        event.stopImmediatePropagation();
                    }
                }
            }, true);

            window.addEventListener('offline', () => {
                if (state.phase === 'fetching') {
                    showRecovery(
                        state.targetUrl,
                        'Thiết bị đang ngoại tuyến. Hãy kết nối lại mạng rồi bấm Thử lại.',
                        {
                            badge: 'Ngoại tuyến',
                            title: 'Không có kết nối mạng',
                        }
                    );
                }
            });

            const syncPortalOnViewportChange = () => {
                const portal = document.getElementById(PORTAL_ID);
                if (portal && state.route) {
                    positionPortal(portal, state.route.scope);
                }
            };

            window.addEventListener('resize', syncPortalOnViewportChange, { passive: true });
            window.addEventListener('orientationchange', syncPortalOnViewportChange, { passive: true });

            /* ================================================================
               In-Page Filament Table Body Skeleton (All 21 Resources)
               - 150ms delay threshold, 0ms artificial hold, 120ms single fade
               - Matches real column widths, alignment, and badges (no hardcoded col 2)
               - Mobile stacked cards (<=760px) and full observer cleanup
               ================================================================ */
            const observedTables = new WeakSet();
            const activeTableTrackers = new Set();

            // Derive the mask from the rendered record body. This works with user-hidden
            // columns, stacked records and horizontal scrolling without a second grid.
            const tableRecordRegion = (ctn) => ctn.querySelector('.fi-ta-table tbody, .fi-ta-content, .fi-ta-empty-state-ctn');

            const drawTableMask = (ctn, overlay) => {
                const region = tableRecordRegion(ctn);
                const origin = ctn.getBoundingClientRect();
                const box = region?.getBoundingClientRect() ?? origin;
                const bounds = overlay.querySelector('[data-admin-ta-shapes]');
                bounds.replaceChildren();
                overlay.style.left = (box.left - origin.left + ctn.scrollLeft - ctn.clientLeft) + 'px';
                overlay.style.top = (box.top - origin.top + ctn.scrollTop - ctn.clientTop) + 'px';
                overlay.style.width = box.width + 'px';
                overlay.style.height = box.height + 'px';

                const shapes = document.createDocumentFragment();
                const rows = region?.tagName === 'TBODY' ? Array.from(region.rows) : [];
                const addBar = (anchor, kind, alignRight = false) => {
                    const rect = anchor.getBoundingClientRect();
                    if (rect.width < 2 || rect.height < 2) return;
                    const bar = document.createElement('i');
                    const pill = kind === 'badge';
                    bar.className = pill ? 'admin-shimmer admin-shimmer--pill' : 'admin-shimmer';
                    const width = Math.min(rect.width, pill ? 72 : kind === 'label' ? 76 : 120, rect.width * (pill ? .92 : .72));
                    const height = Math.min(rect.height, pill ? 20 : 12);
                    bar.style.cssText = 'position:absolute;left:' + (rect.left - box.left + (alignRight ? rect.width - width : 0)) + 'px;top:' + (rect.top - box.top + (rect.height - height) / 2) + 'px;width:' + width + 'px;height:' + height + 'px';
                    shapes.appendChild(bar);
                };
                rows.forEach((row) => {
                    const rowRect = row.getBoundingClientRect();
                    if (rowRect.width < 2 || rowRect.height < 2) return;
                    Array.from(row.cells).forEach((cell) => {
                        const label = cell.querySelector(':scope > .fi-ta-cell-label');
                        if (label) addBar(label, 'label');
                        const anchor = cell.querySelector('.fi-badge, .fi-ta-actions, .fi-ta-cell-content, .fi-ta-checkbox, input') || cell;
                        const badge = anchor.matches('.fi-badge') || !!anchor.querySelector('.fi-badge');
                        const right = anchor.closest('.fi-align-end') || anchor.querySelector('.fi-align-end') || ['right', 'end'].includes(getComputedStyle(anchor).textAlign);
                        addBar(anchor, badge ? 'badge' : 'value', !!right);
                    });
                    const line = document.createElement('span');
                    line.className = 'admin-ta-skeleton-divider';
                    line.style.top = Math.max(0, rowRect.bottom - box.top - 1) + 'px';
                    shapes.appendChild(line);
                });
                if (!shapes.childElementCount) {
                    const fallback = document.createElement('span');
                    fallback.className = 'admin-ta-skeleton-pending admin-shimmer';
                    shapes.appendChild(fallback);
                }
                bounds.appendChild(shapes);
            };

            const buildTableOverlay = (ctn) => {
                const overlay = document.createElement('div');
                overlay.className = 'admin-ta-skeleton-overlay';
                overlay.setAttribute('tabindex', '-1');
                const status = document.createElement('span');
                status.className = 'fi-sr-only';
                status.setAttribute('role', 'status');
                status.textContent = 'Đang tải dữ liệu bảng…';
                const shapes = document.createElement('div');
                shapes.dataset.adminTaShapes = '';
                shapes.setAttribute('aria-hidden', 'true');
                overlay.append(status, shapes);
                drawTableMask(ctn, overlay);
                return overlay;
            };

            const cleanupDetachedTables = () => {
                activeTableTrackers.forEach((tracker) => {
                    if (! tracker.ctn.isConnected) {
                        tracker.destroy();
                        activeTableTrackers.delete(tracker);
                    }
                });
            };

            const attachTableObserver = (ctn) => {
                if (observedTables.has(ctn)) {
                    return;
                }
                observedTables.add(ctn);

                const tState = { delayTimer: null, fadeTimer: null, overlay: null, region: null, restoreInert: false };
                const unlockTableBody = () => {
                    if (tState.region && tState.restoreInert) tState.region.inert = false;
                    tState.region = null;
                    tState.restoreInert = false;
                };
                const lockTableBody = () => {
                    const region = tableRecordRegion(ctn);
                    if (region === tState.region) return;
                    unlockTableBody();
                    if (!region) return;
                    // Never move focus from search, filters, column controls, or pagination.
                    if (region.contains(document.activeElement)) tState.overlay.focus({ preventScroll: true });
                    tState.restoreInert = !region.inert;
                    region.inert = true;
                    tState.region = region;
                };
                const geometry = new ResizeObserver(() => {
                    if (tState.overlay?.isConnected && isTableBusy()) drawTableMask(ctn, tState.overlay);
                });

                const clearTableTimers = () => {
                    clearTimeout(tState.delayTimer);
                    clearTimeout(tState.fadeTimer);
                    tState.delayTimer = null;
                    tState.fadeTimer = null;
                };

                const removeTableOverlay = () => {
                    unlockTableBody();
                    geometry.disconnect();
                    if (tState.overlay) {
                        tState.overlay.remove();
                        tState.overlay = null;
                    }
                    delete ctn.dataset.adminTaSkel;
                };

                const isTableBusy = () => (ctn.hasAttribute('aria-busy') && ctn.getAttribute('aria-busy') !== 'false')
                    || ctn.classList.contains('fi-ta-content-loading');

                const syncTableLoading = () => {
                    if (! ctn.isConnected) {
                        tracker.destroy();
                        activeTableTrackers.delete(tracker);
                        return;
                    }

                    const busy = isTableBusy();
                    if (busy) {
                        clearTimeout(tState.fadeTimer);
                        tState.fadeTimer = null;
                        if (tState.overlay?.isConnected) {
                            lockTableBody();
                            tState.overlay.classList.remove('is-leaving');
                            return;
                        }
                        if (tState.delayTimer) {
                            return;
                        }
                        tState.delayTimer = setTimeout(() => {
                            tState.delayTimer = null;
                            if (! ctn.isConnected || ! isTableBusy()) {
                                return;
                            }
                            const overlay = buildTableOverlay(ctn);
                            ctn.dataset.adminTaSkel = 'visible';
                            ctn.appendChild(overlay);
                            tState.overlay = overlay;
                            lockTableBody();
                            geometry.observe(ctn);
                            if (tState.region) geometry.observe(tState.region);
                        }, TABLE_DELAY_MS);
                        return;
                    }

                    clearTimeout(tState.delayTimer);
                    tState.delayTimer = null;

                    unlockTableBody();
                    if (! tState.overlay) {
                        return;
                    }

                    if (isReducedMotion() || FADE_MS <= 0) {
                        removeTableOverlay();
                        return;
                    }

                    tState.overlay.classList.add('is-leaving');
                    clearTimeout(tState.fadeTimer);
                    tState.fadeTimer = setTimeout(() => {
                        removeTableOverlay();
                    }, FADE_MS);
                };

                const observer = new MutationObserver(syncTableLoading);
                observer.observe(ctn, {
                    attributes: true,
                    attributeFilter: ['aria-busy', 'class'],
                });

                const tracker = {
                    ctn,
                    destroy: () => {
                        observer.disconnect();
                        clearTableTimers();
                        removeTableOverlay();
                    },
                };
                activeTableTrackers.add(tracker);
                syncTableLoading();
            };

            const attachAllTables = () => {
                cleanupDetachedTables();
                document.querySelectorAll('.fi-ta-content-ctn').forEach(attachTableObserver);
            };

            attachAllTables();
            document.addEventListener('alpine:initialized', attachAllTables, { once: true });

            window.__shopeeAdminSkeleton = {
                resolveRoute,
                showRecovery,
                cancelActiveNavigation: () => {
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                },
                hide: () => {
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                },
                attachTables: attachAllTables,
                timing: { DELAY_MS, TABLE_DELAY_MS, MIN_SHOW_MS, FADE_MS, LONG_LOAD_MS, TIMEOUT_MS },
            };
        })();
    </script>
@endif
