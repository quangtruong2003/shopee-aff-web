<?php

namespace App\Providers\Filament;

use App\Filament\Auth\AdminLogin;
use App\Filament\Widgets\DashboardStatsOverview;
use App\Http\Controllers\AdminPasskeyController;
use App\Http\Controllers\AdminRecordSearchController;
use App\Http\Controllers\ShopeeMobileLinkDiagnosticController;
use App\Http\Controllers\ShopeeWorkerConsoleController;
use App\Http\Middleware\AdminSessionSecurity;
use App\Support\PublicAsset;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('Shopee Cashback Admin')
            ->brandLogo(fn () => view('filament.brand-logo'))
            ->brandLogoHeight('2.25rem')
            ->favicon(PublicAsset::url('favicon.svg'))
            ->authGuard('admin')
            ->strictAuthorization()
            ->login(AdminLogin::class)
            ->routes(function (): void {
                Route::prefix('passkeys/login')->name('passkeys.')->middleware('throttle:10,1,admin-passkey-login')->group(function (): void {
                    Route::post('options', [AdminPasskeyController::class, 'loginOptions'])->block(10, 10)->name('login-options');
                    Route::post('/', [AdminPasskeyController::class, 'login'])->block(10, 10)->name('login');
                });
            })
            ->authenticatedRoutes(function (): void {
                Route::get('shopee-mobile-link-diagnostic', [ShopeeMobileLinkDiagnosticController::class, 'show'])
                    ->middleware('throttle:20,1,shopee-mobile-diagnostic')->name('shopee-mobile-link-diagnostic.show');
                Route::get('shopee-mobile-link-diagnostic/open/{run}', [ShopeeMobileLinkDiagnosticController::class, 'open'])
                    ->where('run', '[a-f0-9]{24}')->middleware('throttle:20,1,shopee-mobile-diagnostic-open')->name('shopee-mobile-link-diagnostic.open');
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
                'primary' => Color::hex('#d13d22'),
            ])
            ->assets([
                Css::make('admin-panel', PublicAsset::url('filament-admin.css'))
                    ->html(fn (): string => e(PublicAsset::url('filament-admin.css'))),
            ])
            ->databaseNotifications()
            ->databaseNotificationsPollingInterval('15s')
            ->globalSearch(false)
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE, fn () => view('filament.partials.command-palette'))
            ->navigationGroups([
                'Hoàn tiền & Đơn hàng',
                'Tài chính',
                'Thành viên',
                'Affiliate & Dữ liệu',
                'Nội dung',
                'SEO & Phân tích',
                'Pháp lý & quyền riêng tư',
                NavigationGroup::make('Cài đặt hệ thống')->collapsed(),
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
    }
}
