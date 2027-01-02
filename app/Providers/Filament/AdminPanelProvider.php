<?php

namespace App\Providers\Filament;

use App\Filament\Auth\AdminLogin;
use App\Filament\Pages\AdminPasskeys;
use App\Filament\Pages\AdminSettings;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\AdminAuditLogs\Pages\ListAdminAuditLogs;
use App\Filament\Resources\AffiliateAccounts\Pages\ListAffiliateAccounts;
use App\Filament\Resources\Articles\Pages\ListArticles;
use App\Filament\Resources\CashbackOrders\Pages\ListCashbackOrders;
use App\Filament\Resources\ConvertedLinks\Pages\ListConvertedLinks;
use App\Filament\Resources\FlashCampaigns\Pages\ListFlashCampaigns;
use App\Filament\Resources\ImportBatches\Pages\ListImportBatches;
use App\Filament\Resources\Missions\Pages\ListMissions;
use App\Filament\Resources\PrivacyRequests\Pages\ManagePrivacyRequests;
use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
use App\Filament\Resources\ReferralCommissions\Pages\ListReferralCommissions;
use App\Filament\Resources\Referrals\Pages\ListReferrals;
use App\Filament\Resources\SeoMetadata\Pages\ManageSeoMetadata;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\VipPlans\Pages\ListVipPlans;
use App\Filament\Resources\VipSubscriptions\Pages\ListVipSubscriptions;
use App\Filament\Resources\WalletTransactions\Pages\ListWalletTransactions;
use App\Filament\Resources\Withdrawals\Pages\ListWithdrawals;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\AdminTable;
use App\Filament\Widgets\DashboardStatsOverview;
use App\Http\Controllers\AdminGmailSmtpController;
use App\Http\Controllers\AdminPasskeyController;
use App\Http\Controllers\AdminRecordSearchController;
use App\Http\Controllers\ShopeeWorkerConsoleController;
use App\Http\Middleware\AdminSessionSecurity;
use App\Models\AppSetting;
use App\Support\AdminInitialsAvatarProvider;
use App\Support\PublicAsset;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Vite;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Throwable;

class AdminPanelProvider extends PanelProvider
{
    /**
     * Stone Commerce brand Red-Orange scale calibrated for Filament v5 WCAG AA contrast maps.
     *
     * @var array<int, string>
     */
    public const BRAND_PRIMARY = [
        50 => '#fff4ef',
        100 => '#ffe6db',
        200 => '#fcc8b4',
        300 => '#ffb39e',
        400 => '#ff8668',
        500 => '#ee4d2d',
        600 => '#d13d22',
        700 => '#b8321c',
        800 => '#962917',
        900 => '#7a2315',
        950 => '#5a170c',
    ];

    /**
     * Native list pages that own optional column preferences and their
     * static column-restore slots rendered before the table content.
     *
     * @var array<class-string, string>
     */
    private const COLUMN_RESTORE_PAGES = [
        ListAdminAuditLogs::class => 'admin-audit-logs',
        ListAffiliateAccounts::class => 'affiliate-accounts',
        ListArticles::class => 'articles',
        ListCashbackOrders::class => 'cashback-orders',
        ListConvertedLinks::class => 'converted-links',
        ListFlashCampaigns::class => 'flash-campaigns',
        ListImportBatches::class => 'import-batches',
        ListMissions::class => 'missions',
        ManagePrivacyRequests::class => 'privacy-requests',
        ListPromoCodes::class => 'promo-codes',
        ListReferralCommissions::class => 'referral-commissions',
        ListReferrals::class => 'referrals',
        ManageSeoMetadata::class => 'seo-metadata',
        ListUsers::class => 'users',
        ListVipPlans::class => 'vip-plans',
        ListVipSubscriptions::class => 'vip-subscriptions',
    ];

