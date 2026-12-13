<?php

namespace App\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class EmailSendLimits
{
    private const COOLDOWN_SECONDS = 60;

    private const WINDOW_SECONDS = 3600;

    private const HOURLY_LIMIT = 3;

    public function reserveVerification(int $userId, string $email): void
    {
        $this->reserve(['verification:user:'.$userId, 'verification:'.$this->recipientKey($email)], 'email');
    }

    public function reservePasswordReset(string $email): void
    {
        $this->reserve(['password-reset:'.$this->recipientKey($email)], 'email');
    }

    public function reserveWithdrawalOtp(int $userId): void
    {
        $this->reserve(['withdrawal-otp:'.$userId], 'otp', countDaily: false);
    }

    public function reserveBankTelegram(int $userId): void
    {
        $this->reserve(['bank-telegram:'.$userId], 'otp', countDaily: false);
    }

    private function recipientKey(string $email): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($email)), (string) config('app.key'));
    }

    /** @param  list<string>  $keys */
    private function reserve(array $keys, string $field, bool $countDaily = true): void
    {
        try {
            Cache::lock('security-mail:reserve', 10)->block(2, function () use ($keys, $field, $countDaily): void {
                $now = now('UTC')->toImmutable();
                $dayKey = 'security-mail:daily:'.$now->format('Y-m-d');
                $sentToday = (int) Cache::get($dayKey, 0);
                if ($countDaily && $sentToday >= (int) config('mail.security_daily_limit')) {
                    throw ValidationException::withMessages([$field => 'Hệ thống đã đạt giới hạn gửi email hôm nay. Vui lòng thử lại sau.']);
                }

                $recent = [];
                foreach ($keys as $target) {
                    $key = 'security-mail:'.$target;
                    $recent[$key] = array_values(array_filter(
                        Cache::get($key, []),
                        fn (int $time): bool => $time > $now->timestamp - self::WINDOW_SECONDS,
                    ));
                    if ($recent[$key] !== [] && end($recent[$key]) > $now->timestamp - self::COOLDOWN_SECONDS) {
                        throw ValidationException::withMessages([$field => 'Vui lòng chờ ít nhất 60 giây giữa hai lần gửi mã hoặc email.']);
                    }
                    if (count($recent[$key]) >= self::HOURLY_LIMIT) {
                        throw ValidationException::withMessages([$field => 'Bạn đã gửi quá nhiều yêu cầu trong một giờ. Vui lòng thử lại sau.']);
                    }
                }

                foreach ($recent as $key => $timestamps) {
                    Cache::put($key, [...$timestamps, $now->timestamp], self::WINDOW_SECONDS);
                }
                if ($countDaily) {
                    Cache::put($dayKey, $sentToday + 1, $now->addDay()->startOfDay());
                }
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([$field => 'Hệ thống đang bận gửi email. Vui lòng thử lại sau.']);
        }
    }
}
