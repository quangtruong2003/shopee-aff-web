@php
    $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();
    $setting = $appSetting ?? \App\Models\AppSetting::current();
    $brandName = $setting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền');
    $brandSlogan = $setting->brand_slogan ?: 'Đổi link mua sắm, theo dõi đơn và rút tiền về ngân hàng.';
    $supportUrl = $setting->support_url;
    $customPrimaryColor = $setting->effectiveBrandPrimaryColor();
    $customFaviconUrl = $setting->effectiveBrandFaviconUrl();
    $announcementText = $setting->isAnnouncementEnabled() ? $setting->effectiveAnnouncementText() : null;
    $announcementUrl = $announcementText !== null ? $setting->effectiveAnnouncementUrl() : null;
    $contactZalo = $setting->effectiveContactZaloNumber();
    $contactEmail = $setting->effectiveContactEmail();
    $authUser = auth()->user();
    $availableBalance = (int) ($authUser?->available_balance ?? 0);
    $isAuthPage = request()->routeIs('login', 'register', 'password.*', 'verification.*', 'auth.*');
    $navItems = $authUser
        ? [
            ['link', 'Đổi link', route('converter.index'), request()->routeIs('converter.*')],
            ['spark', 'Săn deal', route('deals.index'), request()->routeIs('deals.*')],
            ['tag', 'Voucher', route('vouchers.index'), request()->routeIs('vouchers.*')],
            ['orders', 'Đơn hàng', route('orders.index'), request()->routeIs('orders.*')],
            ['wallet', 'Ví tiền', route('wallet.index'), request()->routeIs('wallet.*')],
        ]
        : [
            ['link', 'Đổi link', route('converter.index'), request()->routeIs('converter.*')],
            ['spark', 'Săn deal', route('deals.index'), request()->routeIs('deals.*')],
            ['tag', 'Voucher', route('vouchers.index'), request()->routeIs('vouchers.*')],
            ['chart', 'Lịch sử giá', route('seo.price.index'), request()->routeIs('seo.price.*')],
            ['list', 'Hướng dẫn', route('articles.index'), request()->routeIs('articles.*')],
            ['orders', 'Đơn hàng', route('orders.index'), request()->routeIs('orders.*')],
            ['wallet', 'Ví tiền', route('wallet.index'), request()->routeIs('wallet.*')],
        ];
    $mobileNavItems = $navItems;
    $flashToasts = [];
    if (! $isAuthPage) {
        foreach (['success' => 'success', 'status' => 'success', 'error' => 'error', 'warning' => 'warning', 'info' => 'info'] as $key => $tone) {
            if (is_string(session($key))) {
                $flashToasts[] = ['tone' => $tone, 'message' => session($key)];
            }
        }
    }
@endphp
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @includeIf('partials.internal-analytics-token')
    <meta name="theme-color" content="#fafaf9" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#181716" media="(prefers-color-scheme: dark)">
    <link rel="manifest" href="{{ \App\Support\PublicAsset::url('app-manifest.json') }}">
    <meta name="apple-mobile-web-app-title" content="{{ $brandName }}">
    @if($customFaviconUrl !== \App\Models\AppSetting::DEFAULT_FAVICON_URL)
        <link rel="icon" href="{{ $customFaviconUrl }}">
    @else
        <link rel="icon" href="{{ \App\Support\PublicAsset::url('favicon.ico') }}" sizes="any">
        <link rel="icon" type="image/svg+xml" href="{{ \App\Support\PublicAsset::url('favicon.svg') }}">
        <link rel="icon" type="image/png" sizes="48x48" href="{{ \App\Support\PublicAsset::url('brand/favicon-48.png') }}">
        <link rel="icon" type="image/png" sizes="192x192" href="{{ \App\Support\PublicAsset::url('brand/favicon-192.png') }}">
        <link rel="apple-touch-icon" sizes="180x180" href="{{ \App\Support\PublicAsset::url('brand/apple-touch-icon.png') }}">
    @endif
    <x-seo.head :seo="app(\App\Services\SeoManager::class)->metadata(request(), $brandName, trim($__env->yieldContent('title', $brandName . ' | Hoàn tiền mua sắm')), trim($__env->yieldContent('description', $brandSlogan)))" :brand="$brandName" />
    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if($customPrimaryColor !== \App\Models\AppSetting::DEFAULT_BRAND_PRIMARY_COLOR)
        <style @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>:root{--primary:{{ $customPrimaryColor }};--brand:{{ $customPrimaryColor }};}</style>
    @endif
    @stack('head')
