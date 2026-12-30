<?php

use App\Console\Commands\PruneShopeeImportFilesCommand;
use App\Console\Commands\ShopeePortalCanaryCommand;
use App\Models\AppSetting;
use App\Services\AdminNotificationService;
use App\Services\InternalAnalyticsService;
use App\Services\SeoProductCandidates;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$notifyCronFailure = static function (string $key, string $title, string $detail): Closure {
    return function () use ($key, $title, $detail): void {
        app(AdminNotificationService::class)->send($title, $detail, 'warning', deduplicationKey: $key);
    };
};

Schedule::command('vouchers:sync')->everyTenMinutes()->withoutOverlapping(30)
    ->onFailure($notifyCronFailure('scheduled-failed:vouchers:sync', 'Đồng bộ voucher chưa thành công', 'Tác vụ định kỳ vouchers:sync trả về lỗi. Kiểm tra cấu hình và nhật ký đồng bộ.'));
Schedule::command('seo:indexnow')->hourly()->environments(['production'])->withoutOverlapping(15)
    ->onFailure($notifyCronFailure('scheduled-failed:seo:indexnow', 'Gửi IndexNow thất bại', 'Tác vụ định kỳ seo:indexnow không hoàn tất. Kiểm tra kết nối IndexNow.'));
Schedule::command('seo:send-conversions')->everyFiveMinutes()->environments(['production'])->withoutOverlapping(10)
    ->onFailure($notifyCronFailure('scheduled-failed:seo:send-conversions', 'Gửi sự kiện GA4 thất bại', 'Tác vụ định kỳ seo:send-conversions không hoàn tất. Kiểm tra cấu hình GA4 Measurement Protocol.'));
Schedule::command('seo:audit-health')->dailyAt('05:20')->timezone('Asia/Ho_Chi_Minh')->environments(['production'])->withoutOverlapping(15)->runInBackground()
    ->onFailure($notifyCronFailure('scheduled-failed:seo:audit-health', 'Kiểm toán SEO có phát hiện cần xử lý', 'Tác vụ seo:audit-health ghi nhận URL có vấn đề hoặc không chạy được. Xem chi tiết trong SEO Center.'));
Schedule::command('seo:weekly-report --send')->weeklyOn(1, '08:00')->timezone('Asia/Ho_Chi_Minh')->environments(['production'])->withoutOverlapping(15)->when(fn (): bool => AppSetting::current()->isSeoWeeklyReportEnabled())
    ->onFailure($notifyCronFailure('scheduled-failed:seo:weekly-report', 'Báo cáo SEO tuần thất bại', 'Tác vụ seo:weekly-report không hoàn tất.'));
Schedule::command('seo:sync-google-reports')->dailyAt('04:10')->timezone('Asia/Ho_Chi_Minh')->environments(['production'])->withoutOverlapping(30)->when(fn (): bool => AppSetting::current()->isSeoGoogleReportingEnabled())
    ->onFailure($notifyCronFailure('scheduled-failed:seo:sync-google-reports', 'Đồng bộ báo cáo Google thất bại', 'Tác vụ seo:sync-google-reports không hoàn tất. Kiểm tra quyền đọc Search Console/GA4.'));
try {
    $seoSyncHours = AppSetting::current()->effectiveSeoProductSyncIntervalHours();
} catch (Throwable) {
    $seoSyncHours = (int) config('seo.product_sync_interval_hours', 6);
}
$seoSyncHours = in_array($seoSyncHours, [1, 2, 3, 4, 6, 8, 12, 24], true) ? $seoSyncHours : 6;
Schedule::command('seo:refresh-products')->cron('0 */'.$seoSyncHours.' * * *')->withoutOverlapping(30)->when(fn (): bool => AppSetting::current()->isSeoProductSyncEnabled())
    ->onFailure($notifyCronFailure('scheduled-failed:seo:refresh-products', 'Làm mới sản phẩm SEO thất bại', 'Tác vụ seo:refresh-products không hoàn tất. Kiểm tra nguồn dữ liệu ưu đãi.'));

Schedule::call(fn () => app(SeoProductCandidates::class)->prune())->name('seo-candidate-prune')->dailyAt('03:30')->withoutOverlapping(15)
    ->onFailure($notifyCronFailure('scheduled-failed:seo-candidate-prune', 'Dọn hàng đợi sản phẩm SEO thất bại', 'Tác vụ seo-candidate-prune gặp lỗi.'));

Schedule::call(fn () => app(InternalAnalyticsService::class)->rollup())->name('internal-analytics-rollup')->dailyAt('03:15')->withoutOverlapping(30)
    ->onFailure($notifyCronFailure('scheduled-failed:internal-analytics-rollup', 'Tổng hợp phân tích nội bộ thất bại', 'Tác vụ internal-analytics-rollup gặp lỗi.'));

