<?php

use App\Http\Controllers\ArticleController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\DealsController;
use App\Http\Controllers\GrowthHubController;
use App\Http\Controllers\InternalAnalyticsController;
use App\Http\Controllers\LegalCenterController;
use App\Http\Controllers\LinkConverterController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductHistoryController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicPriceController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\SeoConversionController;
use App\Http\Controllers\ShortLinkController;
use App\Http\Controllers\VipController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\WalletController;
use Illuminate\Support\Facades\Route;

Route::post('/analytics/internal', [InternalAnalyticsController::class, 'store'])->middleware('throttle:600,1,internal-analytics')->name('analytics.internal');
Route::get('/analytics/consent/status', [SeoConversionController::class, 'status'])->middleware('throttle:300,1,analytics-status')->name('analytics.status');
Route::post('/analytics/consent', [SeoConversionController::class, 'consent'])->middleware('throttle:120,1,analytics-consent')->name('analytics.consent');
Route::post('/analytics/click', [SeoConversionController::class, 'click'])->middleware('throttle:120,1,analytics-click')->name('analytics.click');

Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])
    ->middleware('throttle:30,1,sitemap-index')
    ->name('seo.sitemap');
Route::get('/indexnow-key.txt', [SeoController::class, 'indexNowKey'])->name('seo.indexnow.key');
Route::get('/robots.txt', [SeoController::class, 'robots'])->middleware('throttle:60,1,robots')->name('seo.robots');
Route::get('/sitemap-{group}.xml', [SeoController::class, 'sitemapGroup'])
    ->where('group', 'pages|articles|products|vouchers|categories')
    ->middleware('throttle:60,1,sitemap-group')
    ->name('seo.sitemap.group');
Route::get('/rss.xml', [SeoController::class, 'rss'])->name('seo.rss');