</head>
<body>
    <a href="#main-content" class="skip-link">Chuyển đến nội dung chính</a>
    <div id="nav-progress-bar" aria-hidden="true"></div>
    <div id="toast-root" popover="manual" data-flash-toasts='@json($flashToasts)' class="toast-root"></div>
    @if($announcementText !== null && ! $isAuthPage)
        <div role="region" aria-label="Thông báo hệ thống" class="site-announcement">
            <div class="app-container site-announcement-inner">
                @if($announcementUrl !== null)
                    <a href="{{ $announcementUrl }}">{{ $announcementText }}</a>
                @else
                    <span>{{ $announcementText }}</span>
                @endif
            </div>
        </div>
    @endif

    <header class="site-header" data-authenticated="{{ $authUser ? 'true' : 'false' }}">
        <div class="app-container site-header-inner">
            <a href="{{ route('converter.index') }}" class="site-brand">
                <x-brand-logo size="sm" :name="$brandName" />
            </a>
            <a class="auth-header-help" href="{{ $supportUrl ?: route('seo.contact') }}" @if($supportUrl) target="_blank" rel="noopener noreferrer" @endif>Hỗ trợ @if($supportUrl)<x-ui-icon name="external" />@endif</a>
            <nav aria-label="Điều hướng chính" class="desktop-nav">
                @foreach ($navItems as [$icon, $label, $href, $active])
                    <a href="{{ $href }}" @if ($active) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            <div class="site-header-actions">
                @auth
                    <a href="{{ route('wallet.index') }}" class="header-balance num-tabular" aria-label="Số dư khả dụng {{ number_format($availableBalance, 0, ',', '.') }} đồng">
                        <x-ui-icon name="wallet" />
                        <span>{{ number_format($availableBalance, 0, ',', '.') }}đ</span>
                    </a>
                    <button type="button" class="header-account" data-account-open aria-label="Mở tài khoản" aria-haspopup="dialog" aria-expanded="false" aria-controls="header-account-dialog">
                        <x-user-avatar :user="$authUser" />
                    </button>
                @else
                    @if (request()->routeIs('login'))
                        <a href="{{ route('register') }}" class="header-link">Đăng ký</a>
                    @else
                        @unless (request()->routeIs('register'))
                            <a href="{{ route('register') }}" class="header-link desktop-register">Đăng ký</a>
                        @endunless
                        <a href="{{ route('login') }}" class="btn btn-primary header-login">Đăng nhập</a>
                    @endif
                @endauth
                <button type="button" class="site-menu-toggle" data-site-menu-open aria-label="Mở menu" aria-controls="site-menu" aria-expanded="false" hidden>
                    <span class="site-menu-glyph" aria-hidden="true"><span></span><span></span></span>
                </button>
            </div>
        </div>
        <div id="site-menu" class="site-menu" aria-hidden="true" inert>
            <div class="app-container site-menu-content">
                <nav aria-label="Điều hướng di động" class="site-menu-nav">
                    @foreach ($mobileNavItems as [$icon, $label, $href, $active])
                        <a href="{{ $href }}" @if ($active) aria-current="page" @endif>
                            <span class="site-menu-icon"><x-ui-icon :name="$icon" /></span>
                            <span>{{ $label }}</span>
                            <x-ui-icon name="arrow" class="site-menu-arrow" />
                        </a>
                    @endforeach
                </nav>
                <div class="site-menu-secondary">
                    <button type="button" data-install-open>
                        <x-ui-icon name="download" /> Thêm vào màn hình chính
                    </button>
                    @if($setting->isVipEnabled())
                        <a href="{{ route('vip.index') }}" @if(request()->routeIs('vip.*')) aria-current="page" @endif>Gói VIP</a>
                    @endif
                    @if($setting->isReferralEnabled())
                        <a href="{{ route('referrals.index') }}" @if(request()->routeIs('referrals.*')) aria-current="page" @endif>Mời bạn bè</a>
                    @endif
                    @if($setting->isMissionsEnabled() || $setting->isPromoCodesEnabled())
                        <a href="{{ route('growth.index') }}" @if(request()->routeIs('growth.*')) aria-current="page" @endif>Ưu đãi thành viên</a>
                    @endif
                    @guest
                        <a href="{{ route('login') }}" @if(request()->routeIs('login')) aria-current="page" @endif>Đăng nhập</a>
                        <a href="{{ route('register') }}" @if(request()->routeIs('register')) aria-current="page" @endif>Đăng ký</a>
                    @endguest
                    <a href="{{ $supportUrl ?: route('seo.contact') }}" @if ($supportUrl) target="_blank" rel="noopener noreferrer" @endif>
                        Hỗ trợ <x-ui-icon :name="$supportUrl ? 'external' : 'arrow'" />
                    </a>
                </div>
            </div>
        </div>
        @auth
            <dialog id="header-account-dialog" class="header-account-dialog" aria-labelledby="header-account-title">
                <div class="account-popover">
                    <div class="account-popover-identity">
                        <x-user-avatar :user="$authUser" />
                        <div class="account-popover-person">
                            <strong id="header-account-title">{{ $authUser->name }}</strong>
                            <span>{{ $authUser->email ?: ($authUser->telegram_username ? '@'.$authUser->telegram_username : 'Chưa thiết lập email') }}</span>
                            <small>{{ $authUser->is_admin ? 'Quản trị viên' : 'Thành viên' }}</small>
                        </div>
                        <button type="button" class="account-popover-close" data-account-close aria-label="Đóng tài khoản"><x-ui-icon name="close" /></button>
                    </div>
                    <div class="account-popover-balances">
                        <a href="{{ route('wallet.index') }}" class="account-popover-balance">
                            <span>Số dư khả dụng</span><strong data-account-balance class="num-tabular">{{ number_format($availableBalance, 0, ',', '.') }}đ</strong>
                        </a>
                        <a href="{{ route('wallet.index', ['bucket' => 'pending']) }}" class="account-popover-balance">
                            <span>Tiền hoàn đang chờ</span><strong class="num-tabular">{{ number_format((int) $authUser->pending_balance, 0, ',', '.') }}đ</strong>
                        </a>
                    </div>
                    <nav class="account-popover-nav" aria-label="Quản lý tài khoản">
                        <a href="{{ route('profile.edit') }}"><x-ui-icon name="account" /> Hồ sơ cá nhân</a>
                        <a href="{{ route('wallet.index') }}"><x-ui-icon name="wallet" /> Ví tiền</a>
                        <a href="{{ route('profile.edit', ['section'=>'bank']) }}"><x-ui-icon name="bank" /> Tài khoản ngân hàng</a>
                        <a href="{{ route('profile.edit', ['section'=>'connections']) }}"><x-ui-icon name="link" /> Tài khoản liên kết</a>
                        <a href="{{ route('profile.edit', ['section'=>'security']) }}"><x-ui-icon name="shield" /> Bảo mật</a>
                        @if($setting->isReferralEnabled() || $setting->isVipEnabled() || $setting->isMissionsEnabled() || $setting->isPromoCodesEnabled() || $authUser->is_admin)
                            <hr class="account-popover-divider" aria-hidden="true">
                        @endif
                        @if($setting->isReferralEnabled())
                            <a href="{{ route('referrals.index') }}"><x-ui-icon name="users" /> Mời bạn bè</a>
                        @endif
                        @if($setting->isVipEnabled())
                            <a href="{{ route('vip.index') }}"><x-ui-icon name="crown" /> Gói VIP</a>
                        @endif
                        @if($setting->isMissionsEnabled() || $setting->isPromoCodesEnabled())
                            <a href="{{ route('growth.index') }}"><x-ui-icon name="gift" /> Ưu đãi thành viên</a>
                        @endif
                        @if($authUser->is_admin)
                            <a href="{{ route('filament.admin.pages.dashboard') }}"><x-ui-icon name="shield" /> Trang quản trị</a>
                        @endif
                    </nav>
                    <div class="account-popover-logout">
                        <button type="button" data-logout-open aria-haspopup="dialog"><x-ui-icon name="logout" /> Đăng xuất</button>
                    </div>
                </div>
            </dialog>
            <dialog id="header-logout-dialog" class="settings-connection-dialog" aria-labelledby="logout-title" aria-describedby="logout-description">
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <h3 id="logout-title">Đăng xuất khỏi tài khoản?</h3>
                    <p id="logout-description" class="field-hint">Bạn có thể đăng nhập lại bất cứ lúc nào để tiếp tục sử dụng dịch vụ.</p>
                    <div class="settings-connection-dialog-actions">
                        <button type="button" class="btn btn-secondary" data-logout-close autofocus>Ở lại</button>
                        <button type="submit" class="btn btn-primary">Đăng xuất</button>
                    </div>
                </form>
            </dialog>
        @endauth
        <noscript>
            <details class="app-container site-menu-fallback">
                <summary>Menu</summary>
                <nav aria-label="Điều hướng di động" class="site-menu-nav">
                    @foreach ($navItems as [$icon, $label, $href, $active])
                        <a href="{{ $href }}" @if ($active) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                    @auth
                        <a href="{{ route('profile.edit') }}">Tài khoản</a>
                        <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">Đăng xuất</button></form>
                    @else
                        <a href="{{ route('register') }}">Đăng ký</a>
                    @endauth
                    @if ($authUser?->is_admin)
                        <a href="{{ route('filament.admin.pages.dashboard') }}">Quản trị</a>
                    @endif
                </nav>
            </details>
        </noscript>
    </header>

    <main id="main-content" class="app-container site-main" tabindex="-1">
        @yield('content')
    </main>

    @php
        $compactFooter = $isAuthPage;
        $footerTelegram = $setting->isTelegramConfigured() ? $setting->effectiveTelegramBotUsername() : null;
        $exploreLinks = [
            ['Đổi link hoàn tiền', route('converter.index')],
            ['Check giá sản phẩm', route('seo.check-price')],
            ['Check hoàn tiền', route('seo.check-cashback')],
            ['Săn deal', route('deals.index')],
            ['Mã giảm giá', route('vouchers.index')],
            ['Lịch sử giá', route('seo.price.index')],
        ];
        if ($setting->isVipEnabled()) {
            $exploreLinks[] = ['Gói VIP', route('vip.index')];
        }
        if ($setting->isReferralEnabled()) {
            $exploreLinks[] = ['Mời bạn bè', route('referrals.index')];
        }
        if ($setting->isMissionsEnabled() || $setting->isPromoCodesEnabled()) {
            $exploreLinks[] = ['Ưu đãi thành viên', route('growth.index')];
        }
        $footerGroups = [
            'Khám phá' => $exploreLinks,
            'Hỗ trợ' => [
                ['Hướng dẫn sử dụng', route('articles.index')],
                ['Điều kiện hoàn tiền', route('seo.cashback-policy')],
                ['Liên hệ hỗ trợ', route('seo.contact')],
            ],
            'Về chúng tôi' => [
                ['Giới thiệu', route('seo.about')],
                ['Người vận hành', route('seo.about').'#nguoi-phu-trach'],
            ],
        ];
    @endphp
    <footer class="site-footer" data-footer-variant="{{ $compactFooter ? 'compact' : 'full' }}">
        <div class="app-container site-footer-inner">
            @unless($compactFooter)
                <div class="site-footer-grid">
                    <div class="site-footer-brand">
                        <a class="site-footer-brand-link" href="{{ route('converter.index') }}"><x-brand-logo :name="$brandName" /></a>
                        <p>{{ $setting->effectiveFooterDescription() }}</p>
                    </div>
                    @foreach($footerGroups as $heading => $links)
                        <nav class="site-footer-group" aria-label="{{ $heading }}">
                            <p class="site-footer-heading">{{ $heading }}</p>
                            <ul>
                                @foreach($links as [$label, $href])
                                    <li><a href="{{ $href }}">{{ $label }}</a></li>
                                @endforeach
                            </ul>
                        </nav>
                    @endforeach
                    <nav class="site-footer-group" aria-label="Kênh kết nối">
                        <p class="site-footer-heading">Kết nối</p>
                        <ul>
                            @if($footerTelegram)
                                <li><a href="https://t.me/{{ $footerTelegram }}" target="_blank" rel="noopener noreferrer"><img src="{{ \App\Support\PublicAsset::url('brand/telegram.svg') }}" width="20" height="20" alt="" aria-hidden="true"> Telegram</a></li>
                            @endif
                            @if($contactZalo !== '')
                                <li><a href="https://zalo.me/{{ $contactZalo }}" target="_blank" rel="noopener noreferrer"><img src="{{ \App\Support\PublicAsset::url('brand/zalo.svg') }}" width="20" height="20" alt="" aria-hidden="true"> Zalo</a></li>
                            @endif
                            @if($contactEmail !== '')
                                <li><a href="mailto:{{ $contactEmail }}"><img src="{{ \App\Support\PublicAsset::url('brand/gmail.svg') }}" width="20" height="20" alt="" aria-hidden="true"> Email</a></li>
                            @endif
                            @if($supportUrl && rtrim($supportUrl, '/') !== 'https://zalo.me/'.$contactZalo && rtrim($supportUrl, '/') !== 'https://t.me/'.$footerTelegram)
                                <li><a href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer">Kênh hỗ trợ khác <x-ui-icon name="external" /></a></li>
                            @endif
                        </ul>
                    </nav>
                </div>
                <p class="site-footer-disclosure">{{ $setting->effectiveFooterDisclosure() }}</p>
            @endunless
            <div class="site-footer-bottom">
                <p class="site-footer-copyright">© {{ now()->year }} {{ $brandName }}</p>
                <nav class="site-footer-legal" aria-label="Pháp lý và quyền riêng tư">
                    @if($compactFooter)
                        <a href="{{ route('seo.contact') }}">Hỗ trợ</a>
                    @endif
                    <a href="{{ route('seo.privacy') }}">Chính sách bảo mật</a>
                    <a href="{{ route('seo.terms') }}">Điều khoản sử dụng</a>
                    <a href="{{ route('seo.privacy-center') }}">Cài đặt quyền riêng tư</a>
                </nav>
            </div>
        </div>
    </footer>
    @if(!auth()->user()?->is_admin)
        <x-privacy-consent />
    @endif
    <section class="install-invite" data-install-invite hidden aria-label="Thêm vào màn hình chính">
        <x-brand-logo :show-text="false" :name="$brandName" aria-hidden="true" />
        <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold leading-snug text-balance">Thêm vào màn hình chính</p>
            <p class="truncate text-xs text-muted-foreground">{{ $brandName }}</p>
        </div>
        <button type="button" class="btn btn-primary btn-sm shrink-0" data-install-open>Cài đặt</button>
        <button type="button" class="btn btn-ghost size-11 shrink-0" data-install-dismiss aria-label="Để sau"><x-ui-icon name="close" /></button>
    </section>

    @include('partials.page-navigation-skeleton')
    <template id="page-navigation-error-template">
        <section class="page-loading-shell">
            <p class="page-title" data-shell-h1></p>
            <div class="page-skel-panel page-navigation-error" role="alert">
                <h2 class="section-title">Chưa tải được trang</h2>
                <p class="page-description">Kiểm tra kết nối mạng rồi thử lại.</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="btn btn-primary" data-page-retry>Thử lại</button>
                    <a href="#" class="btn btn-secondary" data-page-full-reload>Tải lại trang</a>
                </div>
            </div>
        </section>
    </template>
    <template id="page-navigation-not-found-template">
        <section class="page-loading-shell">
            <h1 class="page-title section-title">Không tìm thấy trang</h1>
            <div class="page-skel-panel page-navigation-error" role="alert">
                <p class="page-description">Nội dung bạn tìm không tồn tại hoặc đã được di chuyển. Hãy thử một trong các liên kết dưới đây.</p>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('converter.index') }}" class="btn btn-primary">Về trang chủ</a>
                    <a href="{{ route('vouchers.index') }}" class="btn btn-secondary">Tìm voucher</a>
                    <a href="{{ route('articles.index') }}" class="btn btn-secondary">Xem hướng dẫn</a>
                </div>
            </div>
        </section>
    </template>
    @stack('scripts')
</body>
</html>
