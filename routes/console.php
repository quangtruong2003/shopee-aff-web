<?php

use App\Models\AppSetting;
use App\Services\InternalAnalyticsService;
use App\Services\SeoProductCandidates;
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

Schedule::command('referrals:release-matured')->hourly()->withoutOverlapping();
Schedule::command('vip:expire-stale')->hourly()->withoutOverlapping();

try {
    $orderSyncCron = AppSetting::current()->shopeeOrderSyncCronExpression();
} catch (Throwable) {
    $orderSyncCron = '0 */6 * * *';
}
Schedule::command('addlivetag:sync-conversions --scheduled')
    ->cron($orderSyncCron)
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(30)
    ->when(fn (): bool => AppSetting::current()->shouldRunScheduledOrderSync());

Schedule::command('addlivetag:sync-conversions --scheduled --deep')
    ->dailyAt('03:45')
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(45)
    ->when(fn (): bool => AppSetting::current()->shouldRunScheduledOrderSync()
        && AppSetting::current()->effectiveShopeeOrderSyncReconcileDays() > AppSetting::current()->effectiveShopeeOrderSyncLookbackDays());

Schedule::command('addlivetag:sync-conversions --scheduled --all')
    ->everyFiveMinutes()
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(30)
    ->when(fn (): bool => AppSetting::current()->shouldRunScheduledOrderSync()
        && ! AppSetting::current()->hasCompletedInitialOrderSync());