    public function panel(Panel $panel): Panel
    {
        $panel = $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName(fn (): string => self::resolveBrandName())
            ->brandLogo(fn () => view('filament.brand-logo'))
            ->brandLogoHeight('2.25rem')
            ->favicon(fn (): string => self::resolveFaviconUrl())
            ->font(
                'Be Vietnam Pro',
                url: fn (): ?string => self::localBeVietnamProUrl(),
                provider: LocalFontProvider::class,
            )
            ->authGuard('admin')
            ->defaultAvatarProvider(AdminInitialsAvatarProvider::class)
            ->strictAuthorization()
            ->login(AdminLogin::class)
            ->sidebarCollapsibleOnDesktop()
            ->breadcrumbs(true, hasNavigationHierarchy: true)
            ->unsavedChangesAlerts()
            ->spa(hasPrefetching: true)
            ->spaUrlExceptions(fn (): array => [
                '*/admin/login',
                '*/admin/login/*',
                '*/admin/logout',
                '*/admin/analytics*export*',
                '*/admin/shopee-worker-console',
                '*/admin/shopee-worker-console/*',
                '*/admin/gmail-smtp/save',
            ])
            ->errorNotifications(false)
            ->bootUsing(static function (): void {
                AdminTable::configureDefaults();

                $translator = app('translator');
                $translator->load('filament-panels', 'layout', 'vi');
                $translator->addLines([
                    'layout.skip_to_content.label' => 'Chuyển tới nội dung chính',
                ], 'vi', 'filament-panels');
            })
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->routes(function (): void {
                Route::prefix('passkeys/login')->name('passkeys.')->middleware('throttle:10,1,admin-passkey-login')->group(function (): void {
                    Route::post('options', [AdminPasskeyController::class, 'loginOptions'])->block(10, 10)->name('login-options');
                    Route::post('/', [AdminPasskeyController::class, 'login'])->block(10, 10)->name('login');
                });
            })
            ->authenticatedRoutes(function (): void {
                Route::post('gmail-smtp/save', [AdminGmailSmtpController::class, 'store'])->middleware('throttle:3,1,admin-gmail-smtp')->block(20, 20)->name('gmail-smtp.store');
                Route::get('shopee-worker-console', [ShopeeWorkerConsoleController::class, 'show'])
                    ->name('shopee-worker-console.show');
                Route::get('shopee-worker-console/authorize', [ShopeeWorkerConsoleController::class, 'authorizeSocket'])
                    ->middleware('throttle:30,1,lg-console')->name('shopee-worker-console.authorize');
                Route::post('palette-search', AdminRecordSearchController::class)
                    ->middleware('throttle:60,1,admin-palette-search')
                    ->name('palette.search');
                Route::prefix('passkeys')->name('passkeys.')->middleware('throttle:12,1,admin-passkeys')->group(function (): void {
                    Route::patch('cloudflare-access', [AdminPasskeyController::class, 'updateCloudflareAccess'])->block(10, 30)->name('cloudflare-access');
                    Route::patch('status', [AdminPasskeyController::class, 'updateStatus'])->block(10, 10)->name('status');
                    Route::post('options', [AdminPasskeyController::class, 'registrationOptions'])->block(10, 10)->name('registration-options');
                    Route::post('/', [AdminPasskeyController::class, 'register'])->block(10, 10)->name('register');
                    Route::patch('{key}', [AdminPasskeyController::class, 'rename'])->whereNumber('key')->name('rename');
                    Route::delete('{key}', [AdminPasskeyController::class, 'revoke'])->whereNumber('key')->name('revoke');
                });
            })
            ->colors([
                'primary' => self::BRAND_PRIMARY,
                'gray' => Color::Stone,
            ])
            ->assets([
                Css::make('admin-panel', PublicAsset::url('filament-admin.css'))
                    ->html(fn (): string => e(PublicAsset::url('filament-admin.css'))),
            ])
            ->databaseNotifications()
            ->databaseNotificationsPollingInterval(fn (): ?string => self::resolveNotificationPollingInterval())
            ->globalSearch(false)
            ->userMenuItems([
                'profile' => Action::make('profile')
                    ->label(fn (): string => (string) (Filament::auth()->user()?->name ?? 'Quản trị viên'))
                    ->icon(Heroicon::OutlinedUserCircle)
                    ->sort(-100),
                'adminSettings' => Action::make('adminSettings')
                    ->label('Cài đặt admin')
                    ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                    ->url(fn (): string => AdminSettings::getUrl())
                    ->sort(-30),
                'accountSecurity' => Action::make('accountSecurity')
                    ->label('Bảo mật tài khoản')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->url(fn (): string => AdminPasskeys::getUrl())
                    ->extraAttributes(AdminLoadingRegion::referenceAttributes('/admin/passkeys'), merge: true)
                    ->sort(-20),
                'systemSettings' => Action::make('systemSettings')
                    ->label('Cài đặt hệ thống')
                    ->icon(Heroicon::OutlinedCog6Tooth)
                    ->url(fn (): string => ManageSettings::getUrl())
                    ->extraAttributes(AdminLoadingRegion::referenceAttributes('/admin/manage-settings'), merge: true)
                    ->sort(-10),
            ])
            ->renderHook(PanelsRenderHook::TOPBAR_START, fn () => view('filament.partials.admin-topbar-brand'))
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn () => view('filament.partials.admin-sidebar-start'))
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_END, fn () => view('filament.partials.sidebar-auto-expand'))
            ->renderHook(PanelsRenderHook::SIDEBAR_FOOTER, fn () => view('filament.partials.admin-sidebar-footer'))
            ->renderHook(TablesRenderHook::TOOLBAR_AFTER, fn () => view('filament.partials.table-scroll-hint'))
            ->renderHook(
                TablesRenderHook::CONTENT_BEFORE,
                fn () => view('filament.partials.admin-withdrawals-column-restore', ['ownerKey' => 'withdrawals']),
                scopes: ListWithdrawals::class,
            )
            ->renderHook(
                TablesRenderHook::CONTENT_BEFORE,
                fn () => view('filament.partials.admin-withdrawals-column-restore', ['ownerKey' => 'wallet-transactions']),
                scopes: ListWalletTransactions::class,
            )
            ->renderHook(
                PanelsRenderHook::PAGE_HEADER_ACTIONS_AFTER,
                fn () => view('filament.partials.admin-settings-header-loading-slot'),
                scopes: ManageSettings::class,
            )
            ->renderHook(
                PanelsRenderHook::PAGE_SUB_NAVIGATION_START_AFTER,
                fn () => view('filament.partials.admin-settings-pane-loading-slot'),
                scopes: ManageSettings::class,
            )
            ->renderHook(PanelsRenderHook::PAGE_START, fn () => view('filament.partials.admin-page-start'))
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('filament.partials.admin-skeleton'))
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('filament.partials.livewire-error-handler'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.partials.admin-preferences-head'))
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn () => app(Vite::class)('resources/js/admin-passkeys.js'),
                scopes: [AdminPasskeys::class, AdminLogin::class],
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn () => app(Vite::class)('resources/js/admin-money-input.js'),
            )
            ->navigationGroups([
                AdminNavigationGroup::make('Đơn hàng & Hoàn tiền')->icon(Heroicon::OutlinedShoppingBag),
                AdminNavigationGroup::make('Tài chính & Thành viên')->icon(Heroicon::OutlinedBanknotes),
                AdminNavigationGroup::make('Giới thiệu & VIP')->icon(Heroicon::OutlinedSparkles),
                AdminNavigationGroup::make('Khuyến mãi & Nhiệm vụ')->icon(Heroicon::OutlinedGift),
                AdminNavigationGroup::make('Affiliate')->icon(Heroicon::OutlinedLink),
                AdminNavigationGroup::make('Shopee')->icon(Heroicon::OutlinedShoppingCart),
                AdminNavigationGroup::make('Nội dung & Blog')->icon(Heroicon::OutlinedNewspaper),
                AdminNavigationGroup::make('SEO & Tăng trưởng')->icon(Heroicon::OutlinedChartBar),
                AdminNavigationGroup::make('Pháp lý & Riêng tư')->icon(Heroicon::OutlinedScale),
                AdminNavigationGroup::make('Cài đặt & Hệ thống')->icon(Heroicon::OutlinedCog6Tooth),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->widgets([DashboardStatsOverview::class])
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                AdminSessionSecurity::class,
            ], isPersistent: true);

        foreach (self::COLUMN_RESTORE_PAGES as $page => $ownerKey) {
            $panel->renderHook(
                TablesRenderHook::CONTENT_BEFORE,
                fn () => view('filament.partials.admin-withdrawals-column-restore', ['ownerKey' => $ownerKey]),
                scopes: $page,
            );
        }

        return $panel;
    }

    private static function resolveBrandName(): string
    {
        return self::safeSetting(static function (AppSetting $setting): string {
            $name = trim((string) $setting->brand_name);

            return $name !== '' ? $name.' Admin' : 'Shopee Cashback Admin';
        }, 'Shopee Cashback Admin');
    }

    private static function resolveFaviconUrl(): string
    {
        $fallback = PublicAsset::url('favicon.svg');

        return self::safeSetting(static function (AppSetting $setting) use ($fallback): string {
            if (method_exists($setting, 'effectiveBrandFaviconUrl')) {
                $url = trim((string) $setting->effectiveBrandFaviconUrl());
                if ($url === '' || $url === AppSetting::DEFAULT_FAVICON_URL) {
                    return $fallback;
                }

                return $url;
            }

            return $fallback;
        }, $fallback);
    }

    private static function resolveNotificationPollingInterval(): ?string
    {
        return self::safeSetting(static function (AppSetting $setting): ?string {
            if (method_exists($setting, 'effectiveAdminNotificationsPollingSeconds')) {
                $seconds = (int) $setting->effectiveAdminNotificationsPollingSeconds();

                return $seconds > 0 ? "{$seconds}s" : null;
            }

            return '60s';
        }, '60s');
    }

    /**
     * @template T
     *
     * @param  callable(AppSetting): T  $resolver
     * @param  T  $fallback
     * @return T
     */
    private static function safeSetting(callable $resolver, mixed $fallback): mixed
    {
        try {
            return $resolver(AppSetting::current());
        } catch (Throwable) {
            return $fallback;
        }
    }

    private static function localBeVietnamProUrl(): ?string
    {
        $manifestPath = public_path('build/fonts-manifest.json');
        if (! is_file($manifestPath)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($manifestPath), true);
        $file = is_array($decoded) ? ($decoded['style']['file'] ?? null) : null;
        if (! is_string($file) || $file === '' || ! is_file(public_path('build/'.$file))) {
            return null;
        }

        return asset('build/'.$file);
    }
}
