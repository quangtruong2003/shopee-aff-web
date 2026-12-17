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
            <header class="sp-conv-hero">
                <div class="sp-conv-hero-copy"><p class="page-title" data-shell-h1>{{ $setting->effectiveHomeHeroTitle() }}</p><p class="sp-conv-subtitle">{{ $setting->effectiveHomeHeroSubtitle() }}</p></div>
            </header>
            <section class="sp-conv-card"><div class="converter-surface">
                <div class="commerce-form sp-conv-form"><div class="sp-input-block">
                    <span class="sr-only">Link sản phẩm</span>
                    <div class="sp-input-action-row"><div class="sp-input-shell"><input type="text" class="sp-shopee-textarea" disabled placeholder="Dán link sản phẩm Shopee tại đây…"><button type="button" class="sp-paste-btn" data-shell-converter-paste disabled><x-ui-icon name="clipboard" /> Dán</button></div><button class="btn btn-primary sp-conv-submit" disabled>Tạo link hoàn tiền <x-ui-icon name="arrow" /></button></div>
                </div>@if($authUser?->is_admin || ! $shellAffiliateLocked)<details class="converter-admin"><summary><span>Tùy chọn nâng cao</span><x-ui-icon name="chevron" /></summary></details>@endif
                @guest<p class="converter-account-note"><a class="text-link" href="{{ route('login') }}">Đăng nhập</a> để ghi nhận tiền hoàn vào ví của bạn.</p>@endguest</div>
            </div></section>
            @auth
                <section class="converter-member"><section class="sp-panel-card member-links"><div class="sp-panel-head"><h2 class="section-title">Link gần đây</h2><button class="btn btn-ghost btn-sm" disabled><x-ui-icon name="refresh" /> Làm mới</button></div><x-shimmer-rows variant="compact" :rows="5" /></section></section>
            @else
                @include('partials.converter-guide-sections', ['converterSettings' => $setting])
            @endauth
        </div>
        @foreach(['check-price' => ['Check giá Shopee', 'Dán link sản phẩm để tra cứu giá ghi nhận mới nhất trước khi mua.', 'Check giá'], 'check-cashback' => ['Check hoàn tiền Shopee', 'Dán link sản phẩm để xem số tiền hoàn dự kiến trước khi mua.', 'Check hoàn tiền']] as $lookupKind => [$lookupTitle, $lookupSub, $lookupBtn])
            <div data-page-variant="{{ $lookupKind }}" class="sp-converter-page">
                <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]"><ol class="flex flex-wrap items-center gap-x-2 gap-y-1"><li><span class="inline-flex min-h-11 items-center">Trang chủ</span></li><li aria-hidden="true">/</li><li><span class="inline-flex min-h-11 items-center text-[var(--foreground)]">{{ $lookupTitle }}</span></li></ol></nav>
                <header class="sp-conv-hero"><div class="sp-conv-hero-copy"><p class="page-title" data-shell-h1>{{ $lookupTitle }}</p><p class="sp-conv-subtitle">{{ $lookupSub }}</p></div></header>
                <section class="sp-conv-card space-y-5">
                    <div class="commerce-form sp-conv-form">
                        <span class="sp-input-label">Link sản phẩm Shopee</span>
                        <div class="sp-input-action-row"><div class="sp-input-shell"><input type="text" class="sp-url-input" disabled placeholder="Dán link sản phẩm Shopee (shopee.vn, s.shopee.vn…)"></div><button class="btn btn-primary sp-conv-submit" disabled>{{ $lookupBtn }}</button></div>
                        <p class="field-hint">Miễn phí, không cần đăng nhập để tra cứu. Thao tác này không tạo link tiếp thị.</p>
                    </div>
                </section>
                <section class="cashback-faq" aria-hidden="true"><div class="shimmer-soft page-skel-line page-skel-short mb-3"></div><div class="faq-list"><div class="faq-item p-4 space-y-2"><div class="shimmer-soft page-skel-line page-skel-short"></div><div class="shimmer-soft page-skel-line"></div></div><div class="faq-item p-4"><div class="shimmer-soft page-skel-line page-skel-short"></div></div></div></section>
            </div>
        @endforeach
        <div data-page-variant="deals" class="deals-page sp-deals-enhanced">
            <nav aria-label="Đường dẫn" class="deals-breadcrumb"><ol><li><a class="text-link inline-flex items-center" href="{{ route('converter.index') }}">Trang chủ</a></li><li aria-hidden="true">/</li><li aria-current="page">Săn deal Shopee</li></ol></nav>
            <header class="deals-intro"><div class="deals-intro-main"><div class="deals-intro-copy"><p class="page-title" data-shell-h1>Săn deal Shopee hoàn tiền</p><p class="page-description">Khám phá sản phẩm ưu đãi và nhận hoàn tiền khi mua sắm.</p></div></div>
                @guest<p class="deals-guest-note"><x-ui-icon name="info" /><span>Đăng nhập trước khi mở Shopee để tiền hoàn được ghi nhận vào ví của bạn.</span></p>@endguest
            </header>
            <section class="deals-workspace">
                <div class="deals-header-bar"><nav class="stone-tabs"><a data-shell-deal-tab="products" data-active="true">Sản phẩm</a><a data-shell-deal-tab="campaigns">Chiến dịch</a><a data-shell-deal-tab="shops">Thương hiệu</a></nav></div>
                <div><div class="sp-search-bar"><div class="sp-search-field"><x-ui-icon name="search" class="sp-search-icon" /><input class="sp-search-input" data-shell-deals-query disabled placeholder="Tìm sản phẩm Shopee hoàn tiền cao..."></div><button class="sp-search-btn" disabled><x-ui-icon name="search" /> Tìm</button></div>
                <div class="sp-storefront" data-shell-deals-kind="products">
                    <aside class="sp-sidebar"><details class="sp-filter-disclosure" open><summary><x-ui-icon name="filter" /> Bộ lọc</summary><div class="sp-deals-filter-form sp-price-form"><div class="sp-filter-group"><p class="sp-filter-title">Danh mục</p><select class="field-input" disabled><option>Tất cả danh mục</option></select><p class="sp-filter-hint">Từ khóa tìm kiếm được ưu tiên khi có cả hai.</p></div><div class="sp-filter-group"><p class="sp-filter-title">Khoảng giá (đ)</p><div class="sp-price-inputs"><input disabled placeholder="Từ"><span>–</span><input disabled placeholder="Đến"></div></div>@if(auth()->user()?->is_admin)<div class="sp-filter-group"><p class="sp-filter-title">Tỷ lệ hoàn dự kiến</p>@foreach(['Tất cả','Từ 2%','Từ 5%','Từ 10%'] as $label)<label class="sp-filter-radio"><input type="radio" disabled> {{ $label }}</label>@endforeach</div>@endif<div class="sp-filter-group"><p class="sp-filter-title">Đánh giá</p>@foreach(['Tất cả','Từ 4.5 ★','Từ 4.8 ★'] as $label)<label class="sp-filter-radio"><input type="radio" disabled> {{ $label }}</label>@endforeach</div><div class="sp-filter-actions"><button class="btn btn-secondary" disabled>Đặt lại</button><button class="btn btn-primary" disabled>Áp dụng</button></div></div></details></aside>
                    <div class="sp-main"><div class="sp-sort-bar"><span class="sp-sort-label">Sắp xếp</span><select data-shell-deals-sort class="sp-sort-select" disabled>@foreach(['1'=>'Phổ biến','2'=>'Tỷ lệ hoàn cao','5'=>'Bán chạy','price_asc'=>'Giá thấp đến cao (trang hiện tại)','price_desc'=>'Giá cao đến thấp (trang hiện tại)'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select><button class="btn btn-secondary sp-filter-trigger" disabled><x-ui-icon name="filter" /> Bộ lọc</button></div><div class="deals-result-region" data-deals-results><x-deals-loading variant="products" :compact="true" /></div></div>
                </div>
                @foreach(['campaigns','shops'] as $kind)<div data-shell-deals-kind="{{ $kind }}" hidden><div class="sp-sort-bar sp-sort-bar--standalone"><span class="sp-sort-label">Sắp xếp</span><select class="sp-sort-select" data-shell-deals-sort disabled><option value="1">Phổ biến</option><option value="2">Tỷ lệ hoàn cao</option></select></div><x-deals-loading :variant="$kind" :compact="true" /></div>@endforeach
                </div>
            </section>
        </div>
        <div data-page-variant="vouchers" class="voucher-page">
            <nav class="voucher-breadcrumb" aria-label="Đường dẫn"><a href="{{ route('converter.index') }}">Trang chủ</a><span aria-hidden="true">/</span><span aria-current="page">Mã giảm giá Shopee</span></nav>
            <header class="voucher-page-head"><div><p class="page-title" data-shell-h1 data-shell-voucher-title>Mã giảm giá &amp; Voucher Shopee</p><p class="page-description mt-2" data-shell-voucher-guide>Tra cứu mã giảm giá, freeship và hoàn xu Shopee kèm điều kiện áp dụng trước khi đặt hàng.</p></div><a class="voucher-official text-link" href="https://shopee.vn/m/ma-giam-gia" target="_blank" rel="noopener noreferrer">Kho mã trên Shopee <x-ui-icon name="external" /></a></header>
            <section class="voucher-board">
                <nav class="voucher-category-nav">@foreach(['all'=>'Tất cả','platform'=>'Shopee','vip'=>'ShopeeVIP','shop'=>'Shop','shipping'=>'Freeship','service'=>'Dịch vụ','scan'=>'Scan & Pay','other'=>'Khác'] as $key=>$label)<a data-shell-category="{{ $key }}" @if($loop->first) aria-current="page" @endif>{{ $label }}</a>@endforeach</nav>
                <nav hidden data-shell-voucher-topic-row class="flex flex-wrap gap-3 py-2 text-sm" aria-label="Chủ đề voucher"><span class="shimmer-soft page-skel-count"></span><span class="shimmer-soft page-skel-count"></span><span class="shimmer-soft page-skel-count"></span></nav>
                <div class="voucher-toolbar"><div class="voucher-search"><div class="voucher-search-field"><x-ui-icon name="search" /><input data-shell-query class="field-input" disabled placeholder="Tìm mã, tên shop hoặc ưu đãi…"></div><select data-shell-type class="field-input" disabled><option value="all">Mọi ưu đãi</option><option value="discount">Giảm giá</option><option value="coin">Hoàn xu</option></select><select data-shell-voucher-status class="field-input" disabled>@foreach(['all'=>'Tất cả chưa hết hạn','active'=>'Trong thời hạn','upcoming'=>'Sắp diễn ra','unknown'=>'Chưa xác minh','expired'=>'Hết hạn / hết lượt'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select><button class="btn btn-primary" disabled>Tìm mã</button></div></div>
                <div class="voucher-result-meta"><span><span class="shimmer-soft page-skel-count"></span> ưu đãi phù hợp</span><span>Thông tin cập nhật</span></div>
                <x-voucher-loading />
            </section>
        </div>
        @auth
        <div data-page-variant="orders" class="account-screen sp-account-page order-history">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Đơn hàng</p><p class="page-description mt-2">Theo dõi trạng thái và tiền hoàn từ các đơn Shopee.</p></div><button type="button" class="btn btn-secondary" disabled><x-ui-icon name="help" /> Báo thiếu đơn</button></header>
            <section class="sp-orders-board"><div class="order-history-content">
                <div class="order-reconcile"><p class="sp-reconcile-time"><x-ui-icon name="clock" /> Cập nhật đối soát lúc <span class="shimmer-soft page-skel-time"></span></p><button class="btn btn-ghost" disabled><x-ui-icon name="refresh" /> Làm mới</button></div>
                <x-order-summary />
                <div class="order-workspace"><nav class="stone-tabs order-tabs">@foreach(\App\Services\OrderHistoryService::TABS as $key=>$label)<a data-shell-order-status="{{ $key }}" data-active="{{ $loop->first ? 'true' : 'false' }}">{{ $label }} <span class="shimmer-soft page-skel-count"></span></a>@endforeach</nav><x-order-filters :skeleton="true" /><div class="order-list-meta"><span><span class="shimmer-soft page-skel-count"></span> đơn phù hợp</span><button class="btn btn-ghost" disabled>Xuất CSV <x-ui-icon name="external" /></button></div><p class="order-filter-note">Bộ lọc chọn đơn có sản phẩm phù hợp; số tiền và chi tiết tính trên toàn bộ đơn. Một đơn có thể thuộc nhiều trạng thái.</p><x-order-loading /></div>
            </div></section>
        </div>
        <div data-page-variant="wallet" class="account-screen sp-account-page finance-wallet">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Ví tiền</p><p class="page-description mt-2">Quản lý số dư, giao dịch và rút tiền về ngân hàng.</p></div><button type="button" class="btn btn-ghost" disabled><x-ui-icon name="refresh" /> Làm mới</button></header>
            <div class="wallet-workspace finance-workspace">
                <x-wallet-summary />
                <section class="wallet-activity"><h2 class="section-title">Hoạt động ví</h2><nav class="stone-tabs order-tabs"><a data-shell-wallet-tab="ledger" data-active="true">Giao dịch</a><a data-shell-wallet-tab="withdrawals">Lịch sử rút tiền</a></nav>
                    @foreach(['ledger','withdrawals'] as $tab)<div data-shell-wallet-list="{{ $tab }}" @if($tab==='withdrawals') hidden @endif><x-wallet-filters :filters="['tab'=>$tab,'q'=>'','type'=>'all','bucket'=>'all','status'=>'all','range'=>'all','from'=>null,'to'=>null]" :skeleton="true" /><div class="order-list-meta"><span><span class="shimmer-soft page-skel-count"></span> kết quả</span><button class="btn btn-ghost" disabled>Xuất CSV <x-ui-icon name="external" /></button></div><x-wallet-loading :variant="$tab" /></div>@endforeach
                </section>
            </div>
        </div>
        <div data-page-variant="profile" class="account-screen sp-account-page stone-settings"><header class="order-page-heading"><div><p class="page-title" data-shell-h1>Tài khoản</p><p class="page-description mt-2">Quản lý thông tin cá nhân, bảo mật và tài khoản nhận tiền.</p></div></header><x-profile-loading /></div>
        <div data-page-variant="order-detail" class="account-screen sp-account-page order-history">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Chi tiết đơn hàng</p><p class="page-description mt-2">Theo dõi trạng thái đối soát và tiền hoàn của từng sản phẩm trong đơn.</p></div><button type="button" class="btn btn-secondary" disabled>Quay lại danh sách</button></header>
            <div class="order-detail-card"><div class="order-detail-content" aria-hidden="true">
                <div class="order-detail-id"><div><p class="field-hint">Mã đơn hàng</p><div class="shimmer order-skel-line w-36 mt-1"></div></div><button type="button" class="btn btn-secondary btn-icon" disabled><x-ui-icon name="copy" /></button></div>
                <div class="shimmer-soft order-skel-line w-48"></div>
                <section class="order-detail-item"><div class="shimmer-soft order-skel-line w-24"></div><div class="shimmer page-skel-line w-4/5"></div><dl class="order-detail-values">@foreach(['Ngày đặt','Giá trị sản phẩm','Tiền hoàn hiện tại','Đã cộng vào ví'] as $dt)<div><dt>{{ $dt }}</dt><dd><span class="shimmer-soft page-skel-time"></span></dd></div>@endforeach</dl><h4>Tiến độ hoàn tiền</h4><ol class="order-timeline">@foreach(['Đã ghi nhận đơn hàng','Shopee xác nhận','Đã cộng tiền vào ví'] as $stepLabel)<li data-stage="waiting"><span class="order-timeline-dot"><x-ui-icon name="clock" /></span><div class="min-w-0 flex-1 space-y-1.5"><strong>{{ $stepLabel }}</strong><div class="shimmer-soft order-skel-line w-28"></div></div></li>@endforeach</ol></section>
            </div></div>
        </div>
        <div data-page-variant="wallet-withdraw" class="account-screen sp-account-page withdrawal-page">
            <header class="withdrawal-heading"><span class="text-link">← Về ví tiền</span><p class="page-title" data-shell-h1>Rút tiền</p><p class="page-description">Chuyển số dư khả dụng về tài khoản ngân hàng đã lưu.</p></header>
            <div class="withdrawal-grid">
                <div class="withdrawal-card" aria-hidden="true">
                    <h2>Thông tin rút tiền</h2>
                    <div class="withdrawal-step">
                        <div class="form-field"><span>Số tiền rút</span><div class="withdrawal-amount"><div class="field-input page-skel-value" style="min-height:64px;"><div class="shimmer page-skel-amount"></div></div><span aria-hidden="true">₫</span></div><div class="shimmer-soft order-skel-line w-36"></div><div class="wallet-quick-amounts">@for($i=0;$i<3;$i++)<button type="button" class="btn btn-secondary" disabled><span class="shimmer-soft page-skel-count"></span></button>@endfor</div></div>
                        <div class="withdrawal-destination"><div class="space-y-1.5"><p class="field-hint">Tài khoản nhận tiền</p><div class="shimmer order-skel-line w-40"></div><div class="shimmer-soft order-skel-line w-48"></div></div><span class="text-link">Thay đổi</span></div>
                        <button type="button" class="btn btn-primary" disabled>Kiểm tra lệnh rút <x-ui-icon name="arrow" /></button>
                    </div>
                </div>
                <aside class="withdrawal-card withdrawal-summary" aria-hidden="true">
                    <h2>Tóm tắt lệnh rút</h2>
                    <dl>
                        <div><dt>Số dư khả dụng</dt><dd><span class="shimmer page-skel-time"></span></dd></div>
                        <div><dt>Phí rút</dt><dd><span class="shimmer-soft page-skel-count"></span></dd></div>
                        <div><dt>Số dư sau khi gửi</dt><dd>—</dd></div>
                        <div class="withdrawal-net"><dt>Dự kiến thực nhận</dt><dd><span class="shimmer page-skel-amount block mt-1"></span></dd></div>
                    </dl>
                    <p class="field-hint">Số tiền rút được tạm giữ khi gửi lệnh và hoàn lại vào số dư khả dụng nếu lệnh bị từ chối.</p>
                </aside>
            </div>
        </div>
        <div data-page-variant="wallet-withdrawal-detail" class="account-screen sp-account-page finance-wallet">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Chi tiết lệnh rút tiền</p><p class="page-description mt-2">Theo dõi trạng thái chuyển khoản và thông tin tài khoản nhận.</p></div><button type="button" class="btn btn-secondary" disabled>← Về ví tiền</button></header>
            <div class="order-detail-card"><div class="wallet-detail-content order-detail-content" aria-hidden="true">
                <div class="order-detail-id"><div><p class="field-hint">Mã lệnh rút</p><div class="shimmer order-skel-line w-36 mt-1"></div></div><button type="button" class="btn btn-ghost btn-icon" disabled><x-ui-icon name="copy" /></button></div>
                <div class="wallet-receive"><div class="shimmer-soft order-skel-line w-28"></div><div class="shimmer page-skel-amount mt-1" style="height:2rem;"></div></div>
                <dl class="order-detail-values">@foreach(['Ngân hàng','Số tài khoản','Chủ tài khoản','Phí rút','Số tiền sau phí'] as $dt)<div><dt>{{ $dt }}</dt><dd><span class="shimmer-soft page-skel-time"></span></dd></div>@endforeach</dl>
                <ol class="order-timeline">@foreach(['Đã gửi yêu cầu','Trạng thái xử lý'] as $stepLabel)<li data-stage="waiting"><span class="order-timeline-dot"><x-ui-icon name="clock" /></span><div class="min-w-0 flex-1 space-y-1.5"><strong>{{ $stepLabel }}</strong><div class="shimmer-soft order-skel-line w-28"></div></div></li>@endforeach</ol>
            </div></div>
        </div>
        <div data-page-variant="wallet-transaction-detail" class="account-screen sp-account-page finance-wallet">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Chi tiết giao dịch ví</p><p class="page-description mt-2">Đối chiếu biến động số dư và bút toán ghi nhận trong ví.</p></div><button type="button" class="btn btn-secondary" disabled>← Về ví tiền</button></header>
            <div class="order-detail-card"><div class="wallet-detail-content order-detail-content" aria-hidden="true">
                <div class="space-y-1.5"><div class="shimmer page-skel-line w-48"></div><div class="shimmer-soft order-skel-line w-36"></div></div>
                <section class="order-detail-item"><div class="shimmer order-skel-line w-28"></div><dl class="order-detail-values">@foreach(['Số tiền','Số dư trước','Số dư sau','Thời gian'] as $dt)<div><dt>{{ $dt }}</dt><dd><span class="shimmer-soft page-skel-time"></span></dd></div>@endforeach</dl></section>
            </div></div>
        </div>
        <div data-page-variant="referrals" class="account-screen sp-account-page growth-page">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Mời bạn bè nhận hoa hồng</p><p class="page-description mt-2">Chia sẻ link giới thiệu để nhận hoa hồng tự động từ đơn hàng và gói VIP của bạn bè.</p></div></header>
            <section class="sp-panel-card space-y-4" aria-hidden="true">
                <div class="shimmer page-skel-line w-56"></div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">@for($i=0;$i<3;$i++)<div class="legal-panel space-y-2"><div class="shimmer-soft order-skel-line w-28"></div><div class="shimmer page-skel-amount"></div></div>@endfor</div>
                <div class="space-y-2">@for($i=0;$i<3;$i++)<div class="shimmer-soft page-skel-line"></div>@endfor</div>
            </section>
        </div>
        <div data-page-variant="growth" class="account-screen sp-account-page growth-page">
            <header class="order-page-heading"><div><p class="page-title" data-shell-h1>Điểm danh &amp; Nhiệm vụ</p><p class="page-description mt-2">Điểm danh chuỗi 7 ngày, hoàn thành nhiệm vụ và nhập mã khuyến mãi nhận thưởng.</p></div></header>
            <section class="sp-panel-card space-y-4" aria-hidden="true">
                <div class="grid grid-cols-7 gap-2">@for($i=0;$i<7;$i++)<div class="legal-panel space-y-1.5 p-2"><div class="shimmer-soft order-skel-line w-full"></div><div class="shimmer order-skel-line w-3/4"></div></div>@endfor</div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">@for($i=0;$i<4;$i++)<div class="legal-panel space-y-2"><div class="shimmer page-skel-line w-3/4"></div><div class="shimmer-soft page-skel-line"></div></div>@endfor</div>
            </section>
        </div>
        @endauth
        <section data-page-variant="vip" class="mx-auto max-w-5xl space-y-6 w-full growth-page">
            <header class="space-y-2 border-b border-[var(--border)] pb-5"><p class="page-title" data-shell-h1>Gói thành viên VIP</p><p class="page-description max-w-2xl">Tăng tỷ lệ hoàn tiền Shopee, miễn phí rút tiền và nhận hạn mức rút ưu tiên.</p></header>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-3" aria-hidden="true">@for($i=0;$i<3;$i++)<article class="legal-panel space-y-3"><div class="shimmer page-skel-line w-1/2"></div><div class="shimmer page-skel-amount"></div><div class="space-y-2">@for($j=0;$j<4;$j++)<div class="shimmer-soft page-skel-line"></div>@endfor</div></article>@endfor</div>
        </section>
        @foreach(['login','register'] as $kind)
            <section data-page-variant="{{ $kind }}" class="auth-layout stone-auth">
                <header class="auth-heading"><p class="page-title" data-shell-h1>{{ $kind === 'login' ? 'Đăng nhập' : 'Tạo tài khoản' }}</p><p class="page-description">{{ $kind === 'login' ? 'Đăng nhập để theo dõi đơn và quản lý tiền hoàn.' : 'Tạo tài khoản để theo dõi đơn Shopee và nhận tiền hoàn vào ví.' }}</p></header>
                @if($shellSocial)
                    <div class="auth-providers">
                        @if($setting->isGoogleConfigured())<button type="button" class="btn btn-secondary auth-google w-full" disabled><x-provider-logo provider="google" /><span>Tiếp tục với Google</span></button>@endif
                        @if($shellTelegramEnabled)<button type="button" class="btn btn-secondary auth-telegram-trigger w-full" disabled><x-provider-logo provider="telegram" /><span>Tiếp tục với Telegram</span></button>@endif
                        <p class="auth-divider"><span>Hoặc dùng email</span></p>
                    </div>
                @endif
                <div class="commerce-form">
                    @if($kind === 'register')<x-auth-field id="register_name" name="name" label="Tên hiển thị" :shell="true" />@endif
                    <x-auth-field :id="$kind.'_email'" name="email" label="Email" type="email" :shell="true" />
                    <x-auth-field :id="$kind.'_password'" name="password" label="Mật khẩu" type="password" :hint="$kind === 'register' ? 'Tối thiểu 8 ký tự. Có thể dùng một cụm từ dài dễ nhớ.' : null" :shell="true" />
                    @if($kind === 'register')
                        <x-auth-field id="register_password_confirmation" name="password_confirmation" label="Xác nhận mật khẩu" type="password" :shell="true" />
                        <div class="auth-field auth-terms-box"><label class="auth-terms-label"><input type="checkbox" disabled><span>Tôi đã đọc và đồng ý với Điều khoản sử dụng{{ $shellTermsVersion ? ' '.$shellTermsVersion : '' }}. Tôi đã được thông báo về Chính sách bảo mật.</span></label></div>
                    @else
                        <div class="auth-options"><label class="check-field"><input type="checkbox" disabled><span>Ghi nhớ đăng nhập</span></label><span class="text-link">Quên mật khẩu?</span></div>
                    @endif
                    <button class="btn btn-primary w-full" disabled>{{ $kind === 'login' ? 'Đăng nhập' : 'Tạo tài khoản' }}</button>
                </div>
                @if($kind === 'login')<p class="auth-switch">Chưa có tài khoản? <span class="text-link">Đăng ký miễn phí</span></p>@endif
                @if($shellSocial)<p class="field-hint text-center">Khi tạo tài khoản qua Google hoặc Telegram, bạn sử dụng dịch vụ theo <span class="text-link">Điều khoản</span>. @if($kind === 'login')Xem cách dữ liệu được xử lý tại <span class="text-link">Chính sách bảo mật</span>.@else Xem <span class="text-link">Chính sách bảo mật</span> để biết cách dữ liệu được xử lý.@endif</p>@endif
                @if($kind === 'register')<p class="auth-switch">Đã có tài khoản? <span class="text-link">Đăng nhập</span></p>@endif
            </section>
        @endforeach
        <section data-page-variant="forgot" class="auth-layout stone-auth">
            <header class="auth-heading"><p class="page-title" data-shell-h1>Quên mật khẩu?</p><p class="page-description">Khôi phục quyền truy cập tài khoản.</p></header>
            <p class="auth-notice" aria-hidden="true"><span class="shimmer-soft page-skel-line block"></span><span class="shimmer-soft page-skel-line page-skel-short mt-2 block"></span></p>
            <p class="auth-switch">Quay lại đăng nhập</p>
        </section>
        @foreach([
            'legal-privacy' => ['Chính sách bảo mật và dữ liệu cá nhân', null],
            'legal-terms' => ['Điều khoản sử dụng', null],
            'about' => ['Giới thiệu nền tảng Hoàn Tiền Shopee', '1. Nền tảng hoạt động như thế nào?'],
            'cashback-policy' => ['Điều kiện nhận hoàn tiền Shopee', '1. Ghi nhận đơn hàng'],
            'contact' => ['Liên hệ hỗ trợ', '1. Thông tin liên hệ'],
            'guides' => ['Hướng dẫn hoàn tiền Shopee', '1. Bắt đầu mua sắm'],
            'guide-category' => ['Chủ đề hướng dẫn', '1. Bắt đầu mua sắm'],
        ] as $docKind => [$docTitle, $firstHeading])
            <article data-page-variant="{{ $docKind }}" class="legal-document w-full mx-auto max-w-6xl space-y-7">
                <header class="space-y-3 border-b border-[var(--border)] pb-6">
                    <nav class="flex flex-wrap gap-2 text-sm text-[var(--muted-foreground)]"><span>Trang chủ</span><span aria-hidden="true">/</span><span>{{ $docTitle }}</span></nav>
                    <p class="page-title" data-shell-h1>{{ $docTitle }}</p>
                    <p class="page-description"><span class="shimmer-soft page-skel-line page-skel-short"></span></p>
                </header>
                <div class="legal-document-grid">
                    <aside class="legal-toc legal-toc-skeleton"><h2 class="section-title">Mục lục</h2><div class="legal-toc-skeleton-lines" aria-hidden="true">@for($i=0;$i<5;$i++)<div class="legal-toc-skeleton-row"><span class="shimmer-soft page-skel-line"></span></div>@endfor</div></aside>
                    <div class="space-y-6 min-w-0">
                        @if($firstHeading)
                            <section class="space-y-3"><h2 class="section-title">{{ $firstHeading }}</h2><div class="space-y-2" aria-hidden="true"><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line page-skel-short"></div></div></section>
                        @endif
                        @for($i=0;$i<3;$i++)<section class="space-y-3" aria-hidden="true"><div class="shimmer-soft page-skel-line page-skel-short"></div><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line"></div></section>@endfor
                    </div>
                </div>
            </article>
        @endforeach
        <section data-page-variant="privacy-center" class="mx-auto max-w-4xl space-y-6 w-full">
            <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]"><ol class="flex flex-wrap items-center gap-x-2 gap-y-1"><li><span class="inline-flex min-h-11 items-center">Trang chủ</span></li><li aria-hidden="true">/</li><li><span class="inline-flex min-h-11 items-center text-[var(--foreground)]">Trung tâm quyền riêng tư</span></li></ol></nav>
            <header class="space-y-3 border-b border-[var(--border)] pb-5"><p class="page-title" data-shell-h1>Trung tâm quyền riêng tư</p><p class="page-description">Quản lý lựa chọn thống kê, điều khoản và yêu cầu về dữ liệu cá nhân của bạn.</p></header>
            <section class="legal-panel space-y-4"><h2 class="section-title">Lựa chọn quyền riêng tư</h2><div class="privacy-setting"><div><strong>Cookie thiết yếu</strong><p>Duy trì phiên đăng nhập, bảo mật và vận hành.</p></div><span>Luôn bật</span></div><div class="privacy-setting"><div><strong>Thống kê nội bộ</strong><p>Số liệu tổng hợp, không tạo hồ sơ truy cập cá nhân.</p></div><span class="shimmer-soft page-skel-time"></span></div><div class="space-y-2"><h3 class="font-semibold">Google Analytics tùy chọn</h3><button type="button" class="btn btn-secondary" disabled>Quản lý lựa chọn Analytics</button></div><span class="text-link">Đọc chính sách bảo mật</span></section>
            @auth
                @foreach(['Chấp thuận điều khoản','Tải bản sao dữ liệu','Gửi yêu cầu hoặc khiếu nại','Yêu cầu của tôi'] as $heading)<section class="legal-panel space-y-3"><h2 class="section-title">{{ $heading }}</h2><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line page-skel-short"></div></section>@endforeach
            @else
                <section class="legal-panel space-y-3"><h2 class="section-title">Quyền đối với dữ liệu cá nhân</h2><p>Đăng nhập để gửi và theo dõi yêu cầu về dữ liệu cá nhân.</p><button class="btn btn-primary" disabled>Đăng nhập</button></section>
            @endauth
        </section>
        <section data-page-variant="privacy-request" class="mx-auto max-w-3xl space-y-5 w-full">
            <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]"><ol class="flex flex-wrap items-center gap-x-2 gap-y-1"><li><span class="inline-flex min-h-11 items-center">Trang chủ</span></li><li aria-hidden="true">/</li><li><span class="inline-flex min-h-11 items-center">Trung tâm quyền riêng tư</span></li><li aria-hidden="true">/</li><li><span class="inline-flex min-h-11 items-center text-[var(--foreground)]">Chi tiết yêu cầu</span></li></ol></nav>
            <header class="space-y-4 border-b border-[var(--border)] pb-5">
                <div class="flex flex-wrap items-center justify-between gap-2"><p class="page-title" data-shell-h1>Theo dõi yêu cầu dữ liệu cá nhân</p><span class="text-link inline-flex min-h-11 items-center text-sm">Quay lại trung tâm quyền riêng tư</span></div>
                <dl class="grid gap-3 sm:grid-cols-2" aria-hidden="true">
                    <div class="legal-panel space-y-2"><dt class="text-sm text-[var(--muted-foreground)]">Mã yêu cầu</dt><dd><div class="shimmer page-skel-line w-4/5"></div></dd></div>
                    <div class="legal-panel space-y-2"><dt class="text-sm text-[var(--muted-foreground)]">Trạng thái</dt><dd><div class="shimmer-soft page-skel-time"></div></dd></div>
                </dl>
            </header>
            @foreach(['Nội dung','Lịch sử xử lý'] as $heading)<section class="legal-panel space-y-3"><h2 class="section-title">{{ $heading }}</h2><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line page-skel-short"></div></section>@endforeach
        </section>
        <article data-page-variant="guide-article" class="mx-auto max-w-3xl space-y-6 w-full">
            <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]"><ol class="flex flex-wrap items-center gap-x-2 gap-y-1"><li><span class="inline-flex min-h-11 items-center">Trang chủ</span></li><li aria-hidden="true">/</li><li><span class="inline-flex min-h-11 items-center">Hướng dẫn</span></li></ol></nav>
            <header class="space-y-4 border-b border-[var(--border)] pb-5">
                <div class="flex flex-wrap items-center gap-2 text-xs" aria-hidden="true"><span class="shimmer-soft page-skel-time rounded-full" style="height:28px;"></span><span class="shimmer-soft page-skel-time rounded-full" style="height:28px;width:84px;"></span></div>
                <p class="page-title" data-shell-h1 data-shell-dynamic-title>Hướng dẫn mua sắm</p>
                <div class="shimmer-soft page-skel-line"></div>
                <div class="flex flex-wrap items-center justify-between gap-3 pt-1"><p class="text-sm text-[var(--muted-foreground)]">Tác giả <span class="shimmer-soft page-skel-time"></span> · Cập nhật <span class="shimmer-soft page-skel-time" style="width:76px;"></span></p><button type="button" class="btn btn-secondary btn-sm" disabled><x-ui-icon name="copy" /><span>Chia sẻ bài hướng dẫn</span></button></div>
            </header>
            <div class="space-y-4" aria-hidden="true">@for($i=0;$i<4;$i++)<div class="shimmer-soft page-skel-line page-skel-short"></div><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line"></div>@endfor</div>
        </article>
        <section data-page-variant="price-index" class="mx-auto max-w-5xl space-y-6 w-full">
            <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]"><ol class="flex flex-wrap items-center gap-x-2 gap-y-1"><li><span class="inline-flex min-h-11 items-center">Trang chủ</span></li><li aria-hidden="true">/</li><li><span class="inline-flex min-h-11 items-center text-[var(--foreground)]">Lịch sử giá Shopee</span></li></ol></nav>
            <header class="flex flex-wrap items-end justify-between gap-4 border-b border-[var(--border)] pb-5"><div class="space-y-2"><p class="page-title" data-shell-h1>Lịch sử giá Shopee</p><p class="page-description max-w-2xl">So sánh các mốc giá ghi nhận trong 90 ngày gần đây. Giá có thể khác theo phân loại, voucher và thời điểm thanh toán.</p></div><button type="button" class="btn btn-primary" disabled>Kiểm tra giá bằng link sản phẩm</button></header>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2" aria-hidden="true">@for($i=0;$i<4;$i++)<article class="legal-panel flex flex-col justify-between gap-3"><div class="space-y-2"><div class="shimmer page-skel-line w-4/5"></div><div class="shimmer page-skel-amount"></div><div class="shimmer-soft order-skel-line w-44"></div></div><footer class="flex items-center justify-between gap-2 border-t border-[var(--border)] pt-2.5"><span class="shimmer-soft order-skel-line w-20"></span><span class="shimmer-soft order-skel-line w-28"></span></footer></article>@endfor</div>
        </section>
        <article data-page-variant="price-detail" class="mx-auto max-w-4xl space-y-6 w-full">
            <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]"><ol class="flex flex-wrap items-center gap-x-2 gap-y-1"><li><span class="inline-flex min-h-11 items-center">Trang chủ</span></li><li aria-hidden="true">/</li><li><span class="inline-flex min-h-11 items-center">Lịch sử giá</span></li></ol></nav>
            <header class="space-y-3 border-b border-[var(--border)] pb-5"><p class="page-title" data-shell-h1 data-shell-dynamic-title>Lịch sử giá sản phẩm</p><div class="flex flex-wrap items-center gap-3"><button type="button" class="btn btn-secondary btn-sm" disabled><x-ui-icon name="copy" /><span>Chia sẻ lịch sử giá</span></button><p class="text-sm text-[var(--muted-foreground)]">Nguồn: AddLiveTag · Đồng bộ <span class="shimmer-soft page-skel-time"></span></p></div></header>
            <div class="legal-panel space-y-2" aria-hidden="true"><div class="shimmer-soft page-skel-line"></div><div class="shimmer-soft page-skel-line page-skel-short"></div></div>
            <dl class="grid grid-cols-1 sm:grid-cols-3 gap-3">@foreach(['Thấp nhất ghi nhận','Cao nhất ghi nhận','Trung bình các mốc ghi nhận'] as $label)<div class="legal-panel space-y-1.5"><dt class="text-sm text-[var(--muted-foreground)]">{{ $label }}</dt><dd><div class="shimmer page-skel-amount"></div></dd><div class="shimmer-soft order-skel-line w-24" aria-hidden="true"></div></div>@endforeach</dl>
            <figure class="legal-panel space-y-3"><figcaption class="section-title">Biến động giá ghi nhận</figcaption><div class="shimmer-soft aspect-[640/200] w-full" aria-hidden="true"></div></figure>
            <section class="space-y-3"><h2 class="section-title">Các mốc giá đã ghi nhận</h2><div class="overflow-hidden rounded-lg border border-[var(--border)] bg-[var(--card)]" aria-hidden="true"><div class="flex justify-between bg-[var(--muted)] px-4 py-2.5 text-xs font-semibold uppercase tracking-wide text-[var(--muted-foreground)]"><span>Ngày</span><span>Giá (VNĐ)</span><span>Biến động</span></div>@for($i=0;$i<5;$i++)<div class="flex justify-between gap-4 border-t border-[var(--border)] px-4 py-3"><span class="shimmer-soft order-skel-line w-24"></span><span class="shimmer order-skel-line w-24"></span><span class="shimmer-soft order-skel-line w-16"></span></div>@endfor</div></section>
        </article>
    </div>
</template>