// Legacy brand-bearing paths: single-hop 301 to the renamed public URLs.
Route::get('/lich-su-gia-shopee', fn () => redirect()->route('seo.price.index', [], 301));
Route::get('/lich-su-gia-shopee/{slug}-{itemId}', fn (string $slug, string $itemId) => redirect()->route('seo.price.show', ['slug' => $slug, 'itemId' => $itemId], 301))
    ->where(['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'itemId' => '[0-9]{5,20}']);
Route::get('/ma-giam-gia-shopee', fn () => redirect()->route('vouchers.index', [], 301));
Route::get('/ma-giam-gia-shopee/{slug}', fn (string $slug) => redirect()->route('vouchers.category', ['slug' => $slug], 301))
    ->where('slug', '[a-z0-9-]+');
Route::get('/san-deal-shopee', fn () => redirect()->route('deals.index', request()->query(), 301));
Route::get('/check-gia-shopee', fn () => redirect()->route('seo.check-price', request()->query(), 301));
Route::get('/check-hoan-tien-shopee', fn () => redirect()->route('seo.check-cashback', request()->query(), 301));

Route::view('/gioi-thieu', 'seo.about')->name('seo.about');
Route::get('/lich-su-gia-san-pham', [PublicPriceController::class, 'index'])
    ->middleware('throttle:60,1,price-history-index')
    ->name('seo.price.index');
Route::get('/lich-su-gia-san-pham/{slug}-{itemId}', [PublicPriceController::class, 'show'])
    ->where(['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'itemId' => '[0-9]{5,20}'])
    ->middleware('throttle:60,1,price-history-show')
    ->name('seo.price.show');
Route::view('/lien-he', 'seo.contact')->name('seo.contact');
Route::get('/chinh-sach-bao-mat', [LegalCenterController::class, 'privacy'])->name('seo.privacy');
Route::get('/dieu-khoan-su-dung', [LegalCenterController::class, 'terms'])->name('seo.terms');
Route::get('/cai-dat-quyen-rieng-tu', [LegalCenterController::class, 'center'])->name('seo.privacy-center');
Route::get('/phap-ly/{kind}/{version}', [LegalCenterController::class, 'version'])->whereIn('kind', ['privacy', 'terms'])->name('legal.version');
Route::middleware('auth')->group(function (): void {
    Route::post('/phap-ly/chap-thuan', [LegalCenterController::class, 'accept'])->middleware('throttle:10,1,legal-accept')->name('legal.accept');
    Route::get('/quyen-rieng-tu/xuat/{format}', [LegalCenterController::class, 'export'])->whereIn('format', ['json', 'orders', 'wallet', 'withdrawals'])->middleware('throttle:5,1,privacy-export')->name('privacy.export');
    Route::post('/quyen-rieng-tu/yeu-cau', [LegalCenterController::class, 'submit'])->middleware('throttle:5,1,privacy-submit')->name('privacy.requests.store');
    Route::get('/quyen-rieng-tu/yeu-cau/{reference}', [LegalCenterController::class, 'show'])->whereUuid('reference')->name('privacy.requests.show');
});
Route::view('/chinh-sach-hoan-tien', 'seo.cashback-policy')->name('seo.cashback-policy');
Route::get('/huong-dan', [ArticleController::class, 'index'])->name('articles.index');
Route::get('/huong-dan/danh-muc/{slug}', [ArticleController::class, 'category'])->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')->name('articles.category');
Route::get('/huong-dan/{slug}', [ArticleController::class, 'show'])->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')->name('articles.show');

// Public Link Converter (Home) & Product History
Route::get('/', [LinkConverterController::class, 'index'])->name('converter.index');
Route::get('/check-gia', [PublicPriceController::class, 'lookup'])->name('seo.check-price');
Route::get('/check-hoan-tien', [PublicPriceController::class, 'lookup'])->name('seo.check-cashback');
Route::post('/check-gia', [PublicPriceController::class, 'lookup'])->middleware('throttle:20,1,shopping-lookup')->name('seo.check-price.submit');
Route::post('/check-hoan-tien', [PublicPriceController::class, 'lookup'])->middleware('throttle:20,1,shopping-lookup')->name('seo.check-cashback.submit');
Route::post('/convert', [LinkConverterController::class, 'convert'])
    ->middleware('throttle:60,1,converter-convert')
    ->name('converter.convert');
Route::post('/convert/preview', [LinkConverterController::class, 'preview'])
    ->middleware('throttle:120,1,converter-preview')
    ->name('converter.preview');
Route::post('/convert/compare', [LinkConverterController::class, 'compare'])
    ->middleware('throttle:15,1,converter-compare')
    ->name('converter.compare');
Route::get('/product-history/{itemId}', [ProductHistoryController::class, 'show'])
    ->where('itemId', '[0-9]{5,20}')
    ->middleware('throttle:30,1,product-history')
    ->name('product.history');

// Public Cashback Deals Discovery (AddLiveTag Offers API)
Route::get('/deals', [SeoController::class, 'legacyDeals'])->name('seo.legacy.deals');
Route::get('/san-deal', [DealsController::class, 'index'])
    ->middleware('throttle:45,1,deals-index')
    ->name('deals.index');
Route::get('/deals/go', [DealsController::class, 'go'])
    ->middleware('throttle:60,1,deals-go')
    ->name('deals.go');
Route::get('/go/{code}', [ShortLinkController::class, 'redirect'])
    ->where('code', '[A-Za-z0-9]{6,16}')
    ->middleware('throttle:120,1,shortlink-redirect')
    ->name('shortlink.redirect');

Route::get('/vouchers', [SeoController::class, 'legacyVouchers'])->name('seo.legacy.vouchers');
Route::get('/ma-giam-gia', [VoucherController::class, 'index'])->middleware('throttle:60,1,vouchers-index')->name('vouchers.index');
Route::get('/ma-giam-gia/{slug}', [VoucherController::class, 'index'])->where('slug', '[a-z0-9-]+')->middleware('throttle:60,1,vouchers-category')->name('vouchers.category');

// Public Referral Short Link, Referral Overview & VIP Membership Pricing
Route::get('/r/{code}', [ReferralController::class, 'redirect'])
    ->where('code', '[A-Za-z0-9_-]{1,32}')
    ->middleware('throttle:60,1,referral-redirect')
    ->name('referrals.redirect');
Route::get('/moi-ban', [ReferralController::class, 'index'])
    ->middleware('throttle:90,1,referrals-index')
    ->name('referrals.index');
Route::get('/vip', [VipController::class, 'index'])
    ->middleware('throttle:90,1,vip-index')
    ->name('vip.index');
Route::get('/nhiem-vu', [GrowthHubController::class, 'index'])
    ->middleware('throttle:90,1,growth-index')
    ->name('growth.index');

// Auth — Guest-only Email/Password pages
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:30,1,auth-login')
        ->name('login.store');

    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:5,1,auth-register')
        ->name('register.store');
});

// Password reset works for guests and already-authenticated customers clicking an emailed link.
Route::get('/forgot-password', [AuthController::class, 'forgotPassword'])->name('password.request');
Route::post('/forgot-password', [AuthController::class, 'sendPasswordResetLink'])
    ->middleware('throttle:5,1,auth-password-email')
    ->name('password.email');
Route::get('/reset-password/{token}', [AuthController::class, 'showResetPassword'])
    ->middleware('throttle:20,1,auth-password-reset-show')
    ->name('password.reset');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])
    ->middleware('throttle:10,1,auth-password-reset')
    ->name('password.update');

