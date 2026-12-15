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
use Throwable;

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
     * @return array{channel:string,masked_destination:string,expires_at:int,resend_after:int}
     */
    public function issue(Request $request, User $user, array $confirmation, string $channel): array
    {
        if ($channel === 'email') {
            return $this->issueEmail($request, $user, $confirmation);
        }
        if ($channel !== 'telegram' || ! in_array('telegram', $this->availableMethods($user), true)) {
            throw ValidationException::withMessages(['otp' => 'Phương thức nhận mã không khả dụng.']);
        }

        $this->otpRateLimit->reserve('withdrawal-otp', $user->id);

        $otp = app(OtpCodeGenerator::class)->generate();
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
                'attempts' => $existing?->attempts ?? 0,
                'consumed_at' => null,
                'expires_at' => $expiresAt,
            ];

            if ($existing !== null) {
                $existing->fill($payload)->save();

                return $existing->fresh();
            }

            return WithdrawalOtpChallenge::create($payload);
        }, 3);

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
        } catch (Throwable $e) {
            Log::warning('Withdrawal OTP telegram dispatch failed.', ['exception_class' => $e::class]);
            $challenge->delete();
            throw ValidationException::withMessages(['otp' => 'Không gửi được mã xác thực qua Telegram. Vui lòng thử lại sau.']);
        }
        $maskedDestination = $user->telegram_username ? '@•••'.mb_substr($user->telegram_username, -2) : 'Telegram ••••'.substr((string) $user->telegram_id, -4);

        return [
            'channel' => $channel,
            'masked_destination' => $maskedDestination,
            'expires_at' => $challenge->expires_at->timestamp,
            'resend_after' => $resendCooldown,
        ];
    }

    private function issueEmail(Request $request, User $user, array $confirmation): array
    {
        $this->otpRateLimit->reserve('withdrawal-otp', $user->id);
        $otp = SecurityEmailDelivery::code();
        $session = $this->emailSessionHash($request);
        /** @var array{challenge: WithdrawalOtpChallenge, email: string} $issued */
        $issued = DB::transaction(function () use ($request, $user, $confirmation, $otp, $session): array {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->assertEmailContext($request, $locked, $confirmation);
            AppSetting::current(true);
            $eligibility = app(WalletService::class)->getWithdrawalEligibility($locked);
            abort_unless($eligibility['can_withdraw'] && $locked->matchesBank($confirmation['bank'], $confirmation['number'], $confirmation['name'])
                && ! $locked->bankInCooldown() && $eligibility['available_balance'] === $confirmation['balance']
                && $eligibility['fee_vnd'] === $confirmation['fee'] && $eligibility['min_amount_vnd'] === $confirmation['minimum']
                && $confirmation['amount'] >= $eligibility['min_amount_vnd'] && $confirmation['amount'] <= $eligibility['available_balance'], 409, 'Thông tin lệnh rút đã thay đổi.');
            $existing = WithdrawalOtpChallenge::query()->where('user_id', $locked->id)->where('idempotency_key', $confirmation['key'])->lockForUpdate()->first();
            if ($existing && ($existing->consumed_at || $existing->attempts >= self::MAX_ATTEMPTS || $existing->channel !== 'email' || ! hash_equals($existing->session_hash, $session) || $existing->updated_at->diffInSeconds(now(), false) < self::RESEND_COOLDOWN_SECONDS)) {
                throw ValidationException::withMessages(['otp' => 'Mã không thể gửi lại. Vui lòng kiểm tra lệnh và thời gian chờ.']);
            }
            $fingerprint = $this->profileSecurity->fingerprint($locked);
            $payout = $this->payoutHash($confirmation['bank'], $confirmation['number'], $confirmation['name'], $locked->bank_changed_at?->timestamp);
            $destination = $this->emailHash($locked);
            $expires = now()->setTimestamp(min($confirmation['expires'], now()->addMinutes(self::TTL_MINUTES)->timestamp));
            abort_if($expires->lte(now()), 409, 'Xác nhận đã hết hạn.');
            $data = [
                'user_id' => $locked->id, 'channel' => 'email', 'session_hash' => $session, 'identity_fingerprint' => $fingerprint,
                'idempotency_key' => $confirmation['key'], 'amount_vnd' => $confirmation['amount'], 'fee_vnd' => $confirmation['fee'],
                'net_amount_vnd' => $confirmation['amount'] - $confirmation['fee'], 'bank_code' => $confirmation['bank'], 'payout_hash' => $payout,
                'email_hash' => $destination, 'email_verified_at' => $locked->email_verified_at,
                'otp_hash' => $this->otpHash($otp, $confirmation, $fingerprint, $payout, $destination),
                'attempts' => $existing?->attempts ?? 0, 'expires_at' => $expires, 'consumed_at' => null, 'delivered_at' => null,
            ];
            if ($existing) {
                $existing->fill($data)->save();
                $record = $existing;
            } else {
                $record = WithdrawalOtpChallenge::create($data);
            }

            return ['challenge' => $record, 'email' => (string) $locked->email];
        }, 3);
        $challenge = $issued['challenge'];
        $lockedEmail = $issued['email'];
        app(SecurityEmailDelivery::class)->send($lockedEmail, 'rút tiền', $otp,
            'Số tiền: '.number_format($confirmation['amount'], 0, ',', '.').' đ; phí: '.number_format($confirmation['fee'], 0, ',', '.').' đ; thực nhận: '.number_format($confirmation['amount'] - $confirmation['fee'], 0, ',', '.').' đ. Ngân hàng: '.VietnamBanks::labelFor($confirmation['bank']).' '.$this->maskAccount($confirmation['number']));
        $updated = WithdrawalOtpChallenge::query()->whereKey($challenge->id)->where('otp_hash', $challenge->otp_hash)->whereNull('consumed_at')->where('expires_at', '>', now())->update(['delivered_at' => now()]);
        abort_unless($updated === 1, 409, 'Phiên xác thực đã thay đổi.');

        return ['channel' => 'email', 'masked_destination' => SecurityEmailDelivery::mask($lockedEmail), 'expires_at' => $challenge->expires_at->timestamp, 'resend_after' => self::RESEND_COOLDOWN_SECONDS];
    }

    public function emailSessionHash(Request $request): string
    {
        return $request->attributes->has('telegram_mini_session_id')
            ? MiniAppSecurityCode::sessionHash($request)
            : hash('sha256', 'web-email:'.$request->session()->getId());
    }

    private function assertEmailContext(Request $request, User $user, array $confirmation): void
    {
        $isMiniApp = $request->attributes->has('telegram_mini_session_id');
        abort_unless($isMiniApp ? TelegramRuntime::miniAppPayoutAvailable() : TelegramRuntime::withdrawalAvailable(), 503, 'Chức năng rút tiền đang bảo trì.');
        if ($isMiniApp) {
            MiniAppSecurityCode::assertSession($request, $user, 'payout');
        } else {
            CanonicalAccount::assertActive($user);
            abort_unless($request->user()?->id === $user->id, 401);
        }
        abort_unless($user->email && $user->email_verified_at
            && ($confirmation['email_identity'] ?? $confirmation['identity']) === app(MiniAppSecurityCode::class)->identity($user)
            && hash_equals((string) ($confirmation['email_session'] ?? $confirmation['session'] ?? ''), $this->emailSessionHash($request)), 409, 'Thông tin xác minh đã thay đổi.');
    }

    private function emailHash(User $user): string
    {
        return hash_hmac('sha256', 'email:'.$user->email.'|'.$user->email_verified_at?->toIso8601String(), $this->key());
    }

    /**
     * Verify + consume atomically. Call inside the withdrawal DB transaction (row locked by caller convention here).
     *
     * @param  array{key:string,amount:int,fee:int,bank:string,number:string,name:string}  $confirmation
     */
    public function verifyAndConsume(Request $request, User $user, array $confirmation, string $otp, string $channel): void
    {
        $email = $channel === 'email';
        if ($email) {
            $this->assertEmailContext($request, $user, $confirmation);
        } elseif ($channel !== 'telegram' || ! in_array('telegram', $this->availableMethods($user), true)) {
            throw new DomainException('Phương thức xác thực không còn khả dụng.');
        }
        if (! preg_match('/^\d{6}$/', $otp)) {
            throw new DomainException('Mã xác thực không hợp lệ.');
        }

        $fresh = $user->fresh();
        $fingerprint = $this->profileSecurity->fingerprint($fresh);
        $payoutHash = $this->payoutHash($confirmation['bank'], $confirmation['number'], $confirmation['name'], $fresh->bank_changed_at?->timestamp);

        $sessionHash = $email ? $this->emailSessionHash($request) : hash('sha256', $request->session()->getId());
        $valid = DB::transaction(function () use ($user, $confirmation, $otp, $channel, $sessionHash, $fingerprint, $payoutHash, $email, $fresh): bool {
            $challenge = WithdrawalOtpChallenge::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $confirmation['key'])
                ->lockForUpdate()
                ->first();

            if ($challenge === null || $challenge->consumed_at !== null || $challenge->channel !== $channel || ! hash_equals($challenge->session_hash, $sessionHash)) {
                throw new DomainException('Mã xác thực không hợp lệ hoặc đã được sử dụng.');
            }

            if ($challenge->expires_at->lte(now()) || $challenge->attempts >= AppSetting::current()->effectiveWithdrawalOtpMaxAttempts() || ($email && (! $challenge->delivered_at || ! $challenge->email_verified_at?->equalTo($fresh->email_verified_at)))) {
                throw new DomainException('Mã xác thực đã hết hạn. Vui lòng kiểm tra lại lệnh rút.');
            }

            $destinationHash = $email ? $this->emailHash($fresh) : hash_hmac('sha256', 'telegram:'.$user->telegram_id, $this->key());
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
                $failedUserId = (int) $user->id;
                DB::afterCommit(static function () use ($failedUserId): void {
                    try {
                        $member = User::query()->find($failedUserId);
                        if ($member === null) {
                            return;
                        }
                        $engine = app(MemberRiskEngine::class);
                        if (method_exists($engine, 'evaluateSafely')) {
                            $engine->evaluateSafely($member, 'withdrawal_otp_failed');
                        } else {
                            $engine->evaluateUser($member);
                        }
                    } catch (Throwable $exception) {
                        Log::warning('Advisory risk evaluation failed on withdrawal OTP failure.', [
                            'user_id' => $failedUserId,
                            'exception_class' => $exception::class,
                        ]);
                    }
                });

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
        if (! TelegramRuntime::withdrawalAvailable()) {
            return [];
        }
        if (TelegramRuntime::emailRequired()) {
            return $user->email && $user->email_verified_at ? ['email'] : [];
        }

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
