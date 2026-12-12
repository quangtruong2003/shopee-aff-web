<template id="page-navigation-template">
    <div data-page-skeleton class="page-loading-shell">
        <p class="sr-only" role="status">Đang tải nội dung trang…</p>
        <div data-page-variant="converter" class="sp-converter-page">
            <header class="sp-conv-hero"><div class="sp-conv-hero-copy"><h1 class="page-title">Đổi link Shopee</h1><p class="sp-conv-subtitle">Dán link sản phẩm, mua sắm và nhận hoàn tiền.</p></div></header>
            <section class="sp-conv-card"><div class="converter-surface">
                <div class="commerce-form sp-conv-form"><div class="sp-input-block">
                    <div class="converter-field-head"><span class="sp-input-label"><x-ui-icon name="link" /> Link sản phẩm</span><button class="sp-tool-btn" disabled><x-ui-icon name="clipboard" /> Dán link</button></div>
                    <div class="sp-input-action-row"><div class="sp-input-shell"><textarea rows="1" class="sp-shopee-textarea" disabled placeholder="Dán link sản phẩm Shopee tại đây…"></textarea></div><button class="btn btn-primary sp-conv-submit" disabled>Tạo link hoàn tiền <x-ui-icon name="arrow" /></button></div>
                    <div class="sp-hint-row"><p class="field-hint">Hỗ trợ link sản phẩm và link chia sẻ từ ứng dụng Shopee.</p></div>
                </div>@if($authUser?->is_admin)<details class="converter-admin"><summary><span>Tùy chọn nâng cao</span><x-ui-icon name="chevron" /></summary></details>@endif
                @guest<p class="converter-account-note"><x-ui-icon name="info" /><span>Đăng nhập trước khi tạo link để đơn đủ điều kiện được ghi nhận vào ví.</span></p>@endguest</div>
            </div></section>
            @auth
                <section class="converter-member"><section class="sp-panel-card member-links"><div class="sp-panel-head"><h2 class="section-title">Link gần đây</h2><button class="btn btn-ghost btn-sm" disabled><x-ui-icon name="refresh" /> Làm mới</button></div><x-shimmer-rows variant="compact" :rows="5" /></section></section>
            @endauth
        </div>
        <div data-page-variant="deals" class="deals-page sp-deals-enhanced">
            <header class="deals-intro"><div class="deals-intro-main"><div class="deals-intro-copy"><h1 class="page-title">Săn deal</h1><p class="page-description">Khám phá sản phẩm ưu đãi và nhận hoàn tiền khi mua sắm.</p></div></div>
                @guest<p class="deals-guest-note"><x-ui-icon name="info" /><span>Đăng nhập trước khi mở Shopee để tiền hoàn được ghi nhận vào ví của bạn.</span></p>@endguest
            </header>
            <section class="deals-workspace">
                <div class="deals-header-bar"><nav class="stone-tabs"><a data-shell-deal-tab="products" data-active="true">Sản phẩm</a><a data-shell-deal-tab="campaigns">Chiến dịch</a><a data-shell-deal-tab="shops">Thương hiệu</a></nav></div>
                <div><div class="sp-search-bar"><div class="sp-search-field"><x-ui-icon name="search" class="sp-search-icon" /><input class="sp-search-input" data-shell-deals-query disabled placeholder="Tìm sản phẩm Shopee hoàn tiền cao..."></div><button class="sp-search-btn" disabled><x-ui-icon name="search" /> Tìm</button></div>
                <div class="sp-storefront" data-shell-deals-kind="products">
                    <aside class="sp-sidebar"><details class="sp-filter-disclosure" open><summary><x-ui-icon name="filter" /> Bộ lọc</summary><div class="sp-deals-filter-form sp-price-form"><div class="sp-filter-group"><p class="sp-filter-title">Danh mục</p><select class="field-input" disabled><option>Tất cả danh mục</option></select><p class="sp-filter-hint">Từ khóa tìm kiếm được ưu tiên khi có cả hai.</p></div><div class="sp-filter-group"><p class="sp-filter-title">Khoảng giá (đ)</p><div class="sp-price-inputs"><input disabled placeholder="Từ"><span>–</span><input disabled placeholder="Đến"></div></div><div class="sp-filter-group"><p class="sp-filter-title">Tỷ lệ hoàn dự kiến</p>@foreach(['Tất cả','Từ 2%','Từ 5%','Từ 10%'] as $label)<label class="sp-filter-radio"><input type="radio" disabled> {{ $label }}</label>@endforeach</div><div class="sp-filter-group"><p class="sp-filter-title">Đánh giá</p>@foreach(['Tất cả','Từ 4.5 ★','Từ 4.8 ★'] as $label)<label class="sp-filter-radio"><input type="radio" disabled> {{ $label }}</label>@endforeach</div><div class="sp-filter-actions"><button class="btn btn-secondary" disabled>Đặt lại</button><button class="btn btn-primary" disabled>Áp dụng</button></div></div></details></aside>
                    <div class="sp-main"><div class="sp-sort-bar"><span class="sp-sort-label">Sắp xếp</span><select data-shell-deals-sort class="sp-sort-select" disabled>@foreach(['1'=>'Phổ biến','2'=>'Tỷ lệ hoàn cao','5'=>'Bán chạy','price_asc'=>'Giá thấp đến cao (trang hiện tại)','price_desc'=>'Giá cao đến thấp (trang hiện tại)'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select><button class="btn btn-secondary sp-filter-trigger" disabled><x-ui-icon name="filter" /> Bộ lọc</button></div><div class="deals-result-region"><x-deals-loading variant="products" /></div></div>
                </div>
                @foreach(['campaigns','shops'] as $kind)<div data-shell-deals-kind="{{ $kind }}" hidden><div class="sp-sort-bar sp-sort-bar--standalone"><span class="sp-sort-label">Sắp xếp</span><select class="sp-sort-select" data-shell-deals-sort disabled><option value="1">Phổ biến</option><option value="2">Tỷ lệ hoàn cao</option></select></div><x-deals-loading :variant="$kind" /></div>@endforeach
                </div>
            </section>
        </div>
        <div data-page-variant="vouchers" class="voucher-page">
            <header class="voucher-page-head"><div><h1 class="page-title">Voucher Shopee</h1><p class="page-description mt-2">Tìm mã giảm giá và ưu đãi trước khi mua sắm.</p></div><a class="voucher-official text-link" href="https://shopee.vn/m/ma-giam-gia" target="_blank" rel="noopener noreferrer">Kho mã trên Shopee <x-ui-icon name="external" /></a></header>
            <section class="voucher-board">
                <nav class="voucher-category-nav">@foreach(['all'=>'Tất cả','platform'=>'Shopee','vip'=>'ShopeeVIP','shop'=>'Shop','shipping'=>'Freeship','service'=>'Dịch vụ','scan'=>'Scan & Pay','other'=>'Khác'] as $key=>$label)<a data-shell-category="{{ $key }}" @if($loop->first) aria-current="page" @endif>{{ $label }}</a>@endforeach</nav>
                <div class="voucher-toolbar"><div class="voucher-search"><div class="voucher-search-field"><x-ui-icon name="search" /><input data-shell-query class="field-input" disabled placeholder="Tìm mã, tên shop hoặc ưu đãi…"></div><select data-shell-type class="field-input" disabled><option value="all">Mọi ưu đãi</option><option value="discount">Giảm giá</option><option value="coin">Hoàn xu</option></select><select data-shell-voucher-status class="field-input" disabled>@foreach(['all'=>'Tất cả chưa hết hạn','active'=>'Trong thời hạn','upcoming'=>'Sắp diễn ra','unknown'=>'Chưa xác minh','expired'=>'Hết hạn / hết lượt'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select><button class="btn btn-primary" disabled>Tìm mã</button></div></div>
                <div class="voucher-result-meta"><span><span class="shimmer-soft page-skel-count"></span> ưu đãi phù hợp</span><span>Thông tin cập nhật</span></div>
                <x-voucher-loading />
            </section>
        </div>
        <div data-page-variant="orders" class="account-screen sp-account-page order-history">
            <header class="order-page-heading"><div><h1 class="page-title">Đơn hàng</h1><p class="page-description mt-2">Theo dõi trạng thái và tiền hoàn từ các đơn Shopee.</p></div><button type="button" class="btn btn-secondary" disabled><x-ui-icon name="help" /> Báo thiếu đơn</button></header>
            <section class="sp-orders-board"><div class="order-history-content">
                <div class="order-reconcile"><p class="sp-reconcile-time"><x-ui-icon name="clock" /> Cập nhật đối soát lúc <span class="shimmer-soft page-skel-time"></span></p><button class="btn btn-ghost" disabled><x-ui-icon name="refresh" /> Làm mới</button></div>
                <x-order-summary />
                <div class="order-workspace"><nav class="stone-tabs order-tabs">@foreach(\App\Services\OrderHistoryService::TABS as $key=>$label)<a data-shell-order-status="{{ $key }}" data-active="{{ $loop->first ? 'true' : 'false' }}">{{ $label }} <span class="shimmer-soft page-skel-count"></span></a>@endforeach</nav><x-order-filters :skeleton="true" /><div class="order-list-meta"><span><span class="shimmer-soft page-skel-count"></span> đơn phù hợp</span><button class="btn btn-secondary" disabled>Xuất CSV <x-ui-icon name="external" /></button></div><p class="order-filter-note">Bộ lọc chọn đơn có sản phẩm phù hợp; số tiền và chi tiết tính trên toàn bộ đơn. Một đơn có thể thuộc nhiều trạng thái.</p><x-order-loading /></div>
            </div></section>
        </div>
        <div data-page-variant="wallet" class="account-screen sp-account-page finance-wallet">
            <header class="order-page-heading"><div><h1 class="page-title">Ví tiền</h1><p class="page-description mt-2">Quản lý số dư, giao dịch và rút tiền về ngân hàng.</p></div><button type="button" class="btn btn-secondary" disabled><x-ui-icon name="refresh" /> Làm mới</button></header>
            <div class="wallet-workspace finance-workspace">
                <x-wallet-summary />
                <section class="wallet-activity"><h2 class="section-title">Hoạt động ví</h2><nav class="stone-tabs order-tabs"><a data-shell-wallet-tab="ledger" data-active="true">Giao dịch</a><a data-shell-wallet-tab="withdrawals">Lịch sử rút tiền</a></nav>
                    @foreach(['ledger','withdrawals'] as $tab)<div data-shell-wallet-list="{{ $tab }}" @if($tab==='withdrawals') hidden @endif><x-wallet-filters :filters="['tab'=>$tab,'q'=>'','type'=>'all','bucket'=>'all','status'=>'all','range'=>'all','from'=>null,'to'=>null]" :skeleton="true" /><div class="order-list-meta"><span><span class="shimmer-soft page-skel-count"></span> kết quả</span><button class="btn btn-secondary" disabled>Xuất CSV <x-ui-icon name="external" /></button></div><x-wallet-loading :variant="$tab" /></div>@endforeach
                </section>
            </div>
        </div>
        <div data-page-variant="profile" class="account-screen sp-account-page stone-settings"><header class="order-page-heading"><div><h1 class="page-title">Tài khoản</h1><p class="page-description mt-2">Quản lý thông tin cá nhân, bảo mật và tài khoản nhận tiền.</p></div></header><x-profile-loading /></div>
        @foreach(['login','register'] as $kind)
            <section data-page-variant="{{ $kind }}" class="auth-layout stone-auth">
                <header class="auth-heading"><h1 class="page-title">{{ $kind === 'login' ? 'Đăng nhập' : 'Tạo tài khoản' }}</h1><p class="page-description">{{ $kind === 'login' ? 'Đăng nhập để theo dõi đơn và quản lý tiền hoàn.' : 'Tạo tài khoản để theo dõi đơn Shopee và nhận tiền hoàn vào ví.' }}</p></header>
                <div class="commerce-form">
                    @if(app(\App\Models\AppSetting::class)->isGoogleConfigured())<span class="btn btn-secondary auth-google"><x-provider-logo provider="google" /> Tiếp tục với Google</span>@endif
                    @if(app(\App\Models\AppSetting::class)->isTelegramWidgetEnabled())<span class="btn btn-secondary auth-telegram-trigger"><x-provider-logo provider="telegram" /> Tiếp tục với Telegram</span>@endif
                    @if(app(\App\Models\AppSetting::class)->isGoogleConfigured() || app(\App\Models\AppSetting::class)->isTelegramWidgetEnabled())<p class="auth-divider"><span>Hoặc dùng email</span></p>@endif
                    @foreach($kind === 'login' ? ['Email','Mật khẩu'] : ['Tên hiển thị','Email','Mật khẩu','Xác nhận mật khẩu'] as $label)<div class="form-field"><label>{{ $label }}</label><input class="field-input" disabled></div>@endforeach
                    @if($kind === 'login')<label class="check-field"><input type="checkbox" disabled><span>Ghi nhớ đăng nhập</span></label>@endif
                    <button class="btn btn-primary w-full" disabled>{{ $kind === 'login' ? 'Đăng nhập' : 'Tạo tài khoản' }}</button>
                </div>
                <p class="auth-switch">{{ $kind === 'login' ? 'Chưa có tài khoản?' : 'Đã có tài khoản?' }} <span class="text-link">{{ $kind === 'login' ? 'Đăng ký miễn phí' : 'Đăng nhập' }}</span></p>
            </section>
        @endforeach
        <section data-page-variant="forgot" class="auth-layout stone-auth">
            <header class="auth-heading"><h1 class="page-title">Quên mật khẩu?</h1><p class="page-description">Nhập email đăng nhập đã xác minh để nhận liên kết đặt lại mật khẩu.</p></header>
            @if(app(\App\Services\ProfileSecurity::class)->mailAvailable())<div class="commerce-form"><div class="form-field"><label>Email</label><input class="field-input" disabled></div><button class="btn btn-primary w-full" disabled>Gửi liên kết đặt lại mật khẩu</button></div>@else<p class="auth-notice">Dịch vụ gửi email chưa khả dụng.</p>@endif
            <p class="auth-switch">Quay lại đăng nhập</p>
        </section>
    </div>
</template>
