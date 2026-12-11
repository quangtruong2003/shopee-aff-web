<?php

use App\Http\Controllers\ArticleController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\DealsController;
use App\Http\Controllers\LinkConverterController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductHistoryController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicPriceController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\SeoConversionController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\WalletController;
use Illuminate\Support\Facades\Route;

Route::post('/analytics/consent', [SeoConversionController::class, 'consent'])->middleware('throttle:30,1')->name('analytics.consent');
Route::post('/analytics/click', [SeoConversionController::class, 'click'])->middleware('throttle:60,1')->name('analytics.click');

Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('seo.sitemap');
Route::get('/indexnow-key.txt', [SeoController::class, 'indexNowKey'])->name('seo.indexnow.key');
Route::get('/sitemap-{group}.xml', [SeoController::class, 'sitemapGroup'])->where('group', 'pages|articles|products|vouchers|categories')->name('seo.sitemap.group');
Route::get('/rss.xml', [SeoController::class, 'rss'])->name('seo.rss');
Route::view('/gioi-thieu', 'seo.about')->name('seo.about');
Route::get('/lich-su-gia-shopee', [PublicPriceController::class, 'index'])->name('seo.price.index');
Route::get('/lich-su-gia-shopee/{slug}-{itemId}', [PublicPriceController::class, 'show'])->where(['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'itemId' => '[0-9]{5,20}'])->name('seo.price.show');
Route::view('/lien-he', 'seo.contact')->name('seo.contact');
Route::view('/chinh-sach-bao-mat', 'seo.privacy')->name('seo.privacy');
Route::view('/dieu-khoan-su-dung', 'seo.terms')->name('seo.terms');
Route::view('/chinh-sach-hoan-tien', 'seo.cashback-policy')->name('seo.cashback-policy');
Route::get('/huong-dan', [ArticleController::class, 'index'])->name('articles.index');
Route::get('/huong-dan/danh-muc/{slug}', [ArticleController::class, 'category'])->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')->name('articles.category');
Route::get('/huong-dan/{slug}', [ArticleController::class, 'show'])->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')->name('articles.show');

// Public Link Converter (Home) & Product History
Route::get('/', [LinkConverterController::class, 'index'])->name('converter.index');
Route::post('/convert', [LinkConverterController::class, 'convert'])
    ->middleware('throttle:60,1')
    ->name('converter.convert');
Route::get('/product-history/{itemId}', [ProductHistoryController::class, 'show'])
    ->where('itemId', '[0-9]{5,20}')
    ->middleware('throttle:30,1')
    ->name('product.history');

// Public Cashback Deals Discovery (AddLiveTag Offers API)
Route::get('/deals', [SeoController::class, 'legacyDeals'])->name('seo.legacy.deals');
Route::get('/san-deal-shopee', [DealsController::class, 'index'])
    ->middleware('throttle:45,1')
    ->name('deals.index');
Route::get('/deals/go', [DealsController::class, 'go'])
    ->middleware('throttle:60,1')
    ->name('deals.go');

Route::get('/vouchers', [SeoController::class, 'legacyVouchers'])->name('seo.legacy.vouchers');
Route::get('/ma-giam-gia-shopee', [VoucherController::class, 'index'])->middleware('throttle:60,1')->name('vouchers.index');
Route::get('/ma-giam-gia-shopee/{slug}', [VoucherController::class, 'index'])->where('slug', '[a-z0-9-]+')->middleware('throttle:60,1')->name('vouchers.category');

// Auth — Guest-only Email/Password pages
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:15,1')
        ->name('login.store');

    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:15,1')
        ->name('register.store');
});

// Social & Telegram Auth (supports both guest login and authenticated account linking)
Route::get('/auth/google/redirect', [SocialAuthController::class, 'redirectToGoogle'])
    ->name('auth.google.redirect');
Route::get('/auth/google/callback', [SocialAuthController::class, 'handleGoogleCallback'])
    ->name('auth.google.callback');

Route::get('/auth/telegram/callback', [SocialAuthController::class, 'handleTelegramCallback'])
    ->name('auth.telegram.callback');
Route::get('/auth/telegram/magic/{token}', [SocialAuthController::class, 'handleTelegramMagicLogin'])
    ->middleware('throttle:20,1')
    ->name('auth.telegram.magic');

// Authenticated Customer Routes
Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/recent-links', [LinkConverterController::class, 'recentLinks'])
        ->name('converter.recent');

    Route::get('/orders', [OrderController::class, 'index'])
        ->name('orders.index');

    Route::get('/wallet', [WalletController::class, 'index'])
        ->name('wallet.index');
    Route::post('/wallet/withdraw', [WalletController::class, 'storeWithdrawal'])
        ->middleware('throttle:10,1')
        ->name('wallet.withdraw');

    Route::get('/profile', [ProfileController::class, 'edit'])
        ->name('profile.edit');
    Route::put('/profile/bank', [ProfileController::class, 'updateBank'])
        ->name('profile.bank.update');
    Route::put('/profile/account', [ProfileController::class, 'updateAccount'])
        ->name('profile.account.update');
    Route::post('/profile/telegram-link', [ProfileController::class, 'generateTelegramLink'])
        ->middleware('throttle:10,1')
        ->name('profile.telegram.link');
});
