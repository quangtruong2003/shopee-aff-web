<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class TelegramOtpRateLimit
{
    private const WINDOW_SECONDS = 3600;

    private const HOURLY_LIMIT = 3;

    private const COOLDOWN_SECONDS = 60;

    public function reserve(string $action, int|string $userId): void
    {
        $settings = AppSetting::current();
        $cooldownSeconds = $settings->effectiveWithdrawalOtpResendCooldownSeconds();
        $hourlyLimit = $settings->effectiveWithdrawalOtpHourlyLimit();

        try {
            // Preserve active cooldowns established by the previous limiter during rollout.
            $key = 'security-mail:'.$action.':'.$userId;
            Cache::lock($key.':lock', 10)->block(2, function () use ($key, $cooldownSeconds, $hourlyLimit): void {
                $now = now('UTC')->timestamp;
                $recent = array_values(array_filter(
                    Cache::get($key, []),
                    fn (int $time): bool => $time > $now - self::WINDOW_SECONDS,
                ));
                if ($recent !== [] && end($recent) > $now - $cooldownSeconds) {
                    throw ValidationException::withMessages(['otp' => "Vui lòng chờ ít nhất {$cooldownSeconds} giây giữa hai lần gửi mã."]);
                }
                if (count($recent) >= $hourlyLimit) {
                    throw ValidationException::withMessages(['otp' => 'Bạn đã gửi quá nhiều mã trong một giờ. Vui lòng thử lại sau.']);
                }

                Cache::put($key, [...$recent, $now], self::WINDOW_SECONDS);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['otp' => 'Hệ thống đang bận gửi mã xác thực. Vui lòng thử lại sau.']);
        }
    }
}
