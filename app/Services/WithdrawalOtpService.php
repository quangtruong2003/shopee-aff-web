<?php

namespace App\Services;

use App\Mail\WithdrawalOtpMail;
use App\Models\User;
use App\Models\WithdrawalOtpChallenge;
use App\Support\VietnamBanks;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class WithdrawalOtpService
{
    public const MAX_ATTEMPTS = 5;

    public const TTL_MINUTES = 5;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public function __construct(
        private readonly ProfileSecurity $profileSecurity,
        private readonly EmailSendLimits $emailSendLimits,
    ) {}

    /**
     * @param  array{user:int,key:string,expires:int,amount:int,fee:int,minimum:int,balance:int,bank:string,number:string,name:string,save:bool}  $confirmation
     * @return array{masked_email:string,expires_at:int,resend_after:int}
     */
    public function issue(Request $request, User $user, array $confirmation): array
    {
        if (! $user->email || ! $user->email_verified_at) {
            throw ValidationException::withMessages(['otp' => 'Vui lòng bổ sung và xác minh email trước khi rút tiền.']);
        }

        if (! $this->mailAvailable()) {
            throw ValidationException::withMessages(['otp' => 'Chưa thể gửi mã xác thực qua email. Vui lòng thử lại sau.']);
        }

        $this->emailSendLimits->reserveWithdrawalOtp($user->id);

        // Test seam for browser E2E (array mailer cannot deliver a real code):
        // fixed code only honored in the testing environment.
        $fixed = app()->environment('testing') ? (string) env('WITHDRAWAL_OTP_FIXED_CODE', '') : '';
        $otp = preg_match('/^\d{6}$/', $fixed)
            ? $fixed
            : str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $sessionHash = hash('sha256', $request->session()->getId());
        $fingerprint = $this->profileSecurity->fingerprint($user->fresh());
        $payoutHash = $this->payoutHash($confirmation['bank'], $confirmation['number'], $confirmation['name'], $user->bank_changed_at?->timestamp);
        $emailHash = hash_hmac('sha256', mb_strtolower((string) $user->email), $this->key());

        $challenge = DB::transaction(function () use ($user, $confirmation, $otp, $sessionHash, $fingerprint, $payoutHash, $emailHash): WithdrawalOtpChallenge {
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
                'session_hash' => $sessionHash,
                'identity_fingerprint' => $fingerprint,
                'idempotency_key' => $confirmation['key'],
                'amount_vnd' => (int) $confirmation['amount'],
                'fee_vnd' => (int) $confirmation['fee'],
                'net_amount_vnd' => (int) $confirmation['amount'] - (int) $confirmation['fee'],
                'bank_code' => $confirmation['bank'],
                'payout_hash' => $payoutHash,
                'email_hash' => $emailHash,
                'email_verified_at' => $user->email_verified_at,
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

        try {
            Mail::to($user->email)->send(new WithdrawalOtpMail(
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

        return [
            'masked_email' => $this->maskEmail((string) $user->email),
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
        if (! preg_match('/^\d{6}$/', $otp)) {
            throw new DomainException('Mã xác thực không hợp lệ.');
        }

        $fingerprint = $this->profileSecurity->fingerprint($user->fresh());
        $payoutHash = $this->payoutHash($confirmation['bank'], $confirmation['number'], $confirmation['name'], $user->fresh()->bank_changed_at?->timestamp);
        $emailHash = hash_hmac('sha256', mb_strtolower((string) $user->fresh()->email), $this->key());
        $candidate = $this->otpHash($otp, $confirmation, $fingerprint, $payoutHash, $emailHash);

        $failedAttemptId = null;

        DB::transaction(function () use ($user, $confirmation, $candidate, $fingerprint, $payoutHash, $emailHash, &$failedAttemptId): void {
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

            // ponytail: session id can legitimately regenerate (login/reauth); fingerprint + bank reauth grant are the auth context. Session hash kept for audit/forensics only.
            $bindingValid = hash_equals($challenge->identity_fingerprint, $fingerprint)
                && hash_equals($challenge->payout_hash, $payoutHash)
                && hash_equals($challenge->email_hash, $emailHash)
                && $challenge->email_verified_at->equalTo($user->fresh()->email_verified_at)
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

            throw new DomainException('Mã xác thực không đúng. Vui lòng kiểm tra lại mã đã gửi qua email.');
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
        $driver = (string) config('mail.default');
        $transport = config("mail.mailers.$driver.transport");

        if (is_string($transport) && ! in_array($transport, ['log', 'array', 'failover', 'roundrobin'], true)) {
            return true;
        }

        // Mail::fake() in tests swaps the mailer; allow array/log transports there.
        return app()->environment('testing');
    }
}
