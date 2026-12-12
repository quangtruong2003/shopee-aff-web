@php
    $setting = $appSetting ?? \App\Models\AppSetting::current();
    $brandName = $setting->brand_name ?: config('app.name', 'Shopee Hoàn Tiền');
    $brandSlogan = $setting->brand_slogan ?: 'Đổi link Shopee, theo dõi đơn và rút tiền về ngân hàng.';
    $supportUrl = $setting->support_url;
    $authUser = auth()->user();
    $availableBalance = (int) ($authUser?->available_balance ?? 0);
    $navItems = [
        ['link', 'Đổi link', route('converter.index'), request()->routeIs('converter.*')],
        ['spark', 'Săn deal', route('deals.index'), request()->routeIs('deals.*')],
        ['tag', 'Voucher', route('vouchers.index'), request()->routeIs('vouchers.*')],
        ['orders', 'Đơn hàng', route('orders.index'), request()->routeIs('orders.*')],
        ['wallet', 'Ví tiền', route('wallet.index'), request()->routeIs('wallet.*')],
        ['account', 'Tài khoản', $authUser ? route('profile.edit') : route('login'), request()->routeIs('profile.*', 'login', 'register')],
    ];
    $flashToasts = [];
    foreach (['success' => 'success', 'status' => 'success', 'error' => 'error', 'warning' => 'warning', 'info' => 'info'] as $key => $tone) {
        if (is_string(session($key))) {
            $flashToasts[] = ['tone' => $tone, 'message' => session($key)];
        }
    }
@endphp
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#fafaf9">
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('brand/apple-touch-icon.png') }}">
    <x-seo.head :seo="app(\App\Services\SeoManager::class)->metadata(request(), $brandName, trim($__env->yieldContent('title', $brandName . ' | Hoàn tiền Shopee')), trim($__env->yieldContent('description', $brandSlogan)))" :brand="$brandName" />
    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('head')
