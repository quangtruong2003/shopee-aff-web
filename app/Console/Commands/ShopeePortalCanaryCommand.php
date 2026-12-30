<?php

namespace App\Console\Commands;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\AdminNotificationService;
use App\Services\ShopeePortalShortlinkClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ShopeePortalCanaryCommand extends Command
{
    public const SIGNATURE = 'shopee:portal-canary';

    public const ALERT_STATE_CACHE_KEY = 'shopee.portal_canary.alert_sent.v1';

    protected $signature = self::SIGNATURE;

    protected $description = 'Tạo 1 shortlink diagnostic định kỳ kiểm tra Portal Cookie Shopee và cảnh báo Admin/Telegram nếu cần đăng nhập lại';

    public function handle(ShopeePortalShortlinkClient $portalClient): int
    {
        if (! (bool) config('shopee.portal_canary.enabled', true)) {
            $this->info('Canary Portal Cookie đang tắt trong cấu hình.');

            return self::SUCCESS;
        }

        if (! AppSetting::current(fresh: true)->hasShopeePortalCookie()) {
            $this->info('Chưa cấu hình Cookie Shopee Portal, bỏ qua canary.');

            return self::SUCCESS;
        }

        $result = $portalClient->refreshSession(runDiagnostic: true, syncLg: false);

        if ($result['ok']) {
            Cache::forget(self::ALERT_STATE_CACHE_KEY);
            $link = $result['diagnostic_link'] ?? null;
            $this->info('Canary Portal Cookie thành công'.($link ? " ({$link})" : '').'.');

            return self::SUCCESS;
        }

        $errorCode = (string) ($result['error_code'] ?? 'canary_failed');
        $message = (string) ($result['message'] ?? 'Phiên Cookie Shopee không vượt qua kiểm thử định kỳ.');

        AppSetting::current(fresh: true)->updateShopeePortalCookieMeta([
            'status' => 'needs_login',
            'last_error_code' => $errorCode,
            'last_error_message' => $message,
            'last_checked_at' => now()->toIso8601String(),
        ]);

        Log::warning('Shopee portal canary failed', [
            'status' => $result['status'] ?? 'error',
            'error_code' => $errorCode,
        ]);

        if (Cache::add(self::ALERT_STATE_CACHE_KEY, now()->toIso8601String(), now()->addDays(7))) {
            $this->notifyFailure($errorCode, $message);
        }

        $this->warn("Canary Portal Cookie thất bại ({$errorCode}): {$message}");

        return self::SUCCESS;
    }

    private function notifyFailure(string $errorCode, string $message): void
    {
        $adminUrl = url('/admin/shopee-browser-worker');
        $title = 'Portal Cookie Shopee cần đăng nhập lại';
        $body = "Canary định kỳ thất bại ({$errorCode}). {$message} Vui lòng vào trang quản trị để quét QR hoặc làm mới phiên trước khi khách gặp lỗi.";

        app(AdminNotificationService::class)->send($title, $body, 'danger', url: $adminUrl);

        if (AppSetting::current(fresh: true)->effectiveTelegramBotToken() === '') {
            return;
        }

        $html = '<b>'.e($title).'</b>'."\n"
            .'Mã lỗi: <code>'.e($errorCode).'</code>'."\n"
            .e($message)."\n"
            .'Đăng nhập lại: '.e($adminUrl);

        User::query()->where('is_admin', true)->whereNotNull('telegram_id')
            ->select(['id', 'telegram_id'])->chunkById(100, function ($admins) use ($html): void {
                foreach ($admins as $admin) {
                    SendTelegramMessageJob::dispatch($admin->telegram_id, $html);
                }
            });
    }
}
