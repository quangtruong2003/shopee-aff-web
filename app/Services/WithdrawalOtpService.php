<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\WithdrawalOtpChallenge;
use App\Support\VietnamBanks;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class WithdrawalOtpService
{
    public const MAX_ATTEMPTS = 5;

    public const TTL_MINUTES = 5;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public function __construct(
        private readonly ProfileSecurity $profileSecurity,
        private readonly TelegramOtpRateLimit $otpRateLimit,
    ) {}

    /**
     * @param  array{user:int,key:string,expires:int,amount:int,fee:int,minimum:int,balance:int,bank:string,number:string,name:string,save:bool}  $confirmation
     * @return array{channel:string,masked_destination:string,expires_at:int,expires_in:int,server_time:int,resend_after:int}
     */
    public function issue(Request $request, User $user, array $confirmation, string $channel): array
    {
        if ($channel !== 'telegram' || ! in_array('telegram', $this->availableMethods($user), true)) {
            throw ValidationException::withMessages(['otp' => 'Phương thức nhận mã không khả dụng.']);
        }

        $this->otpRateLimit->reserve('withdrawal-otp', $user->id);

        // The browser fixture can use a fixed code only in the testing environment.
        $fixed = app()->environment('testing') ? (string) env('WITHDRAWAL_OTP_FIXED_CODE', '') : '';
        $otp = preg_match('/^\d{6}$/', $fixed)
            ? $fixed
            : str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $sessionHash = hash('sha256', $request->session()->getId());
        $fingerprint = $this->profileSecurity->fingerprint($user->fresh());
        $payoutHash = $this->payoutHash($confirmation['bank'], $confirmation['number'], $confirmation['name'], $user->bank_changed_at?->timestamp);
        $destinationHash = hash_hmac('sha256', 'telegram:'.$user->telegram_id, $this->key());

        $settings = AppSetting::current();
        $resendCooldown = $settings->effectiveWithdrawalOtpResendCooldownSeconds();
        $ttlMinutes = $settings->effectiveWithdrawalOtpTtlMinutes();

        $challenge = DB::transaction(function () use ($user, $confirmation, $otp, $sessionHash, $fingerprint, $payoutHash, $destinationHash, $channel, $resendCooldown, $ttlMinutes): WithdrawalOtpChallenge {
            $existing = WithdrawalOtpChallenge::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $confirmation['key'])
                ->lockForUpdate()
                ->first();

            if ($existing?->consumed_at !== null) {
                throw ValidationException::withMessages(['otp' => 'Mã của lệnh này đã được sử dụng.']);
            }
            if ($existing !== null && $existing->updated_at->diffInSeconds(now(), false) < $resendCooldown) {
                throw ValidationException::withMessages(['otp' => "Vui lòng chờ {$resendCooldown} giây trước khi gửi lại mã."]);
            }

            $expiresAt = now()->setTimestamp(min($confirmation['expires'], now()->addMinutes($ttlMinutes)->timestamp));

            $payload = [
                'user_id' => (int) $user->id,
                'channel' => $channel,
                'session_hash' => $sessionHash,
                'identity_fingerprint' => $fingerprint,
                'idempotency_key' => $confirmation['key'],
                'amount_vnd' => (int) $confirmation['amount'],
                'fee_vnd' => (int) $confirmation['fee'],
                'net_amount_vnd' => (int) $confirmation['amount'] - (int) $confirmation['fee'],
                'bank_code' => $confirmation['bank'],
                'payout_hash' => $payoutHash,
                'email_hash' => $destinationHash,
                'email_verified_at' => null,
                'otp_hash' => $this->otpHash($otp, $confirmation, $fingerprint, $payoutHash, $destinationHash),
                'attempts' => 0,
                'consumed_at' => null,
                'expires_at' => $expiresAt,
            ];

            if ($existing !== null) {
                $existing->fill($payload)->save();

                return $existing->fresh();
            }

            return WithdrawalOtpChallenge::create($payload);
        });

        $net = (int) $confirmation['amount'] - (int) $confirmation['fee'];
        $label = VietnamBanks::labelFor($confirmation['bank']);
        $masked = $this->maskAccount($confirmation['number']);
        $msg = '🔐 <b>Mã xác thực rút tiền</b>'."\n"
            .'Mã OTP của bạn: <b>'.$otp.'</b>'."\n"
            .'Số tiền rút: '.number_format((int) $confirmation['amount'], 0, ',', '.').'đ (phí '.number_format((int) $confirmation['fee'], 0, ',', '.').'đ, thực nhận '.number_format($net, 0, ',', '.').'đ)'."\n"
            .'Ngân hàng: '.htmlspecialchars($label, ENT_QUOTES, 'UTF-8').' '.$masked."\n"
            .'Mã dùng một lần trong thời hạn xác nhận lệnh. Không chia sẻ mã này cho bất kỳ ai.';
        try {
            // ponytail: job silently no-ops on missing token/chat; pre-checked above, queue retries cover transient API failures.
            SendTelegramMessageJob::dispatch((int) $user->telegram_id, $msg);
        } catch (\Throwable $e) {
            Log::warning('Withdrawal OTP telegram dispatch failed.', ['exception_class' => $e::class]);
            $challenge->delete();
            throw ValidationException::withMessages(['otp' => 'Không gửi được mã xác thực qua Telegram. Vui lòng thử lại sau.']);
        }
        $maskedDestination = $user->telegram_username ? '@•••'.mb_substr($user->telegram_username, -2) : 'Telegram ••••'.substr((string) $user->telegram_id, -4);

        $serverTime = now()->timestamp;

        return [
            'channel' => $channel,
            'masked_destination' => $maskedDestination,
            'expires_at' => $challenge->expires_at->timestamp,
            'expires_in' => max(0, $challenge->expires_at->timestamp - $serverTime),
            'server_time' => $serverTime,
            'resend_after' => $resendCooldown,
        ];
    }

    /**
     * Verify + consume atomically. Call inside the withdrawal DB transaction (row locked by caller convention here).
     *
     * @param  array{key:string,amount:int,fee:int,bank:string,number:string,name:string}  $confirmation
     */
    public function verifyAndConsume(Request $request, User $user, array $confirmation, string $otp, string $channel): void
    {
        if ($channel !== 'telegram' || ! in_array('telegram', $this->availableMethods($user), true)) {
            throw new DomainException('Phương thức xác thực không còn khả dụng.');
        }
        if (! preg_match('/^\d{6}$/', $otp)) {
            throw new DomainException('Mã xác thực không hợp lệ.');
        }

        $fresh = $user->fresh();
        $fingerprint = $this->profileSecurity->fingerprint($fresh);
        $payoutHash = $this->payoutHash($confirmation['bank'], $confirmation['number'], $confirmation['name'], $fresh->bank_changed_at?->timestamp);

        $sessionHash = hash('sha256', $request->session()->getId());
        $valid = DB::transaction(function () use ($user, $confirmation, $otp, $channel, $sessionHash, $fingerprint, $payoutHash): bool {
            $challenge = WithdrawalOtpChallenge::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $confirmation['key'])
                ->lockForUpdate()
                ->first();

            if ($challenge === null || $challenge->consumed_at !== null || $challenge->channel !== $channel || ! hash_equals($challenge->session_hash, $sessionHash)) {
                throw new DomainException('Mã xác thực không hợp lệ hoặc đã được sử dụng.');
            }

            if ($challenge->expires_at->lte(now()) || $challenge->attempts >= AppSetting::current()->effectiveWithdrawalOtpMaxAttempts()) {
                throw new DomainException('Mã xác thực đã hết hạn. Vui lòng kiểm tra lại lệnh rút.');
            }

            $destinationHash = hash_hmac('sha256', 'telegram:'.$user->telegram_id, $this->key());
            $candidate = $this->otpHash($otp, $confirmation, $fingerprint, $payoutHash, $destinationHash);
            $bindingValid = hash_equals($challenge->identity_fingerprint, $fingerprint)
                && hash_equals($challenge->payout_hash, $payoutHash)
                && hash_equals($challenge->email_hash, $destinationHash)
                && (int) $challenge->amount_vnd === (int) $confirmation['amount']
                && (int) $challenge->fee_vnd === (int) $confirmation['fee']
                && (int) $challenge->net_amount_vnd === (int) $confirmation['amount'] - (int) $confirmation['fee']
                && $challenge->bank_code === $confirmation['bank'];

            if (! $bindingValid || ! hash_equals($challenge->otp_hash, $candidate)) {
                $challenge->increment('attempts');

                return false;
            }

            $challenge->forceFill(['consumed_at' => now()])->save();

            return true;
        });

        if (! $valid) {

            throw new DomainException('Mã xác thực không đúng. Vui lòng kiểm tra lại mã đã gửi.');
        }
    }

    /** @return list<string> */
    public function availableMethods(User $user): array
    {
        return $this->profileSecurity->verificationMethods($user);
    }

    private function maskAccount(string $number): string
    {
        $length = strlen($number);

        return $length <= 4 ? '••••' : '•••• '.substr($number, -4);
    }

    private function payoutHash(string $bankCode, string $number, string $name, ?int $bankChangedAt): string
    {
        return hash_hmac('sha256', implode('|', [$bankCode, VietnamBanks::normalizeAccountNumber($number), VietnamBanks::normalizeAccountName($name), (string) ($bankChangedAt ?? 0)]), $this->key());
    }

    /**
     * @param  array{key:string,amount:int,fee:int}  $confirmation
     */
    private function otpHash(string $otp, array $confirmation, string $fingerprint, string $payoutHash, string $destinationHash): string
    {
        return hash_hmac('sha256', implode('|', [
            $confirmation['key'],
            $fingerprint,
            (string) $confirmation['amount'],
            (string) $confirmation['fee'],
            $payoutHash,
            $destinationHash,
            $otp,
        ]), $this->key());
    }

    private function key(): string
    {
        return hash_hmac('sha256', 'withdrawal-otp', (string) config('app.key'));
    }
}
