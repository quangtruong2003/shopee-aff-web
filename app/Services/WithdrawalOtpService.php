<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use App\Mail\WithdrawalOtpMail;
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
        private readonly EmailSendLimits $emailSendLimits,
        private readonly TransactionalEmail $email,
    ) {}

    /**
     * @param  array{user:int,key:string,expires:int,amount:int,fee:int,minimum:int,balance:int,bank:string,number:string,name:string,save:bool}  $confirmation
     * @return array{channel:string,masked_destination:string,masked_email:string,expires_at:int,resend_after:int}
     */
    public function issue(Request $request, User $user, array $confirmation): array
    {
        $settings = AppSetting::current();
        if (! $settings->withdrawalOtpRequired()) {
            return ['channel' => 'none', 'masked_destination' => '', 'masked_email' => '', 'expires_at' => now()->addMinutes(self::TTL_MINUTES)->timestamp, 'resend_after' => self::RESEND_COOLDOWN_SECONDS];
        }

        $channel = $user->withdrawalVerificationChannel();
        if ($channel === 'google') {
            throw ValidationException::withMessages(['otp' => 'Xác minh qua Google, không cần mã OTP.']);
        }

        if ($channel === 'telegram') {
            if (! $user->telegram_id || $settings->effectiveTelegramBotToken() === '') {
                throw ValidationException::withMessages(['otp' => 'Chưa thể gửi mã xác thực qua Telegram. Vui lòng thử lại sau.']);
            }
            $this->emailSendLimits->reserveWithdrawalOtp($user->id);
        } else {
            if (! $user->email || ! $user->email_verified_at) {
                throw ValidationException::withMessages(['otp' => 'Vui lòng bổ sung và xác minh email trước khi rút tiền.']);
            }
            if (! $this->mailAvailable()) {
                throw ValidationException::withMessages(['otp' => 'Chưa thể gửi mã xác thực qua email. Vui lòng thử lại sau.']);
            }
            $this->emailSendLimits->reserveWithdrawalOtp($user->id);
        }

        // Test seam for browser E2E (array mailer cannot deliver a real code):
        // fixed code only honored in the testing environment.
        $fixed = app()->environment('testing') ? (string) env('WITHDRAWAL_OTP_FIXED_CODE', '') : '';
        $otp = preg_match('/^\d{6}$/', $fixed)
            ? $fixed
            : str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $sessionHash = hash('sha256', $request->session()->getId());
        $fingerprint = $this->profileSecurity->fingerprint($user->fresh());
        $payoutHash = $this->payoutHash($confirmation['bank'], $confirmation['number'], $confirmation['name'], $user->bank_changed_at?->timestamp);
        $emailHash = $channel === 'telegram'
            ? hash_hmac('sha256', 'telegram:'.$user->telegram_id, $this->key())
            : hash_hmac('sha256', mb_strtolower((string) $user->email), $this->key());

        $challenge = DB::transaction(function () use ($user, $confirmation, $otp, $sessionHash, $fingerprint, $payoutHash, $emailHash, $channel): WithdrawalOtpChallenge {
            $existing = WithdrawalOtpChallenge::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $confirmation['key'])
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->consumed_at === null && $existing->updated_at->diffInSeconds(now(), false) < self::RESEND_COOLDOWN_SECONDS) {
                throw ValidationException::withMessages(['otp' => 'Vui lòng chờ 60 giây trước khi gửi lại mã.']);
            }

            $expiresAt = now()->addMinutes(self::TTL_MINUTES);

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
                'email_hash' => $emailHash,
                'email_verified_at' => $channel === 'email' ? $user->email_verified_at : null,
                'otp_hash' => $this->otpHash($otp, $confirmation, $fingerprint, $payoutHash, $emailHash),
                'attempts' => $existing?->attempts ?? 0,
                'consumed_at' => null,
                'expires_at' => $expiresAt,
            ];

            if ($existing !== null) {
                $existing->fill($payload)->save();

                return $existing->fresh();
            }

            return WithdrawalOtpChallenge::create($payload);
        });

        if ($channel === 'telegram') {
            $net = (int) $confirmation['amount'] - (int) $confirmation['fee'];
            $label = VietnamBanks::labelFor($confirmation['bank']);
            $masked = $this->maskAccount($confirmation['number']);
            $msg = '🔐 <b>Mã xác thực rút tiền</b>'."\n"
                .'Mã OTP của bạn: <b>'.$otp.'</b>'."\n"
                .'Số tiền rút: '.number_format((int) $confirmation['amount'], 0, ',', '.').'đ (phí '.number_format((int) $confirmation['fee'], 0, ',', '.').'đ, thực nhận '.number_format($net, 0, ',', '.').'đ)'."\n"
                .'Ngân hàng: '.htmlspecialchars($label, ENT_QUOTES, 'UTF-8').' '.$masked."\n"
                .'Mã có hiệu lực 5 phút, dùng một lần. Không chia sẻ mã này cho bất kỳ ai.';
            try {
                // ponytail: job silently no-ops on missing token/chat; pre-checked above, queue retries cover transient API failures.
                SendTelegramMessageJob::dispatch((int) $user->telegram_id, $msg);
            } catch (\Throwable $e) {
                Log::warning('Withdrawal OTP telegram dispatch failed.', ['exception_class' => $e::class]);
                $challenge->delete();
                throw ValidationException::withMessages(['otp' => 'Không gửi được mã xác thực qua Telegram. Vui lòng thử lại sau.']);
            }
            $maskedDestination = $user->telegram_username ? '@•••'.mb_substr($user->telegram_username, -2) : 'Telegram ••••'.substr((string) $user->telegram_id, -4);
        } else {
            try {
                $this->email->withdrawalOtp($user->email, new WithdrawalOtpMail(
                    otp: $otp,
                    amountVnd: (int) $confirmation['amount'],
                    feeVnd: (int) $confirmation['fee'],
                    netAmountVnd: (int) $confirmation['amount'] - (int) $confirmation['fee'],
                    bankLabel: VietnamBanks::labelFor($confirmation['bank']),
                    maskedAccount: $this->maskAccount($confirmation['number']),
                ));
            } catch (\Throwable) {
                $challenge->delete();
                throw ValidationException::withMessages(['otp' => 'Không gửi được mã xác thực qua email. Vui lòng thử lại sau.']);
            }
            $maskedDestination = $this->maskEmail((string) $user->email);
        }

        return [
            'channel' => $channel,
            'masked_destination' => $maskedDestination,
            'masked_email' => $channel === 'email' ? $maskedDestination : '',
            'expires_at' => $challenge->expires_at->timestamp,
            'resend_after' => self::RESEND_COOLDOWN_SECONDS,
        ];
    }

    /**
     * Verify + consume atomically. Call inside the withdrawal DB transaction (row locked by caller convention here).
     *
     * @param  array{key:string,amount:int,fee:int,bank:string,number:string,name:string}  $confirmation
     */
    public function verifyAndConsume(Request $request, User $user, array $confirmation, string $otp): void
    {
        if (! AppSetting::current()->withdrawalOtpRequired()) {
            return;
        }
        if (! preg_match('/^\d{6}$/', $otp)) {
            throw new DomainException('Mã xác thực không hợp lệ.');
        }

        $fresh = $user->fresh();
        $fingerprint = $this->profileSecurity->fingerprint($fresh);
        $payoutHash = $this->payoutHash($confirmation['bank'], $confirmation['number'], $confirmation['name'], $fresh->bank_changed_at?->timestamp);

        $failedAttemptId = null;

        DB::transaction(function () use ($user, $confirmation, $otp, $fingerprint, $payoutHash, &$failedAttemptId): void {
            $challenge = WithdrawalOtpChallenge::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $confirmation['key'])
                ->lockForUpdate()
                ->first();

            if ($challenge === null || $challenge->consumed_at !== null) {
                throw new DomainException('Mã xác thực không hợp lệ hoặc đã được sử dụng.');
            }

            if ($challenge->expires_at->lte(now()) || $challenge->attempts >= self::MAX_ATTEMPTS) {
                throw new DomainException('Mã xác thực đã hết hạn. Vui lòng kiểm tra lại lệnh rút.');
            }

            // ponytail: session id can legitimately regenerate (login/reauth); fingerprint + challenge binding are the auth context. Channel + emailHash derive from the issued challenge row, never re-derived from the fresh user — a mid-flight link/unlink cannot waive or break the code.
            $freshUser = $user->fresh();
            $issuedChannel = $challenge->channel ?? 'email';
            $emailHash = $issuedChannel === 'telegram'
                ? hash_hmac('sha256', 'telegram:'.$freshUser->telegram_id, $this->key())
                : hash_hmac('sha256', mb_strtolower((string) $freshUser->email), $this->key());
            $candidate = $this->otpHash($otp, $confirmation, $fingerprint, $payoutHash, $emailHash);
            $emailBindingValid = $issuedChannel === 'telegram'
                ? $challenge->email_verified_at === null
                : ($challenge->email_verified_at !== null && $freshUser->email_verified_at !== null && $challenge->email_verified_at->equalTo($freshUser->email_verified_at));
            $bindingValid = hash_equals($challenge->identity_fingerprint, $fingerprint)
                && hash_equals($challenge->payout_hash, $payoutHash)
                && hash_equals($challenge->email_hash, $emailHash)
                && $emailBindingValid
                && (int) $challenge->amount_vnd === (int) $confirmation['amount']
                && (int) $challenge->fee_vnd === (int) $confirmation['fee']
                && (int) $challenge->net_amount_vnd === (int) $confirmation['amount'] - (int) $confirmation['fee']
                && $challenge->bank_code === $confirmation['bank'];

            if (! $bindingValid || ! hash_equals($challenge->otp_hash, $candidate)) {
                $failedAttemptId = $challenge->id;

                return;
            }

            $challenge->forceFill(['consumed_at' => now()])->save();
        });

        if ($failedAttemptId !== null) {
            WithdrawalOtpChallenge::query()->whereKey($failedAttemptId)->increment('attempts');

            throw new DomainException('Mã xác thực không đúng. Vui lòng kiểm tra lại mã đã gửi.');
        }
    }

    public function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_strlen($local) <= 1 ? '•@'.$domain : mb_substr($local, 0, 1).'•••@'.$domain;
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
    private function otpHash(string $otp, array $confirmation, string $fingerprint, string $payoutHash, string $emailHash): string
    {
        return hash_hmac('sha256', implode('|', [
            $confirmation['key'],
            $fingerprint,
            (string) $confirmation['amount'],
            (string) $confirmation['fee'],
            $payoutHash,
            $emailHash,
            $otp,
        ]), $this->key());
    }

    private function key(): string
    {
        return hash_hmac('sha256', 'withdrawal-otp', (string) config('app.key'));
    }

    private function mailAvailable(): bool
    {
        return $this->email->available() || app()->environment('testing');
    }
}
