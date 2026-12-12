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

    <footer class="site-footer">
        <div class="app-container site-footer-inner flex-wrap">
            <span>{{ $brandName }}</span>
            <nav aria-label="Thông tin và hỗ trợ" class="flex flex-wrap items-center gap-4">
                <a href="{{ route('articles.index') }}">Hướng dẫn</a>
                <a href="{{ route('seo.about') }}">Giới thiệu</a>
                <a href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a>
                <a href="{{ route('seo.price.index') }}">Lịch sử giá</a>
                <a data-auth-legal href="{{ route('seo.privacy') }}">Bảo mật</a>
                <a data-auth-legal href="{{ route('seo.terms') }}">Điều khoản</a>
                <a href="{{ route('seo.contact') }}">Liên hệ</a>
                @if(app(\App\Services\SeoManager::class)->analyticsId(request()))
                    <button type="button" class="text-link" data-auth-legal data-analytics-preferences>Quyền riêng tư thống kê</button>
                @endif
                @if ($supportUrl)
                    <a href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer">Hỗ trợ <x-ui-icon name="external" /></a>
                @endif
            </nav>
        </div>
        @if(app(\App\Services\SeoManager::class)->analyticsId(request()))
            <section data-analytics-consent hidden class="app-container py-3 space-y-2" aria-label="Cài đặt thống kê">
                <p class="text-sm">Cho phép Google Analytics đo lượt xem công khai và các mốc đăng ký, tạo link, nhấp link và hoàn tiền? Không bắt buộc để dùng dịch vụ. <a class="text-link" href="{{ route('seo.privacy') }}">Tìm hiểu</a>.</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="btn btn-secondary" data-analytics-choice="denied">Không đồng ý</button>
                    <button type="button" class="btn btn-primary" data-analytics-choice="granted">Đồng ý</button>
                </div>
            </section>
        @endif
    </footer>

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