// Social & Telegram Auth (supports both guest login and authenticated account linking)
Route::get('/auth/google/redirect', [SocialAuthController::class, 'redirectToGoogle'])
    ->middleware('throttle:30,1,auth-google-start')->name('auth.google.redirect');
Route::get('/auth/google/callback', [SocialAuthController::class, 'handleGoogleCallback'])
    ->middleware('throttle:30,1,auth-google-callback')->name('auth.google.callback');

Route::get('/auth/telegram/callback', [SocialAuthController::class, 'handleTelegramCallback'])
    ->middleware('throttle:20,1,auth-telegram-callback')->name('auth.telegram.callback');
Route::post('/auth/telegram/confirm', [SocialAuthController::class, 'handleTelegramCallback'])->middleware('throttle:10,1,auth-telegram-confirm')->name('auth.telegram.confirm');
Route::post('/auth/telegram/magic/{token}', [SocialAuthController::class, 'handleTelegramMagicLogin'])->middleware('throttle:10,1,auth-magic-confirm')->name('auth.telegram.magic.confirm');
Route::get('/auth/telegram/magic/{token}', [SocialAuthController::class, 'handleTelegramMagicLogin'])
    ->middleware('throttle:20,1,auth-telegram-magic')
    ->name('auth.telegram.magic');

