<?php

use App\Models\AppSetting;
use App\Services\InternalAnalyticsService;
use App\Services\MemberNotificationOutbox;
use App\Services\SeoProductCandidates;
use App\Services\ShoppingPriceAlerts;
use App\Services\TelegramRuntime;
use App\Services\TelegramShoppingBulk;
use App\Services\TelegramUpdateInbox;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('vouchers:sync')->everyTenMinutes()->withoutOverlapping(30);
Schedule::command('seo:indexnow')->hourly()->environments(['production'])->withoutOverlapping(15);
Schedule::command('seo:send-conversions')->everyFiveMinutes()->environments(['production'])->withoutOverlapping(10);
Schedule::command('seo:audit-health')->dailyAt('05:20')->timezone('Asia/Ho_Chi_Minh')->environments(['production'])->withoutOverlapping(15)->runInBackground();
Schedule::command('seo:weekly-report --send')->weeklyOn(1, '08:00')->timezone('Asia/Ho_Chi_Minh')->environments(['production'])->withoutOverlapping(15)->when(fn (): bool => AppSetting::current()->isSeoWeeklyReportEnabled());
Schedule::command('seo:sync-google-reports')->dailyAt('04:10')->timezone('Asia/Ho_Chi_Minh')->environments(['production'])->withoutOverlapping(30)->when(fn (): bool => AppSetting::current()->isSeoGoogleReportingEnabled());
try {
    $seoSyncHours = AppSetting::current()->effectiveSeoProductSyncIntervalHours();
} catch (Throwable) {
    $seoSyncHours = (int) config('seo.product_sync_interval_hours', 6);
}
$seoSyncHours = in_array($seoSyncHours, [1, 2, 3, 4, 6, 8, 12, 24], true) ? $seoSyncHours : 6;
Schedule::command('seo:refresh-products')->cron('0 */'.$seoSyncHours.' * * *')->withoutOverlapping(30)->when(fn (): bool => AppSetting::current()->isSeoProductSyncEnabled());

Schedule::call(fn () => app(SeoProductCandidates::class)->prune())->name('seo-candidate-prune')->dailyAt('03:30')->withoutOverlapping(15);

Schedule::call(fn () => app(InternalAnalyticsService::class)->rollup())->name('internal-analytics-rollup')->dailyAt('03:15')->withoutOverlapping(30);

Schedule::call(fn () => app(TelegramShoppingBulk::class)->prune())->name('telegram-shopping-prune')->hourly()->withoutOverlapping(10);
Schedule::call(fn () => app(ShoppingPriceAlerts::class)->check())->name('shopping-price-alerts')->everyTenMinutes()->withoutOverlapping(10)->when(fn (): bool => TelegramRuntime::enabled('price_alerts_enabled'));

Schedule::call(fn () => app(MemberNotificationOutbox::class)->drain())->name('member-notification-outbox')->everyMinute()->withoutOverlapping(2);
Schedule::call(fn () => app(MemberNotificationOutbox::class)->pruneOld())->name('member-notification-prune')->dailyAt('03:40')->timezone('Asia/Ho_Chi_Minh')->withoutOverlapping(15);

Schedule::call(fn () => app(TelegramUpdateInbox::class)->recover())->name('telegram-inbox-recovery')->everyFiveMinutes()->withoutOverlapping(5);

Schedule::command('cache:prune-expired')->hourly()->withoutOverlapping(10);
Schedule::command('session:garbage-collect')->hourly()->withoutOverlapping(10);