</head>
<body>
    <a href="#main-content" class="skip-link">Chuyển đến nội dung chính</a>
    <div id="nav-progress-bar" aria-hidden="true"></div>
    <div id="toast-root" data-flash-toasts='@json($flashToasts)' class="toast-root" aria-live="polite" aria-atomic="false"></div>

    <header class="site-header" data-authenticated="{{ $authUser ? 'true' : 'false' }}">
        <div class="app-container site-header-inner">
            <a href="{{ route('converter.index') }}" class="site-brand">
                <x-brand-logo size="sm" :name="$brandName" />
            </a>
            <a class="auth-header-help" href="{{ $supportUrl ?: route('seo.contact') }}" @if($supportUrl) target="_blank" rel="noopener noreferrer" @endif>Hỗ trợ <x-ui-icon name="external" /></a>
            <nav aria-label="Điều hướng chính" class="desktop-nav">
                @foreach ($navItems as [$icon, $label, $href, $active])
                    <a href="{{ $href }}" @if ($active) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            <div class="site-header-actions">
                @auth
                    @if ($authUser->is_admin)
                        <a href="{{ route('filament.admin.pages.dashboard') }}" class="header-link header-admin">Quản trị</a>
                    @endif
                    <a href="{{ route('wallet.index') }}" class="header-balance num-tabular" aria-label="Số dư khả dụng {{ number_format($availableBalance, 0, ',', '.') }} đồng">
                        <x-ui-icon name="wallet" />
                        <span>{{ number_format($availableBalance, 0, ',', '.') }}đ</span>
                    </a>
                @else
                    @if (request()->routeIs('login'))
                        <a href="{{ route('register') }}" class="header-link">Đăng ký</a>
                    @else
                        @unless (request()->routeIs('register'))
                            <a href="{{ route('register') }}" class="header-link desktop-register">Đăng ký</a>
                        @endunless
                        <a href="{{ route('login') }}" class="btn btn-secondary header-login">Đăng nhập</a>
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
                    @foreach ($navItems as [$icon, $label, $href, $active])
                        @continue(! $authUser && $label === 'Tài khoản')
                        @if ($label === 'Tài khoản')
                            <div class="site-menu-account-row">
                                <a href="{{ $href }}" @if ($active) aria-current="page" @endif>{{ $label }}</a>
                                <a href="{{ route('wallet.index') }}" class="site-menu-balance num-tabular" aria-label="Số dư khả dụng {{ number_format($availableBalance, 0, ',', '.') }} đồng">
                                    <x-ui-icon name="wallet" />
                                    <span>{{ number_format($availableBalance, 0, ',', '.') }}đ</span>
                                </a>
                            </div>
                        @else
                            <a href="{{ $href }}" @if ($active) aria-current="page" @endif>{{ $label }}</a>
                        @endif
                    @endforeach
                </nav>
                <div class="site-menu-secondary">
                    @guest
                        <a href="{{ route('login') }}" @if(request()->routeIs('login')) aria-current="page" @endif>Đăng nhập</a>
                        <a href="{{ route('register') }}" @if(request()->routeIs('register')) aria-current="page" @endif>Đăng ký</a>
                    @endguest
                    @if ($authUser?->is_admin)
                        <a href="{{ route('filament.admin.pages.dashboard') }}">Quản trị</a>
                    @endif
                    @if ($supportUrl)
                        <a href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer">Hỗ trợ <x-ui-icon name="external" /></a>
                    @endif
                    @auth
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="site-menu-logout">Đăng xuất</button>
                        </form>
                    @endauth
                </div>
            </div>
        </div>
        <noscript>
            <details class="app-container site-menu-fallback">
                <summary>Menu</summary>
                <nav aria-label="Điều hướng di động" class="site-menu-nav">
                    @foreach ($navItems as [$icon, $label, $href, $active])
                        <a href="{{ $href }}" @if ($active) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                    @guest
                        <a href="{{ route('register') }}">Đăng ký</a>
                    @endguest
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
        $compactFooter = request()->routeIs('login', 'register', 'password.*', 'verification.*', 'auth.*');
        $footerTelegram = $setting->isTelegramConfigured() ? $setting->effectiveTelegramBotUsername() : null;
        $footerGroups = [
            'Khám phá' => [
                ['Đổi link hoàn tiền', route('converter.index')],
                ['Săn deal Shopee', route('deals.index')],
                ['Mã giảm giá', route('vouchers.index')],
                ['Lịch sử giá', route('seo.price.index')],
            ],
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
                        <p>Mua sắm thông minh, tiết kiệm hơn với hoàn tiền, voucher và công cụ theo dõi giá Shopee.</p>
                    </div>
                    @foreach($footerGroups as $heading => $links)
                        <nav class="site-footer-group" aria-label="{{ $heading }}">
                            <h2>{{ $heading }}</h2>
                            <ul>
                                @foreach($links as [$label, $href])
                                    <li><a href="{{ $href }}">{{ $label }}</a></li>
                                @endforeach
                            </ul>
                        </nav>
                    @endforeach
                    <nav class="site-footer-group" aria-label="Kênh kết nối">
                        <h2>Kết nối</h2>
                        <ul>
                            @if($footerTelegram)
                                <li><a href="https://t.me/{{ $footerTelegram }}" target="_blank" rel="noopener noreferrer"><img src="{{ asset('brand/telegram.svg') }}" width="20" height="20" alt="" aria-hidden="true"> Telegram</a></li>
                            @endif
                            <li><a href="https://zalo.me/{{ config('seo.identity.zalo_number') }}" target="_blank" rel="noopener noreferrer"><img src="{{ asset('brand/zalo.svg') }}" width="20" height="20" alt="" aria-hidden="true"> Zalo</a></li>
                            <li><a href="mailto:{{ config('seo.identity.email') }}"><img src="{{ asset('brand/gmail.svg') }}" width="20" height="20" alt="" aria-hidden="true"> Email</a></li>
                            @if($supportUrl && rtrim($supportUrl, '/') !== 'https://zalo.me/'.config('seo.identity.zalo_number') && rtrim($supportUrl, '/') !== 'https://t.me/'.$footerTelegram)
                                <li><a href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer">Kênh hỗ trợ khác <x-ui-icon name="external" /></a></li>
                            @endif
                        </ul>
                    </nav>
                </div>
                <p class="site-footer-disclosure">Nền tảng độc lập, không phải website chính thức của Shopee. Website có sử dụng liên kết tiếp thị và có thể nhận hoa hồng từ giao dịch đủ điều kiện.</p>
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

    @include('partials.page-navigation-skeleton')
    <template id="page-navigation-error-template">
        <section class="page-loading-shell">
            <h1 class="page-title"></h1>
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
    @stack('scripts')
</body>
</html>