Schedule::command(PruneShopeeImportFilesCommand::SIGNATURE)->hourly()->withoutOverlapping(15)
    ->onFailure($notifyCronFailure('scheduled-failed:shopee:prune-imports', 'Dọn tệp báo cáo Shopee tạm thất bại', 'Tác vụ shopee:prune-imports gặp lỗi.'));

Schedule::command(ShopeePortalCanaryCommand::SIGNATURE)
    ->everyThirtyMinutes()
    ->timezone('Asia/Ho_Chi_Minh')
    ->environments(['production'])
    ->withoutOverlapping(10)
    ->when(fn (): bool => (bool) config('shopee.portal_canary.enabled', true))
    ->onFailure($notifyCronFailure('scheduled-failed:shopee:portal-canary', 'Canary Portal Cookie Shopee gặp lỗi', 'Tác vụ shopee:portal-canary không hoàn tất. Kiểm tra nhật ký hệ thống.'));

Schedule::command('referrals:release-matured')->hourly()->withoutOverlapping()
    ->onFailure($notifyCronFailure('scheduled-failed:referrals:release-matured', 'Mở khóa hoa hồng giới thiệu thất bại', 'Tác vụ referrals:release-matured không hoàn tất. Kiểm tra nhật ký hệ thống.'));
Schedule::command('vip:expire-stale')->hourly()->withoutOverlapping()
    ->onFailure($notifyCronFailure('scheduled-failed:vip:expire-stale', 'Hết hạn gói VIP thất bại', 'Tác vụ vip:expire-stale không hoàn tất. Kiểm tra nhật ký hệ thống.'));
Schedule::command('boost:expire-tickets')->hourly()->withoutOverlapping()
    ->onFailure($notifyCronFailure('scheduled-failed:boost:expire-tickets', 'Hết hạn vé boost thất bại', 'Tác vụ boost:expire-tickets không hoàn tất. Kiểm tra nhật ký hệ thống.'));

try {
    $orderSyncCron = AppSetting::current()->shopeeOrderSyncCronExpression();
} catch (Throwable) {
    $orderSyncCron = '0 */6 * * *';
}
Schedule::command('addlivetag:sync-conversions --scheduled')
    ->cron($orderSyncCron)
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(30)
    ->when(fn (): bool => AppSetting::current()->shouldRunScheduledOrderSync()
        && AppSetting::current()->hasCompletedInitialOrderSync())
    ->onFailure($notifyCronFailure('scheduled-failed:addlivetag:sync-conversions', 'Đồng bộ đơn hàng Shopee theo lịch thất bại', 'Tác vụ addlivetag:sync-conversions --scheduled không hoàn tất. Kiểm tra nhật ký hệ thống.'));

Schedule::command('addlivetag:sync-conversions --scheduled --deep')
    ->dailyAt('03:45')
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(45)
    ->when(fn (): bool => AppSetting::current()->shouldRunScheduledOrderSync()
        && AppSetting::current()->hasCompletedInitialOrderSync()
        && AppSetting::current()->effectiveShopeeOrderSyncReconcileDays() > AppSetting::current()->effectiveShopeeOrderSyncLookbackDays())
    ->onFailure($notifyCronFailure('scheduled-failed:addlivetag:sync-conversions', 'Đối soát sâu đơn hàng Shopee thất bại', 'Tác vụ addlivetag:sync-conversions --scheduled --deep không hoàn tất.'));

Schedule::command('addlivetag:sync-conversions --scheduled --all')
    ->everyFiveMinutes()
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(30)
    ->when(fn (): bool => AppSetting::current()->shouldRunScheduledOrderSync()
        && ! AppSetting::current()->hasCompletedInitialOrderSync())
    ->onFailure($notifyCronFailure('scheduled-failed:addlivetag:sync-conversions', 'Đồng bộ lịch sử đơn hàng Shopee thất bại', 'Tác vụ addlivetag:sync-conversions --scheduled --all không hoàn tất.'));

Schedule::command('orders:reconcile-historical')
    ->everyThirtyMinutes()
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(25)
    ->when(fn (): bool => AppSetting::current()->shouldRunScheduledOrderSync())
    ->onFailure($notifyCronFailure('scheduled-failed:orders:reconcile-historical', 'Đối soát lịch sử đơn hàng Shopee thất bại', 'Tác vụ orders:reconcile-historical không hoàn tất. Kiểm tra nhật ký và trạng thái đối soát.'));
