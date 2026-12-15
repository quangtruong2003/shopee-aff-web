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
        private readonly TelegramOtpRateLimit $otpRateLimit,
    ) {}

    public function send(User $user, string $purpose, string $method, ?string $sessionId = null): void
    {
        if ($purpose !== 'bank' || ! in_array($method, ['telegram', 'email'], true)) {
            throw ValidationException::withMessages(['otp' => 'Phương thức nhận mã không khả dụng.']);
        }
        if ($method === 'telegram' && ! in_array('telegram', $this->security->verificationMethods($user), true)) {
            throw ValidationException::withMessages(['otp' => 'Phương thức nhận mã không khả dụng.']);
        }
        if ($method === 'email' && ! ($user->email && $user->email_verified_at && SecurityEmailDelivery::transportAvailable())) {
            throw ValidationException::withMessages(['otp' => 'Email đã xác minh hoặc hệ thống gửi email chưa sẵn sàng.']);
        }
        $this->otpRateLimit->reserve('bank-'.$method, $user->id);

        $code = app(OtpCodeGenerator::class)->generate();
        $key = $this->cacheKey($user, $purpose);
        $expires = now()->addMinutes(5);
        $hash = $this->hash($user, $purpose, $method, $code, $sessionId);
        try {
            Cache::lock($key.':lock', 10)->block(2, function () use ($key, $hash, $expires, $method): void {
                Cache::put($key, ['hash' => $hash, 'method' => $method, 'attempts' => 0, 'expires' => $expires->timestamp], $expires);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['otp' => 'Đang xử lý mã xác minh. Vui lòng thử lại.']);
        }

        $subject = 'Xác minh tài khoản nhận tiền';
        $body = $subject.": {$code}\nMã có hiệu lực 5 phút và chỉ dùng một lần.";
        try {
            if ($method === 'email') {
                app(SecurityEmailDelivery::class)->send((string) $user->email, 'xác minh tài khoản nhận tiền', $code, 'Yêu cầu xác minh để quản lý tài khoản ngân hàng.');
            } else {
                SendTelegramMessageJob::dispatch((int) $user->telegram_id, $body);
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
                $method = (string) ($challenge['method'] ?? '');
                $validMethod = $purpose === 'bank' && match ($method) {
                    'telegram' => AppSetting::current()->verificationMethodEnabled('telegram') && (bool) $user->telegram_id,
                    'email' => (bool) ($user->email && $user->email_verified_at && SecurityEmailDelivery::transportAvailable()),
                    default => false,
                };
                if (! $validMethod) {
                    Cache::forget($key);
                    throw ValidationException::withMessages(['otp' => 'Phương thức đã tắt. Hãy chọn phương thức khác đang khả dụng.']);
                }
                if (! hash_equals($challenge['hash'], $this->hash($user, $purpose, $method, $code, $sessionId))) {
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

    private function hash(User $user, string $purpose, string $method, string $code, ?string $sessionId): string
    {
        return hash_hmac('sha256', implode('|', [
            $purpose,
            $method,
            $this->security->fingerprint($user),
            $user->email_verified_at?->toIso8601String() ?? '',
            $sessionId ?? '',
            $code,
        ]), (string) config('app.key'));
    }
}
