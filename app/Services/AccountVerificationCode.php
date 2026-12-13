<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

class AccountVerificationCode
{
    public function __construct(
        private readonly ProfileSecurity $security,
        private readonly EmailSendLimits $limits,
        private readonly TransactionalEmail $mail,
    ) {}

    public function send(User $user, string $purpose, string $method, ?string $sessionId = null): void
    {
        if ($purpose === 'bank' && ! in_array($method, $this->security->verificationMethods($user), true)) {
            throw ValidationException::withMessages(['otp' => 'Phương thức nhận mã không khả dụng.']);
        }
        if ($method === 'email') {
            $this->limits->reserveVerification($user->id, $user->email);
        } else {
            $this->limits->reserveBankTelegram($user->id);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $key = $this->cacheKey($user, $purpose);
        $expires = now()->addMinutes(5);
        $hash = $this->hash($user, $purpose, $code, $sessionId);
        try {
            Cache::lock($key.':lock', 10)->block(2, function () use ($key, $hash, $expires, $method): void {
                Cache::put($key, ['hash' => $hash, 'method' => $method, 'attempts' => 0, 'expires' => $expires->timestamp], $expires);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['otp' => 'Đang xử lý mã xác minh. Vui lòng thử lại.']);
        }

        $subject = $purpose === 'bank' ? 'Xác minh tài khoản nhận tiền' : 'Xác minh địa chỉ email';
        $body = $subject.": {$code}\nMã có hiệu lực 5 phút và chỉ dùng một lần.";
        try {
            if ($method === 'telegram') {
                SendTelegramMessageJob::dispatch((int) $user->telegram_id, $body);
            } else {
                $this->mail->text($user->email, $subject, $body);
            }
        } catch (Throwable) {
            Cache::lock($key.':lock', 10)->get(function () use ($key, $hash): void {
                if ((Cache::get($key)['hash'] ?? null) === $hash) {
                    Cache::forget($key);
                }
            });
            throw ValidationException::withMessages(['otp' => 'Chưa gửi được mã xác minh. Vui lòng thử lại sau.']);
        }
    }

    public function consume(User $user, string $purpose, string $code, ?string $sessionId = null): void
    {
        $key = $this->cacheKey($user, $purpose);
        try {
            Cache::lock($key.':lock', 10)->block(2, function () use ($key, $user, $purpose, $code, $sessionId): void {
                $challenge = Cache::get($key);
                if (! $challenge || $challenge['expires'] <= now()->timestamp || $challenge['attempts'] >= 5) {
                    throw ValidationException::withMessages(['otp' => 'Mã đã hết hiệu lực. Vui lòng yêu cầu mã mới.']);
                }
                if ($purpose === 'bank' && ! AppSetting::current()->verificationMethodEnabled($challenge['method'] ?? '')) {
                    throw ValidationException::withMessages(['otp' => 'Phương thức đã tắt. Hãy chọn phương thức khác đang khả dụng.']);
                }
                if (! hash_equals($challenge['hash'], $this->hash($user, $purpose, $code, $sessionId))) {
                    $challenge['attempts']++;
                    Cache::put($key, $challenge, now()->setTimestamp($challenge['expires']));
                    throw ValidationException::withMessages(['otp' => 'Mã xác minh không đúng.']);
                }

                Cache::forget($key);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['otp' => 'Đang xử lý mã xác minh. Vui lòng thử lại.']);
        }
    }

    private function cacheKey(User $user, string $purpose): string
    {
        return 'account-verification:'.$purpose.':'.$user->id;
    }

    private function hash(User $user, string $purpose, string $code, ?string $sessionId): string
    {
        return hash_hmac('sha256', implode('|', [$purpose, $this->security->fingerprint($user), $sessionId, $code]), (string) config('app.key'));
    }
}
