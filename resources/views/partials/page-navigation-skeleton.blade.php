@php
    $shellAffiliateLocked = $affiliateIdLocked
        ?? ($setting->effectiveShopeeFallbackAffiliateId() !== null
            || \Illuminate\Support\Facades\Cache::remember(
                'shell.affiliate_account_exists',
                30,
                static fn (): bool => \App\Models\AffiliateAccount::query()->where('is_active', true)->exists()
            ));
    $shellTermsVersion = \Illuminate\Support\Facades\Cache::remember(
        'shell.current_terms_version',
        30,
        static fn (): ?string => \App\Models\LegalDocument::query()
            ->where('kind', 'terms')
            ->whereNotNull('published_at')
            ->where('effective_at', '<=', now())
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->value('version')
    );
    $shellTelegramEnabled = $setting->isTelegramWidgetEnabled();
    $shellSocial = $setting->isGoogleConfigured() || $shellTelegramEnabled;
@endphp
<template id="page-navigation-template">
    <div data-page-skeleton class="page-loading-shell">
        @foreach(config('seo.voucher_categories') as $slug => $topic)<span hidden data-shell-voucher-topic="{{ $slug }}" data-title="{{ $topic['title'] }}" data-guide="{{ $topic['guide'] }}" data-category="{{ $topic['category'] }}"></span>@endforeach
        <p class="sr-only" role="status">Đang tải nội dung trang…</p>
        <div data-page-variant="converter" class="sp-converter-page sp-converter-page--home">
            <section class="sp-conv-card"><div class="converter-surface">
                @include('partials.converter-hero', ['converterSettings' => $setting, 'isShell' => true])
                <div class="commerce-form sp-conv-form"><div class="sp-input-block">
                    <span class="sp-input-label">Link sản phẩm</span>
                    <div class="sp-input-action-row"><div class="sp-input-shell"><x-ui-icon name="link" /><input type="text" class="sp-shopee-textarea" disabled placeholder="Dán link tại đây"><button type="button" class="sp-paste-btn" data-shell-converter-paste disabled><x-ui-icon name="clipboard" /> Dán</button></div><button class="btn btn-primary sp-conv-submit" disabled>Tạo link hoàn tiền <x-ui-icon name="arrow" /></button></div>
                </div>@if($authUser?->is_admin)<details class="converter-admin"><summary><span>Tùy chọn nâng cao</span><x-ui-icon name="chevron" /></summary></details>@endif
                @guest<p class="converter-account-note"><x-ui-icon name="wallet" /><span><a class="text-link" href="{{ route('login') }}">Đăng nhập</a> trước khi tạo link để nhận hoàn tiền.</span></p>@endguest</div>
            </div></section>
            @include('partials.converter-trust-strip')
            @auth
                <section class="converter-member"><section class="sp-panel-card member-links"><div class="sp-panel-head"><h2 class="section-title">Link gần đây</h2><button class="btn btn-ghost btn-sm" disabled><x-ui-icon name="refresh" /> Làm mới</button></div><x-shimmer-rows variant="compact" :rows="5" /></section></section>
            @else
                @include('partials.converter-guide-sections', ['converterSettings' => $setting])
            @endauth
        </div>
        @foreach(['check-price' => ['Check giá sản phẩm', 'Dán link sản phẩm để tra cứu giá ghi nhận mới nhất trước khi mua.', 'Check giá'], 'check-cashback' => ['Check hoàn tiền mua sắm', 'Dán link sản phẩm để xem số tiền hoàn dự kiến trước khi mua.', 'Check hoàn tiền']] as $lookupKind => [$lookupTitle, $lookupSub, $lookupBtn])
            <div data-page-variant="{{ $lookupKind }}" class="sp-converter-page sp-converter-page--lookup">
                <nav aria-label="Đường dẫn" class="stone-breadcrumb">
                    <ol><li><span>Trang chủ</span></li><li aria-hidden="true">/</li><li><span aria-current="page">{{ $lookupTitle }}</span></li></ol>
                </nav>
                <section class="sp-conv-card space-y-5" aria-label="{{ $lookupTitle }}">
                    <div class="converter-surface">
                        <header class="sp-conv-hero">
                            <div class="sp-conv-hero-copy"><p class="page-title" data-shell-h1>{{ $lookupTitle }}</p><p class="sp-conv-subtitle">{{ $lookupSub }}</p></div>
                            <img src="{{ \App\Support\PublicAsset::url('brand/price-history.webp') }}"
                                srcset="{{ \App\Support\PublicAsset::url('brand/price-history-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/price-history.webp') }} 540w"
                                sizes="(max-width: 960px) 25vw, 210px" width="540" height="270" alt="" decoding="async" fetchpriority="high">
                        </header>
                        <div class="commerce-form sp-conv-form">
                            <span class="sp-input-label">Link sản phẩm</span>
                            <div class="sp-input-action-row">
                                <div class="sp-input-shell"><x-ui-icon name="link" /><input id="lookup-input" type="text" class="sp-url-input" disabled placeholder="Dán link sản phẩm hoặc link rút gọn…"></div>
                                <button type="button" class="btn btn-primary sp-conv-submit" disabled>{{ $lookupBtn }}</button>
                            </div>
                            <p class="field-hint">Miễn phí, không cần đăng nhập để tra cứu. Thao tác này không tạo link tiếp thị.</p>
                        </div>
                    </div>
                </section>
                <section class="cashback-faq" aria-labelledby="lookup-faq-heading">
                    <div class="shimmer page-skel-line" style="width: 180px; height: 1.25rem;"></div>
                    <div class="faq-list">
                        <div class="faq-item" style="padding: 14px 16px;"><div class="shimmer-soft page-skel-line page-skel-short"></div></div>
                        <div class="faq-item" style="padding: 14px 16px;"><div class="shimmer-soft page-skel-line page-skel-short"></div></div>
                    </div>
                    <p class="field-hint">Mua Sắm Hoàn Tiền là nền tảng độc lập, không phải website chính thức của sàn đối tác.</p>
                </section>
            </div>
        @endforeach
        <div data-page-variant="deals" class="deals-page sp-deals-enhanced">
            <nav aria-label="Đường dẫn" class="stone-breadcrumb deals-breadcrumb"><ol><li><span>Trang chủ</span></li><li aria-hidden="true">/</li><li aria-current="page">Săn deal</li></ol></nav>
            <header class="deals-intro">
                <div class="deals-intro-main">
                    <div class="deals-intro-copy"><p class="page-title" data-shell-h1>Săn deal hoàn tiền</p><p class="page-description">Khám phá sản phẩm ưu đãi và nhận hoàn tiền khi mua sắm.</p></div>
                    @guest<p class="deals-guest-note"><x-ui-icon name="info" /><span>Đăng nhập trước khi mở Shopee để tiền hoàn được ghi nhận vào ví của bạn.</span></p>@endguest
                </div>
                <img class="deals-intro-art"
                    src="{{ \App\Support\PublicAsset::url('brand/deals.webp') }}"
                    srcset="{{ \App\Support\PublicAsset::url('brand/deals-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/deals.webp') }} 540w"
                    sizes="(max-width: 960px) 25vw, 210px" width="540" height="270" alt="" decoding="async" fetchpriority="high">
            </header>
            @include('partials.flash-campaign-banner')
            <section class="deals-workspace">
                <div class="deals-header-bar"><nav class="stone-tabs"><a data-shell-deal-tab="products" data-active="true">Sản phẩm</a><a data-shell-deal-tab="campaigns">Chiến dịch</a><a data-shell-deal-tab="shops">Thương hiệu</a></nav></div>
                <div><div class="sp-search-bar"><div class="sp-search-field"><x-ui-icon name="search" class="sp-search-icon" /><input class="sp-search-input" data-shell-deals-query disabled placeholder="Tìm deal..."></div><button class="sp-search-btn" disabled><x-ui-icon name="search" /> Tìm</button></div>
                <div class="sp-storefront" data-shell-deals-kind="products">
                    <aside class="sp-sidebar"><details class="sp-filter-disclosure" open><summary><x-ui-icon name="filter" /> Bộ lọc</summary><div class="sp-deals-filter-form sp-price-form"><div class="sp-filter-group"><p class="sp-filter-title">Danh mục</p><select class="field-input" disabled><option>Tất cả danh mục</option></select><p class="sp-filter-hint">Từ khóa tìm kiếm được ưu tiên khi có cả hai.</p></div><div class="sp-filter-group"><p class="sp-filter-title">Khoảng giá (đ)</p><div class="sp-price-inputs"><input disabled placeholder="Từ"><span>-</span><input disabled placeholder="Đến"></div></div>@if(auth()->user()?->is_admin)<div class="sp-filter-group"><p class="sp-filter-title">Tỷ lệ hoàn dự kiến</p>@foreach(['Tất cả','Từ 2%','Từ 5%','Từ 10%'] as $label)<label class="sp-filter-radio"><input type="radio" disabled> {{ $label }}</label>@endforeach</div>@endif<div class="sp-filter-group"><p class="sp-filter-title">Đánh giá</p>@foreach(['Tất cả','Từ 4.5 ★','Từ 4.8 ★'] as $label)<label class="sp-filter-radio"><input type="radio" disabled> {{ $label }}</label>@endforeach</div><div class="sp-filter-actions"><button class="btn btn-secondary" disabled>Đặt lại</button><button class="btn btn-primary" disabled>Áp dụng</button></div></div></details></aside>
                    <div class="sp-main"><div class="sp-sort-bar"><span class="sp-sort-label">Sắp xếp</span><select data-shell-deals-sort class="sp-sort-select" disabled>@foreach(['1'=>'Phổ biến','2'=>'Tỷ lệ hoàn cao','5'=>'Bán chạy','price_asc'=>'Giá thấp đến cao (trang hiện tại)','price_desc'=>'Giá cao đến thấp (trang hiện tại)'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select><button class="btn btn-secondary sp-filter-trigger" disabled><x-ui-icon name="filter" /> Bộ lọc</button></div><div class="deals-result-region" data-deals-results><x-deals-loading variant="products" :compact="true" /></div></div>
                </div>
                @foreach(['campaigns','shops'] as $kind)<div data-shell-deals-kind="{{ $kind }}" hidden><div class="sp-sort-bar sp-sort-bar--standalone"><span class="sp-sort-label">Sắp xếp</span><select class="sp-sort-select" data-shell-deals-sort disabled><option value="1">Phổ biến</option><option value="2">Tỷ lệ hoàn cao</option></select></div><x-deals-loading :variant="$kind" :compact="true" /></div>@endforeach
                </div>
            </section>
        </div>
        <div data-page-variant="vouchers" class="voucher-page">
            <nav class="voucher-breadcrumb" aria-label="Đường dẫn"><span>Trang chủ</span><span aria-hidden="true">/</span><span data-shell-voucher-crumb-parent aria-current="page">Mã giảm giá</span><span data-shell-voucher-crumb-sep hidden aria-hidden="true">/</span><span data-shell-voucher-crumb hidden></span></nav>
            <header class="voucher-page-head">
                <div class="voucher-hero-copy">
                    <p class="page-title" data-shell-h1 data-shell-voucher-title>Mã giảm giá &amp; Voucher mua sắm</p>
                    <p class="page-description mt-2" data-shell-voucher-guide>Tra cứu mã giảm giá, freeship và hoàn xu kèm điều kiện áp dụng trước khi đặt hàng.</p>
                </div>
                <div class="voucher-hero-side">
                    <span class="voucher-official text-link" aria-hidden="true">Kho mã&nbsp;trên sàn đối tác <x-ui-icon name="external" /></span>
                    <img class="voucher-hero-art"
                        src="{{ \App\Support\PublicAsset::url('brand/vouchers.webp') }}"
                        srcset="{{ \App\Support\PublicAsset::url('brand/vouchers-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/vouchers.webp') }} 540w"
                        sizes="(max-width: 767px) 92px, 176px"
                        width="540" height="270" alt="" decoding="async" fetchpriority="high">
                </div>
            </header>
            <section class="voucher-board">
                <nav class="voucher-category-nav">@foreach(['all'=>'Tất cả','platform'=>'Toàn sàn','vip'=>'VIP','shop'=>'Shop','shipping'=>'Freeship','service'=>'Dịch vụ','scan'=>'Scan & Pay','other'=>'Khác'] as $key=>$label)<a data-shell-category="{{ $key }}" @if($loop->first) aria-current="page" @endif>{{ $label }}</a>@endforeach</nav>
                <nav hidden data-shell-voucher-topic-row class="voucher-topic-pills" aria-label="Chủ đề voucher"><span class="voucher-topic-chip" aria-hidden="true"><span class="shimmer-soft page-skel-count"></span></span><span class="voucher-topic-chip" aria-hidden="true"><span class="shimmer-soft page-skel-count"></span></span><span class="voucher-topic-chip" aria-hidden="true"><span class="shimmer-soft page-skel-count"></span></span></nav>
                <div class="voucher-toolbar"><div class="voucher-search"><div class="voucher-search-field"><x-ui-icon name="search" /><input data-shell-query class="field-input" disabled placeholder="Tìm mã, tên shop hoặc ưu đãi…"></div><select data-shell-type class="field-input" disabled><option value="all">Mọi ưu đãi</option><option value="discount">Giảm giá</option><option value="coin">Hoàn xu</option></select><select data-shell-voucher-status class="field-input" disabled>@foreach(['all'=>'Tất cả chưa hết hạn','active'=>'Trong thời hạn','upcoming'=>'Sắp diễn ra','unknown'=>'Chưa xác minh','expired'=>'Hết hạn / hết lượt'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select><button class="btn btn-primary" disabled>Tìm mã</button></div></div>
                <div data-voucher-results>
                    <div class="voucher-result-meta" aria-live="polite"><span><span class="shimmer-soft page-skel-count"></span> ưu đãi phù hợp</span><span>Thông tin cập nhật</span></div>
                    <x-voucher-loading />
                </div>
            </section>
        </div>
        @auth
        <div data-page-variant="orders" class="account-screen sp-account-page order-history">
            <header class="order-page-heading">
                <div><p class="page-title" data-shell-h1>Đơn hàng</p><p class="page-description mt-2">Theo dõi trạng thái và tiền hoàn từ các đơn mua sắm.</p></div>
                <div class="account-heading-aside">
                    <button type="button" class="btn btn-secondary" disabled><x-ui-icon name="help" /> Báo thiếu đơn</button>
                    <img src="{{ \App\Support\PublicAsset::url('brand/orders.webp') }}" srcset="{{ \App\Support\PublicAsset::url('brand/orders-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/orders.webp') }} 540w" sizes="(max-width: 639px) 88px, 108px" width="540" height="270" alt="" decoding="async" fetchpriority="high" class="account-heading-art">
                </div>
            </header>
            <section class="sp-orders-board"><div class="order-history-content">
                <div class="order-reconcile">
                    <div class="order-reconcile-meta">
                        <p class="sp-reconcile-time"><x-ui-icon name="clock" /><span>Đang chờ báo cáo đối soát từ sàn đối tác</span></p>
                    </div>
                    <button type="button" class="btn btn-ghost" disabled><x-ui-icon name="refresh" /> Làm mới</button>
                </div>
                <x-order-summary />
                <div class="order-workspace">
                    <nav class="stone-tabs order-tabs" aria-label="Lọc trạng thái đơn hàng">@foreach(\App\Services\OrderHistoryService::TABS as $key=>$label)<a data-shell-order-status="{{ $key }}" data-active="{{ $loop->first ? 'true' : 'false' }}">{{ $label }} <span class="order-tab-count"><span class="shimmer-soft page-skel-count"></span></span></a>@endforeach</nav>
                    <x-order-filters :skeleton="true" />
                    <div class="order-list-meta">
                        <p><span class="shimmer-soft page-skel-count"></span> đơn phù hợp</p>
                        <div class="inline-actions"><button type="button" class="btn btn-ghost" disabled>Xuất CSV <x-ui-icon name="external" /></button></div>
                    </div>
                    <div data-ajax-stage class="sp-orders-stage"><x-order-loading /></div>
                </div>
            </div></section>
        </div>
        <div data-page-variant="wallet" class="account-screen sp-account-page finance-wallet">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Ví tiền</p><p class="page-description mt-2">Quản lý số dư, giao dịch và rút tiền về ngân hàng.</p></div><button type="button" class="btn btn-ghost" disabled><x-ui-icon name="refresh" /> Làm mới</button></header>
            <div class="wallet-workspace finance-workspace">
                <x-wallet-summary />
                <section class="wallet-activity"><h2 class="section-title">Hoạt động ví</h2><nav class="stone-tabs order-tabs"><a data-shell-wallet-tab="ledger" data-active="true">Giao dịch</a><a data-shell-wallet-tab="withdrawals">Lịch sử rút tiền</a></nav>
                    @foreach(['ledger','withdrawals'] as $tab)<div data-shell-wallet-list="{{ $tab }}" @if($tab==='withdrawals') hidden @endif><x-wallet-filters :filters="['tab'=>$tab,'q'=>'','type'=>'all','bucket'=>'all','status'=>'all','range'=>'all','from'=>null,'to'=>null]" :skeleton="true" /><div class="order-list-meta"><p><span class="shimmer-soft page-skel-count"></span> kết quả</p><div class="inline-actions"><button type="button" class="btn btn-ghost" disabled>Xuất CSV <x-ui-icon name="external" /></button></div></div><x-wallet-loading :variant="$tab" /></div>@endforeach
                </section>
            </div>
        </div>
        <div data-page-variant="profile" class="account-screen sp-account-page stone-settings"><header class="order-page-heading"><div><p class="page-title" data-shell-h1>Tài khoản</p><p class="page-description mt-2">Quản lý thông tin cá nhân, bảo mật và tài khoản nhận tiền.</p></div></header><x-profile-loading /></div>
        <div data-page-variant="order-detail" class="account-screen sp-account-page order-history">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Chi tiết đơn hàng</p><p class="page-description mt-2">Theo dõi trạng thái đối soát và tiền hoàn của từng sản phẩm trong đơn.</p></div><button type="button" class="btn btn-secondary" disabled>Quay lại danh sách</button></header>
            <div class="order-detail-stack"><div class="order-detail-content" aria-hidden="true">
                <div class="order-detail-id"><div><p class="field-hint">Mã đơn hàng</p><div class="shimmer order-skel-line w-36 mt-1"></div></div><button type="button" class="btn btn-secondary btn-icon" disabled><x-ui-icon name="copy" /></button></div>
                <p class="field-hint"><span class="shimmer-soft order-skel-line w-48"></span></p>
                <section class="order-detail-item">
                    <div class="order-detail-item-head">
                        <div class="order-detail-thumb"><span class="shimmer-soft" style="width:100%;height:100%;display:block;"></span></div>
                        <div class="order-detail-item-title">
                            <div class="order-detail-badges"><span class="shimmer-soft" style="width:96px;height:24px;border-radius:999px;"></span><span class="shimmer-soft" style="width:112px;height:24px;border-radius:999px;"></span></div>
                            <h3 class="shimmer page-skel-line w-4/5"></h3>
                        </div>
                    </div>
                    <dl class="order-detail-values">@foreach(['Số lượng','Giá trị sản phẩm','Tiền hoàn hiện tại','Đã cộng vào ví'] as $dt)<div><dt>{{ $dt }}</dt><dd><span class="shimmer-soft page-skel-time"></span></dd></div>@endforeach</dl>
                    <dl class="order-detail-values order-detail-times">@foreach(['Ngày đặt','Hoàn thành trên sàn đối tác','Cộng vào ví lúc'] as $dt)<div><dt>{{ $dt }}</dt><dd><span class="shimmer-soft page-skel-time"></span></dd></div>@endforeach</dl>
                    <h4>Tiến độ hoàn tiền</h4>
                    <ol class="order-timeline">@foreach(['Đã ghi nhận đơn hàng','Sàn xác nhận','Đã cộng tiền vào ví'] as $stepLabel)<li data-stage="waiting"><span class="order-timeline-dot"><x-ui-icon name="clock" /></span><div><strong>{{ $stepLabel }}</strong><p class="field-hint shimmer-soft order-skel-line w-28"></p></div></li>@endforeach</ol>
                </section>
            </div></div>
        </div>
        <div data-page-variant="wallet-withdraw" class="account-screen sp-account-page withdrawal-page">
            <header class="withdrawal-heading">
                <div class="withdrawal-heading-main">
                    <span class="text-link">← Về ví tiền</span>
                    <p class="page-title" data-shell-h1>Rút tiền</p>
                    <p class="page-description">Chuyển số dư khả dụng về tài khoản ngân hàng đã lưu.</p>
                </div>
                <img src="{{ \App\Support\PublicAsset::url('brand/wallet.webp') }}" srcset="{{ \App\Support\PublicAsset::url('brand/wallet-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/wallet.webp') }} 540w" sizes="112px" width="540" height="270" alt="" decoding="async" fetchpriority="high" class="withdrawal-heading-art">
            </header>
            <div class="withdrawal-grid">
                <div class="withdrawal-card" aria-hidden="true">
                    <div class="commerce-form withdrawal-step">
                        <h2>Thông tin rút tiền</h2>
                        <div class="form-field"><span>Số tiền rút</span><div class="withdrawal-amount"><div class="field-input page-skel-value" style="min-height:64px;"><div class="shimmer page-skel-amount"></div></div><span aria-hidden="true">đ</span></div><div class="shimmer-soft order-skel-line w-36"></div><div class="wallet-quick-amounts">@for($i=0;$i<3;$i++)<button type="button" class="btn btn-secondary" disabled><span class="shimmer-soft page-skel-count"></span></button>@endfor</div></div>
                        <div class="withdrawal-destination">
                            <div class="withdrawal-destination-main">
                                <span class="bank-logo-box bank-logo-box--sm"><span class="shimmer-soft" style="width:100%;height:100%;display:block;"></span></span>
                                <div class="withdrawal-destination-info"><p class="field-hint">Tài khoản nhận tiền</p><div class="shimmer order-skel-line w-40"></div><div class="shimmer-soft order-skel-line w-48"></div></div>
                            </div>
                            <span class="text-link">Thay đổi</span>
                        </div>
                        <button type="button" class="btn btn-primary" disabled>Kiểm tra lệnh rút <x-ui-icon name="arrow" /></button>
                    </div>
                </div>
                <aside class="withdrawal-card withdrawal-summary" aria-hidden="true">
                    <h2>Tóm tắt lệnh rút</h2>
                    <dl>
                        <div><dt>Số dư khả dụng</dt><dd><span class="shimmer page-skel-time"></span></dd></div>
                        <div><dt>Phí rút</dt><dd><span class="shimmer-soft page-skel-count"></span></dd></div>
                        <div><dt>Số dư sau khi gửi</dt><dd>-</dd></div>
                        <div class="withdrawal-net"><dt>Dự kiến thực nhận</dt><dd><span class="shimmer page-skel-amount block mt-1"></span></dd></div>
                    </dl>
                    <p class="field-hint">Số tiền rút được tạm giữ khi gửi lệnh và hoàn lại vào số dư khả dụng nếu lệnh bị từ chối.</p>
                </aside>
            </div>
        </div>
        <div data-page-variant="wallet-withdrawal-detail" class="account-screen sp-account-page finance-wallet">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Chi tiết yêu cầu rút tiền</p></div><a class="btn btn-secondary" href="{{ route('wallet.index', ['tab' => 'withdrawals']) }}">Quay lại ví tiền</a></header>
            <div class="order-detail-stack"><div class="wallet-detail-content order-detail-content" aria-hidden="true">
                <div class="order-detail-item">
                    <div class="order-detail-id"><div><p class="field-hint">Mã lệnh rút</p><div class="shimmer order-skel-line w-36 mt-1"></div></div><button type="button" class="btn btn-ghost btn-icon" disabled><x-ui-icon name="copy" /></button></div>
                    <div class="wallet-receive"><div class="shimmer-soft order-skel-line w-28"></div><div class="shimmer page-skel-amount mt-1" style="height:2rem;"></div></div>
                    <dl class="order-detail-values">@foreach(['Ngân hàng','Số tài khoản','Chủ tài khoản','Phí rút','Số tiền sau phí'] as $dt)<div><dt>{{ $dt }}</dt><dd><span class="shimmer-soft page-skel-time"></span></dd></div>@endforeach</dl>
                    <ol class="order-timeline">@foreach(['Đã gửi yêu cầu','Trạng thái xử lý'] as $stepLabel)<li data-stage="waiting"><span class="order-timeline-dot"><x-ui-icon name="clock" /></span><div><strong>{{ $stepLabel }}</strong><p class="field-hint shimmer-soft order-skel-line w-28"></p></div></li>@endforeach</ol>
                </div>
            </div></div>
        </div>
        <div data-page-variant="wallet-transaction-detail" class="account-screen sp-account-page finance-wallet">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Chi tiết giao dịch</p></div><a class="btn btn-secondary" href="{{ route('wallet.index', ['tab' => 'ledger']) }}">Quay lại ví tiền</a></header>
            <div class="order-detail-stack"><div class="wallet-detail-content order-detail-content" aria-hidden="true">
                <div class="space-y-1.5"><h3 class="section-title shimmer-soft page-skel-line w-40"></h3><div class="shimmer-soft order-skel-line w-36"></div></div>
                <section class="order-detail-item"><div class="shimmer order-skel-line w-28"></div><dl class="order-detail-values">@foreach(['Số tiền','Số dư trước','Số dư sau','Thời gian'] as $dt)<div><dt>{{ $dt }}</dt><dd><span class="shimmer-soft page-skel-time"></span></dd></div>@endforeach</dl></section>
            </div></div>
        </div>
        <div data-page-variant="growth" class="account-screen sp-account-page growth-page">
            <header class="growth-hero">
                <div class="growth-hero-copy">
                    <p class="page-title" data-shell-h1>Ưu đãi thành viên</p>
                    <p class="page-description">Nhập mã ưu đãi, quản lý vé tăng hoàn tiền và theo dõi các mốc thưởng đang mở trên tài khoản của bạn.</p>
                    <div class="growth-hero-actions"><span class="btn btn-secondary"><x-ui-icon name="wallet" /> Ví tiền</span></div>
                </div>
                <img class="growth-hero-art" src="{{ \App\Support\PublicAsset::url('brand/vouchers.webp') }}" srcset="{{ \App\Support\PublicAsset::url('brand/vouchers-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/vouchers.webp') }} 540w" sizes="(max-width: 639px) 132px, 192px" width="540" height="270" alt="" decoding="async" fetchpriority="high">
            </header>
            <section class="finance-balance growth-checkin-card" aria-labelledby="checkin-heading">
                <div class="finance-main-balance">
                    <div>
                        <div class="flex flex-wrap items-center gap-2"><h2 id="checkin-heading" class="section-title">Chuỗi điểm danh 7 ngày</h2><span class="growth-streak-pill num-tabular"><x-ui-icon name="flame" /> <span class="shimmer-soft page-skel-count"></span>/7 ngày</span></div>
                        <p class="field-hint mt-1">Điểm danh liên tiếp để nhận thưởng vào ví Khả dụng và mở khóa vé tăng hoàn tiền mốc Ngày 3 &amp; Ngày 7.</p>
                    </div>
                    <div><span class="btn btn-primary" aria-disabled="true"><x-ui-icon name="sparkles" /> Điểm danh hôm nay</span></div>
                </div>
                <ol class="growth-streak-grid" aria-hidden="true">@for($i=0;$i<7;$i++)<li class="growth-streak-day"><span class="shimmer-soft order-skel-line w-12"></span><strong class="shimmer-soft page-skel-count"></strong><span class="shimmer-soft page-skel-line page-skel-short"></span></li>@endfor</ol>
            </section>
            <div class="growth-two-col">
                <section class="sp-panel-card growth-promo-card" aria-hidden="true">
                    <div class="sp-panel-head"><div><h2 class="section-title">Nhập mã khuyến mãi</h2><p class="field-hint mt-1">Đổi mã thưởng tiền ví hoặc vé tăng hoàn tiền trực tiếp vào tài khoản của bạn.</p></div></div>
                    <div class="commerce-form"><div class="form-field"><span>Mã khuyến mãi</span><div class="shimmer-soft" style="height:46px;border-radius:var(--radius-control);"></div></div><div class="shimmer-soft page-skel-line page-skel-short"></div></div>
                </section>
                <section class="sp-panel-card" aria-hidden="true">
                    <div class="sp-panel-head"><div><h2 class="section-title">Vé tăng hoàn tiền của bạn</h2><p class="field-hint mt-1">Các vé đang hiệu lực sẽ được cộng thêm vào tiền hoàn của đơn mua sắm.</p></div></div>
                    @for($i=0;$i<2;$i++)<div class="shimmer-soft order-skel-line w-full mb-3"></div>@endfor
                </section>
            </div>
        </div>
        @endauth
        <div data-page-variant="referrals" class="account-screen sp-account-page growth-page">
            <header class="growth-hero">
                <div class="growth-hero-copy">
                    <p class="page-title" data-shell-h1>Mời bạn bè</p>
                    <p class="page-description">Chia sẻ link mời để bạn bè mua sắm online nhận hoàn tiền về ngân hàng. Cơ chế phẳng 1 cấp; tỷ lệ hoa hồng theo hạng, điều kiện, thời hạn hưởng thưởng và số tiền thưởng đều hiển thị rõ.</p>
                    @auth<div class="growth-hero-actions"><span class="btn btn-secondary"><x-ui-icon name="wallet" /> Ví tiền</span></div>@endauth
                </div>
            </header>
            @guest
                <section class="finance-balance growth-ref-guest" aria-hidden="true">
                    <div class="growth-ref-guest-copy">
                        <h2 class="section-title">Chia sẻ công cụ hoàn tiền mua sắm miễn phí</h2>
                        <p class="page-description mt-1">Đăng nhập để nhận đường dẫn mời cá nhân và mã QR. Không yêu cầu nạp tiền, không phân tầng nhiều cấp.</p>
                    </div>
                    <div class="inline-actions"><span class="btn btn-primary">Đăng nhập để lấy link mời <x-ui-icon name="arrow" /></span></div>
                </section>
            @else
                <section class="finance-balance growth-ref-hero" aria-labelledby="ref-share-heading">
                    <div class="growth-ref-main">
                        <div class="growth-ref-head">
                            <div><h2 id="ref-share-heading" class="section-title">Link mời của bạn</h2><p class="field-hint mt-1">Gửi link hoặc mã mời cho bạn bè trước khi họ tạo tài khoản.</p></div>
                            <span class="btn btn-secondary btn-sm growth-code-pill">Mã mời: <span class="shimmer-soft page-skel-count"></span></span>
                        </div>
                        <div class="form-field"><span>Đường dẫn mời cá nhân</span><div class="field-input shimmer-soft" style="min-height:46px;"></div></div>
                        <div class="growth-share-actions" role="group" aria-label="Chia sẻ link mời">
                            <span class="btn btn-primary"><x-ui-icon name="copy" /> Sao chép link mời</span>
                            <span class="btn btn-secondary"><x-ui-icon name="share" /> Chia sẻ</span>
                        </div>
                    </div>
                    <aside class="growth-qr-box" aria-label="Mã QR link mời">
                        <div class="growth-qr-frame shimmer-soft" style="width:148px;height:148px;" role="img" aria-label="Đang tạo mã QR"></div>
                    </aside>
                </section>
                <section class="sp-panel-card growth-tier-panel" aria-hidden="true">
                    <div class="sp-panel-head"><div><h2 class="section-title">Hạng cộng tác viên &amp; tỷ lệ thưởng</h2></div></div>
                    <dl class="growth-kpi-grid growth-kpi-grid--3">@for($i=0;$i<3;$i++)<div class="growth-kpi-card"><dt class="shimmer-soft page-skel-line page-skel-short"></dt><dd class="shimmer page-skel-amount"></dd></div>@endfor</dl>
                </section>
                <section class="sp-panel-card growth-kpi-panel" aria-hidden="true">
                    <div class="sp-panel-head"><div><h2 class="section-title">Hiệu quả giới thiệu</h2></div></div>
                    <dl class="growth-kpi-grid">@for($i=0;$i<5;$i++)<div class="growth-kpi-card"><dt class="shimmer-soft page-skel-line page-skel-short"></dt><dd class="shimmer page-skel-amount"></dd></div>@endfor</dl>
                </section>
            @endguest
        </div>
        <div data-page-variant="vip" class="account-screen sp-account-page growth-page">
            <header class="growth-hero">
                <div class="growth-hero-copy">
                    <p class="page-title" data-shell-h1>Gói thành viên VIP</p>
                    <p class="page-description">Tùy chọn cộng thêm thưởng hoàn tiền trên các đơn mua sắm đặt trong thời gian gói còn hạn. Tài khoản miễn phí vẫn đổi link và rút tiền bình thường.</p>
                    @auth<div class="growth-hero-actions"><span class="btn btn-secondary"><x-ui-icon name="wallet" /> Số dư ví: <span class="shimmer-soft page-skel-count"></span></span></div>@endauth
                </div>
                <img class="growth-hero-art" src="{{ \App\Support\PublicAsset::url('brand/wallet.webp') }}" srcset="{{ \App\Support\PublicAsset::url('brand/wallet-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/wallet.webp') }} 540w" sizes="(max-width: 639px) 132px, 192px" width="540" height="270" alt="" decoding="async" fetchpriority="high">
            </header>
            <section class="space-y-4" aria-labelledby="vip-plans-heading">
                <h2 id="vip-plans-heading" class="section-title">Các gói hiện có</h2>
                <div class="growth-pricing-grid" aria-hidden="true">
                    @for($i=0;$i<3;$i++)<article class="growth-plan-card"><div class="growth-plan-head"><div><div class="shimmer page-skel-line w-1/2 mb-2"></div><div class="shimmer page-skel-amount"></div></div></div><div class="space-y-2">@for($j=0;$j<4;$j++)<div class="shimmer-soft page-skel-line"></div>@endfor</div><span class="btn btn-primary" aria-disabled="true">Chọn gói</span></article>@endfor
                </div>
            </section>
            <section class="sp-panel-card space-y-4" aria-hidden="true"><div class="shimmer page-skel-line w-56"></div><div class="space-y-2">@for($i=0;$i<4;$i++)<div class="shimmer-soft page-skel-line"></div>@endfor</div></section>
        </div>
        @foreach(['login','register'] as $kind)
            <section data-page-variant="{{ $kind }}" class="auth-layout stone-auth">
                <header class="auth-heading"><p class="page-title" data-shell-h1>{{ $kind === 'login' ? 'Đăng nhập' : 'Tạo tài khoản' }}</p><p class="page-description">{{ $kind === 'login' ? 'Đăng nhập để theo dõi đơn và quản lý tiền hoàn.' : 'Tạo tài khoản để theo dõi đơn mua sắm và nhận tiền hoàn vào ví.' }}</p></header>
                @if($shellSocial)
                    <div class="auth-providers">
                        @if($setting->isGoogleConfigured())<span class="btn btn-secondary auth-google w-full"><x-provider-logo provider="google" /><span>Tiếp tục với Google</span></span>@endif
                        @if($shellTelegramEnabled)<div class="auth-telegram-options"><span class="btn btn-secondary auth-telegram-trigger w-full"><x-provider-logo provider="telegram" /><span>Tiếp tục với Telegram</span></span><p class="field-hint text-center auth-telegram-status" hidden></p></div>@endif
                        <p class="auth-divider"><span>Hoặc dùng email</span></p>
                    </div>
                @endif
                <div class="commerce-form">
                    @if($kind === 'register')<x-auth-field id="register_name" name="name" label="Tên hiển thị" :shell="true" />@endif
                    <x-auth-field :id="$kind.'_email'" name="email" label="Email" type="email" :shell="true" />
                    <x-auth-field :id="$kind.'_password'" name="password" label="Mật khẩu" type="password" :hint="$kind === 'register' ? 'Tối thiểu 8 ký tự. Có thể dùng một cụm từ dài dễ nhớ.' : null" :shell="true" />
                    @if($kind === 'register')
                        <x-auth-field id="register_password_confirmation" name="password_confirmation" label="Xác nhận mật khẩu" type="password" :shell="true" />
                        @if($setting->isReferralEnabled())
                            <details class="auth-ref-disclosure"><summary><span>Bạn có mã từ bạn bè? (không bắt buộc)</span><x-ui-icon name="chevron" /></summary></details>
                        @endif
                        <div class="auth-field auth-terms-box"><label class="auth-terms-label"><input type="checkbox" disabled><span>Tôi đã đọc và đồng ý với Điều khoản sử dụng{{ $shellTermsVersion ? ' '.$shellTermsVersion : '' }}. Tôi đã được thông báo về Chính sách bảo mật.</span></label></div>
                    @else
                        <div class="auth-options"><label class="check-field"><input type="checkbox" disabled><span>Ghi nhớ đăng nhập</span></label><span class="text-link">Quên mật khẩu?</span></div>
                    @endif
                    <button class="btn btn-primary w-full" disabled>{{ $kind === 'login' ? 'Đăng nhập' : 'Tạo tài khoản' }}</button>
                </div>
                @if($shellSocial)<p class="auth-legal-note">Bằng cách tiếp tục với Google hoặc Telegram, bạn đồng ý với <span class="text-link">Điều khoản sử dụng</span> và xác nhận đã đọc <span class="text-link">Chính sách bảo mật</span>.</p>@endif
                @if($kind === 'login')<p class="auth-switch">Chưa có tài khoản? <span class="text-link">Đăng ký miễn phí</span></p>@endif
                @if($kind === 'register')<p class="auth-switch">Đã có tài khoản? <span class="text-link">Đăng nhập</span></p>@endif
            </section>
        @endforeach
        <section data-page-variant="forgot" class="auth-layout stone-auth">
            <header class="auth-heading"><p class="page-title" data-shell-h1>Quên mật khẩu?</p><p class="page-description">Nhập email đăng nhập để nhận liên kết đặt lại mật khẩu.</p></header>
            <div class="commerce-form">
                <x-auth-field id="forgot_shell_email" name="email" label="Email" type="email" :shell="true" />
                <button class="btn btn-primary w-full" disabled>Gửi liên kết đặt lại mật khẩu</button>
            </div>
            <p class="auth-legal-note">Lưu ý: Nếu không thấy email trong Hộp thư đến sau 1-2 phút, vui lòng kiểm tra thêm mục <strong>Thư rác (Spam)</strong>.</p>
            <p class="auth-notice">Hoặc đăng nhập bằng Google hoặc Telegram đã liên kết. Nếu cần hỗ trợ thêm, <span class="text-link">liên hệ hỗ trợ</span>.</p>
            <p class="auth-switch"><span class="text-link">Quay lại đăng nhập</span></p>
        </section>
        @foreach([
            'legal-privacy' => ['Chính sách bảo mật và dữ liệu cá nhân', null],
            'legal-terms' => ['Điều khoản sử dụng', null],
            'about' => ['Giới thiệu nền tảng Mua Sắm Hoàn Tiền', '1. Nền tảng hoạt động như thế nào?'],
            'cashback-policy' => ['Điều kiện nhận hoàn tiền mua sắm', '1. Ghi nhận đơn hàng'],
            'contact' => ['Liên hệ hỗ trợ', '1. Thông tin liên hệ'],
            'guides' => ['Hướng dẫn hoàn tiền mua sắm', '1. Bắt đầu mua sắm'],
            'guide-category' => ['Chủ đề hướng dẫn', '1. Bắt đầu mua sắm'],
        ] as $docKind => [$docTitle, $firstHeading])
            @php
                $docHasHero = in_array($docKind, ['about', 'guides', 'guide-category'], true);
            @endphp
            <article data-page-variant="{{ $docKind }}" class="legal-document w-full mx-auto max-w-6xl space-y-7">
                <div class="space-y-4">
                    <nav aria-label="Đường dẫn" class="stone-breadcrumb">
                        <ol>
                            <li><span>Trang chủ</span></li>
                            <li aria-hidden="true">/</li>
                            <li><span aria-current="page">{{ $docTitle }}</span></li>
                        </ol>
                    </nav>
                    @if($docHasHero)
                        <header @class(['stone-doc-hero', 'stone-doc-hero--compact' => $docKind === 'about'])>
                            <div class="stone-doc-hero-copy">
                                <p class="page-title" data-shell-h1>{{ $docTitle }}</p>
                                <p class="page-description max-w-[64ch]"><span class="shimmer-soft page-skel-line page-skel-short"></span></p>
                            </div>
                            <img class="stone-doc-hero-art" src="{{ \App\Support\PublicAsset::url('brand/guides.webp') }}" srcset="{{ \App\Support\PublicAsset::url('brand/guides-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/guides.webp') }} 540w" sizes="{{ $docKind === 'about' ? '(max-width: 960px) 22vw, 164px' : '(max-width: 960px) 25vw, 210px' }}" width="540" height="270" alt="" decoding="async" fetchpriority="high">
                        </header>
                    @else
                        <header class="space-y-3 border-b border-[var(--border)] pb-6">
                            <p class="page-title" data-shell-h1>{{ $docTitle }}</p>
                            <p class="page-description max-w-[68ch]"><span class="shimmer-soft page-skel-line page-skel-short"></span></p>
                        </header>
                    @endif
                </div>
                <div class="legal-document-grid">
                    <nav aria-label="Mục lục" class="legal-toc">
                        <h2 class="section-title legal-toc-heading">Mục lục</h2>
                        <button type="button" class="legal-toc-toggle" aria-expanded="false"><span><strong>Mục lục</strong></span><x-ui-icon name="chevron" /></button>
                        <ol id="legal-toc-list" aria-hidden="true">@for($i=0;$i<8;$i++)<li style="min-height:44px;display:flex;align-items:center;"><span class="shimmer-soft page-skel-line"></span></li>@endfor</ol>
                    </nav>
                    <div class="space-y-7 min-w-0">
                        @if($firstHeading)
                            <section class="space-y-3"><h2 class="section-title">{{ $firstHeading }}</h2><div class="space-y-2" aria-hidden="true"><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line page-skel-short"></div></div></section>
                        @endif
                        @for($i=0;$i<3;$i++)<section class="space-y-3" aria-hidden="true"><div class="shimmer-soft page-skel-line page-skel-short"></div><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line"></div></section>@endfor
                    </div>
                </div>
            </article>
        @endforeach
        <section data-page-variant="privacy-center" class="mx-auto max-w-4xl space-y-6 w-full">
            <div class="space-y-3">
                <nav aria-label="Đường dẫn" class="stone-breadcrumb">
                    <ol><li><span>Trang chủ</span></li><li aria-hidden="true">/</li><li><span aria-current="page">Trung tâm quyền riêng tư</span></li></ol>
                </nav>
                <header class="space-y-3 border-b border-[var(--border)] pb-5"><p class="page-title" data-shell-h1>Trung tâm quyền riêng tư</p><p class="page-description">Quản lý lựa chọn thống kê, điều khoản và yêu cầu về dữ liệu cá nhân của bạn.</p></header>
            </div>
            <section class="legal-panel space-y-4">
                <h2 class="section-title">Lựa chọn quyền riêng tư</h2>
                <div class="privacy-setting"><div><strong>Cookie thiết yếu</strong><p>Duy trì phiên đăng nhập, bảo mật và vận hành.</p></div><span class="record-status" data-tone="success">Luôn bật</span></div>
                <div class="privacy-setting"><div><strong>Thống kê nội bộ</strong><p>Số liệu tổng hợp, không tạo hồ sơ truy cập cá nhân.</p></div><span class="record-status"><span class="shimmer-soft page-skel-count"></span></span></div>
                <div class="space-y-2.5 border-t border-[var(--border)] pt-3"><h3 class="text-sm font-semibold text-[var(--foreground)]">Google Analytics tùy chọn</h3><p class="text-sm text-[var(--muted-foreground)]">Lựa chọn áp dụng cho trình duyệt này. Từ chối không ảnh hưởng quyền hoàn tiền.</p><button type="button" class="btn btn-secondary" disabled>Quản lý lựa chọn Analytics</button></div>
                <div class="border-t border-[var(--border)] pt-2"><span class="text-link inline-flex min-h-11 items-center text-sm">Đọc chính sách bảo mật</span></div>
            </section>
            @auth
                @foreach(['Chấp thuận điều khoản','Tải bản sao dữ liệu','Gửi yêu cầu hoặc khiếu nại','Yêu cầu của tôi'] as $heading)<section class="legal-panel space-y-3"><h2 class="section-title">{{ $heading }}</h2><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line page-skel-short"></div></section>@endforeach
            @else
                <section class="legal-panel space-y-4"><h2 class="section-title">Quyền đối với dữ liệu cá nhân</h2><p class="text-sm leading-relaxed text-[var(--muted-foreground)]">Đăng nhập để gửi và theo dõi yêu cầu truy cập, chỉnh sửa, cung cấp, xóa dữ liệu hoặc khiếu nại. Nếu không thể đăng nhập hoặc là người đại diện, liên hệ trực tiếp để được hướng dẫn xác minh.</p><div class="flex flex-wrap items-center gap-3"><span class="btn btn-primary">Đăng nhập</span><span class="btn btn-secondary">Liên hệ hỗ trợ</span></div></section>
            @endauth
        </section>
        <section data-page-variant="privacy-request" class="mx-auto max-w-3xl space-y-6 w-full">
            <div class="space-y-4">
                <nav aria-label="Đường dẫn" class="stone-breadcrumb">
                    <ol><li><span>Trang chủ</span></li><li aria-hidden="true">/</li><li><span>Trung tâm quyền riêng tư</span></li><li aria-hidden="true">/</li><li><span aria-current="page">Chi tiết yêu cầu</span></li></ol>
                </nav>
                <header class="space-y-4 border-b border-[var(--border)] pb-5">
                    <div class="flex flex-wrap items-center justify-between gap-2"><p class="page-title" data-shell-h1>Theo dõi yêu cầu dữ liệu cá nhân</p><span class="text-link inline-flex min-h-11 items-center text-sm">Quay lại trung tâm quyền riêng tư</span></div>
                    <dl class="grid gap-3 sm:grid-cols-2" aria-hidden="true">
                        <div class="stone-card space-y-2"><dt class="text-xs font-medium text-[var(--muted-foreground)]">Mã yêu cầu</dt><dd><div class="shimmer page-skel-line w-4/5"></div></dd></div>
                        <div class="stone-card space-y-2"><dt class="text-xs font-medium text-[var(--muted-foreground)]">Trạng thái</dt><dd><span class="record-status"><span class="shimmer-soft page-skel-count"></span></span></dd></div>
                    </dl>
                </header>
            </div>
            <section class="legal-panel space-y-3"><h2 class="section-title">Nội dung</h2><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line page-skel-short"></div></section>
            <section class="legal-panel space-y-4"><h2 class="section-title">Lịch sử xử lý</h2><ol class="editorial-timeline">@for($i=0;$i<2;$i++)<li class="space-y-1.5"><div class="shimmer-soft page-skel-line w-40"></div><div class="shimmer-soft page-skel-line page-skel-short"></div></li>@endfor</ol></section>
        </section>
        <article data-page-variant="guide-article" class="mx-auto w-full space-y-6 max-w-5xl">
            <div class="space-y-4">
                <nav aria-label="Đường dẫn" class="stone-breadcrumb">
                    <ol><li><span>Trang chủ</span></li><li aria-hidden="true">/</li><li><span>Hướng dẫn</span></li><li aria-hidden="true">/</li><li class="min-w-0 truncate"><span aria-current="page">Hướng dẫn mua sắm</span></li></ol>
                </nav>
                <header class="space-y-4 border-b border-[var(--border)] pb-6">
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span class="editorial-tag"><span class="shimmer-soft page-skel-count"></span></span>
                        <span class="record-status num-tabular"><x-ui-icon name="clock" /><span>~<span class="shimmer-soft page-skel-count"></span> phút đọc</span></span>
                    </div>
                    <p class="page-title max-w-[26ch]" data-shell-h1 data-shell-dynamic-title>Hướng dẫn mua sắm</p>
                    <p class="page-description max-w-[66ch]"><span class="shimmer-soft page-skel-line"></span></p>
                    <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                        <dl class="flex flex-wrap gap-x-5 gap-y-1.5 text-sm leading-6">
                            <div class="flex gap-1.5"><dt class="text-[var(--muted-foreground)]">Tác giả</dt><dd><span class="shimmer-soft page-skel-time"></span></dd></div>
                            <div class="flex gap-1.5"><dt class="text-[var(--muted-foreground)]">Xuất bản</dt><dd><span class="shimmer-soft page-skel-time"></span></dd></div>
                            <div class="flex gap-1.5"><dt class="text-[var(--muted-foreground)]">Cập nhật</dt><dd><span class="shimmer-soft page-skel-time"></span></dd></div>
                        </dl>
                        <button type="button" class="btn btn-secondary btn-sm" disabled><x-ui-icon name="copy" /><span>Chia sẻ bài hướng dẫn</span></button>
                    </div>
                </header>
            </div>
            <div class="editorial-reader-grid editorial-reader-grid--toc">
                <nav aria-label="Mục lục bài viết" class="editorial-toc">
                    <details open>
                        <summary><span>Nội dung chính</span><x-ui-icon name="chevron" /></summary>
                        <ol>@for($i=0;$i<4;$i++)<li><a><span class="shimmer-soft page-skel-line"></span></a></li>@endfor</ol>
                    </details>
                </nav>
                <div class="editorial-reader-body min-w-0 space-y-8">
                    <div class="article-copy" aria-hidden="true">@for($i=0;$i<4;$i++)<p><span class="shimmer-soft page-skel-line" style="display:block;"></span><span class="shimmer-soft page-skel-line" style="display:block;"></span><span class="shimmer-soft page-skel-line page-skel-short" style="display:block;"></span></p>@endfor</div>
                    <aside class="legal-panel space-y-2 bg-[var(--muted)]" aria-hidden="true"><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line page-skel-short"></div></aside>
                </div>
            </div>
        </article>
        <section data-page-variant="price-index" class="mx-auto max-w-5xl space-y-6 w-full">
            <nav aria-label="Đường dẫn" class="stone-breadcrumb">
                <ol><li><span>Trang chủ</span></li><li aria-hidden="true">/</li><li><span aria-current="page">Lịch sử giá sản phẩm</span></li></ol>
            </nav>
            <header class="price-hero">
                <div class="price-hero-copy">
                    <p class="page-title" data-shell-h1>Lịch sử giá sản phẩm</p>
                    <p class="page-description max-w-2xl">So sánh các mốc giá ghi nhận trong 90 ngày gần đây. Giá có thể khác theo phân loại, voucher và thời điểm thanh toán.</p>
                    <span class="btn btn-primary" aria-disabled="true">Kiểm tra giá bằng link sản phẩm</span>
                </div>
                <img class="price-hero-art" src="{{ \App\Support\PublicAsset::url('brand/price-history.webp') }}" srcset="{{ \App\Support\PublicAsset::url('brand/price-history-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/price-history.webp') }} 540w" sizes="(max-width: 960px) 25vw, 210px" width="540" height="270" alt="" decoding="async" fetchpriority="high">
            </header>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2" aria-hidden="true">@for($i=0;$i<4;$i++)<article class="stone-card stone-card--interactive price-product-card"><div class="space-y-2.5"><h2 class="text-base font-semibold leading-snug"><span class="text-link inline-flex min-h-11 items-center"><span class="shimmer-soft page-skel-line w-48"></span></span></h2><div class="flex flex-wrap items-center gap-2"><span class="shimmer page-skel-amount"></span><span class="record-status"><span class="shimmer-soft page-skel-count"></span></span></div><div class="shimmer-soft order-skel-line w-44"></div></div><footer class="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--border)] pt-3 text-xs text-[var(--muted-foreground)]"><span class="shimmer-soft order-skel-line w-20"></span><span class="shimmer-soft order-skel-line w-28"></span></footer></article>@endfor</div>
        </section>
        <article data-page-variant="price-detail" class="mx-auto max-w-4xl space-y-6 w-full">
            <nav aria-label="Đường dẫn" class="stone-breadcrumb">
                <ol><li><span>Trang chủ</span></li><li aria-hidden="true">/</li><li><span>Lịch sử giá</span></li><li aria-hidden="true">/</li><li class="min-w-0 truncate"><span aria-current="page">Sản phẩm</span></li></ol>
            </nav>
            <header class="space-y-3 border-b border-[var(--border)] pb-5">
                <p class="page-title" data-shell-h1 data-shell-dynamic-title>Lịch sử giá sản phẩm</p>
                <div class="flex flex-wrap items-center gap-3"><button type="button" class="btn btn-secondary btn-sm" disabled><x-ui-icon name="copy" /><span>Chia sẻ lịch sử giá</span></button><p class="text-sm text-[var(--muted-foreground)]">Nguồn: AddLiveTag · Đồng bộ <span class="shimmer-soft page-skel-time"></span></p></div>
            </header>
            <div class="stone-card price-summary-callout" aria-hidden="true"><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line page-skel-short mt-2"></div></div>
            <dl class="stone-kpi-grid">@foreach(['Thấp nhất ghi nhận','Cao nhất ghi nhận','Trung bình các mốc ghi nhận'] as $label)<div class="stone-kpi"><dt>{{ $label }}</dt><dd><span class="shimmer page-skel-amount"></span></dd><p class="text-xs text-[var(--muted-foreground)]"><span class="shimmer-soft page-skel-count"></span></p></div>@endforeach</dl>
            <figure class="stone-card space-y-3"><div class="flex flex-wrap items-baseline justify-between gap-2"><figcaption class="section-title">Biến động giá ghi nhận</figcaption><span class="shimmer-soft page-skel-time"></span></div><div class="shimmer-soft aspect-[640/200] w-full" aria-hidden="true"></div></figure>
            <section class="space-y-3"><h2 class="section-title">Các mốc giá đã ghi nhận</h2><div class="price-table-wrap" aria-hidden="true"><table class="price-table"><thead><tr><th scope="col">Ngày</th><th scope="col" class="text-right">Giá (VNĐ)</th><th scope="col" class="text-right">Biến động</th></tr></thead><tbody>@for($i=0;$i<5;$i++)<tr><td><span class="shimmer-soft order-skel-line w-24"></span></td><td class="text-right"><span class="shimmer order-skel-line w-24"></span></td><td class="text-right"><span class="shimmer-soft order-skel-line w-16"></span></td></tr>@endfor</tbody></table></div></section>
        </article>
    </div>
</template>