// Authenticated Customer Routes
Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/recent-links', [LinkConverterController::class, 'recentLinks'])
        ->name('converter.recent');

    Route::get('/orders', [OrderController::class, 'index'])
        ->middleware('throttle:60,1,orders-index')->name('orders.index');
    Route::get('/orders/detail', [OrderController::class, 'show'])->middleware('throttle:60,1,orders-show')->name('orders.show');
    Route::get('/orders/export', [OrderController::class, 'export'])->middleware('throttle:5,1,orders-export')->name('orders.export');

    Route::get('/wallet', [WalletController::class, 'index'])
        ->middleware('throttle:90,1,wallet-index')->name('wallet.index');
    Route::get('/wallet/withdraw', [WalletController::class, 'form'])->middleware('throttle:60,1,wallet-form')->name('wallet.form');
    Route::get('/wallet/withdraw/form', fn () => redirect()->route('wallet.form'))->middleware('throttle:30,1,wallet-form');
    Route::post('/wallet/withdraw/google', [WalletController::class, 'startGoogle'])->middleware('throttle:10,1,wallet-google')->name('wallet.withdraw.google');
    Route::get('/wallet/withdraw/google/{key}', [WalletController::class, 'googleStatus'])->whereUuid('key')->middleware('throttle:30,1,wallet-google-status')->name('wallet.withdraw.google.status');
    Route::post('/wallet/withdraw/preview', [WalletController::class, 'preview'])->middleware('throttle:30,1,wallet-preview')->name('wallet.preview');
    Route::post('/wallet/withdraw/otp', [WalletController::class, 'requestOtp'])->middleware('throttle:10,1,wallet-withdraw-otp')->name('wallet.withdraw.otp');
    Route::post('/wallet/withdrawal-status', [WalletController::class, 'status'])->middleware('throttle:30,1,wallet-status')->name('wallet.status');
    Route::get('/wallet/withdrawals/{id}', [WalletController::class, 'withdrawal'])->whereNumber('id')->middleware('throttle:60,1,wallet-withdrawal')->name('wallet.withdrawal');
    Route::get('/wallet/transactions/{id}', [WalletController::class, 'transaction'])->whereNumber('id')->middleware('throttle:60,1,wallet-transaction')->name('wallet.transaction');
    Route::get('/wallet/export', [WalletController::class, 'export'])->middleware('throttle:5,1,wallet-export')->name('wallet.export');
    Route::post('/wallet/withdraw', [WalletController::class, 'storeWithdrawal'])
        ->middleware('throttle:10,1,wallet-withdraw')
        ->name('wallet.withdraw');

    Route::get('/profile', [ProfileController::class, 'edit'])
        ->middleware('throttle:90,1,profile-index')->name('profile.edit');
    Route::post('/profile/reauth', [ProfileController::class, 'reauth'])->middleware('throttle:8,1,profile-reauth')->name('profile.reauth');
    Route::patch('/profile/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:6,1,profile-password')->name('profile.password.update');
    Route::get('/profile/bank', [ProfileController::class, 'bank'])->middleware('throttle:30,1,profile-bank-read')->name('profile.bank');
    Route::delete('/profile/bank', [ProfileController::class, 'deleteBank'])->middleware('throttle:6,1,profile-bank-delete')->name('profile.bank.delete');
    Route::delete('/profile/connections/{provider}', [ProfileController::class, 'unlink'])->whereIn('provider', ['google', 'telegram'])->middleware('throttle:6,1,profile-unlink')->name('profile.unlink');
    Route::put('/profile/bank', [ProfileController::class, 'updateBank'])
        ->middleware('throttle:6,1,profile-bank-write')->name('profile.bank.update');
    Route::put('/profile/account', [ProfileController::class, 'updateAccount'])
        ->middleware('throttle:15,1,profile-personal')->name('profile.account.update');
    Route::post('/profile/telegram-link', [ProfileController::class, 'generateTelegramLink'])
        ->middleware('throttle:10,1,profile-telegram-link')
        ->name('profile.telegram.link');

    // Growth, Affiliate Referrals, VIP Checkout, Missions & Promo Codes
    Route::post('/moi-ban/nhap-ma', [ReferralController::class, 'bindCode'])
        ->middleware('throttle:10,1,referrals-bind')
        ->name('referrals.bind');

    Route::post('/vip/quote', [VipController::class, 'quote'])
        ->middleware('throttle:40,1,vip-quote')
        ->name('vip.quote');
    Route::post('/vip/mua-vi', [VipController::class, 'purchaseWithWallet'])
        ->middleware('throttle:10,1,vip-purchase-wallet')
        ->name('vip.purchase-wallet');
    Route::post('/vip/tao-vietqr', [VipController::class, 'createVietQr'])
        ->middleware('throttle:10,1,vip-create-vietqr')
        ->name('vip.create-vietqr');
    Route::post('/vip/huy-vietqr/{subscription}', [VipController::class, 'cancelVietQr'])
        ->whereNumber('subscription')
        ->middleware('throttle:10,1,vip-cancel-vietqr')
        ->name('vip.cancel-vietqr');

    Route::post('/nhiem-vu/diem-danh', [GrowthHubController::class, 'checkin'])
        ->middleware('throttle:10,1,growth-checkin')
        ->name('growth.checkin');
    Route::post('/nhiem-vu/{mission}/nhan', [GrowthHubController::class, 'claimMission'])
        ->whereNumber('mission')
        ->middleware('throttle:15,1,growth-mission-claim')
        ->name('growth.mission.claim');
    Route::post('/ma-khuyen-mai/ap-dung', [GrowthHubController::class, 'redeemPromo'])
        ->middleware('throttle:10,1,promo-redeem')
        ->name('promos.redeem');
});
