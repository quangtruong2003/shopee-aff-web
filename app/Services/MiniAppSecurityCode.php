<?php

namespace App\Services;

use App\Models\LegalDocument;
use App\Models\User;
use App\Support\VietnamBanks;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class MiniAppSecurityCode
{
    public const PURPOSES = ['email', 'bank', 'recovery', 'unlink'];

    public function __construct(private ProfileSecurity $security, private TelegramOtpRateLimit $limit, private SecurityEmailDelivery $mail) {}

    public static function sessionHash(Request $request): string
    {
        return $request->attributes->has('telegram_mini_session_id')
            ? hash('sha256', 'mini-app:'.$request->attributes->get('telegram_mini_session_id').':'.$request->bearerToken())
            : hash('sha256', 'web-security:'.$request->session()->getId());
    }

    public static function assertSession(Request $request, User $user, string $purpose = 'payout'): void
    {
        CanonicalAccount::assertActive($user);
        $isMiniApp = $request->attributes->has('telegram_mini_session_id');
        if ($purpose === 'recovery') {
            abort_if($isMiniApp || $user->is_admin, 403);
            abort_unless(SecurityEmailDelivery::transportAvailable(), 503, 'Chức năng gửi email xác thực hiện chưa sẵn sàng.');
            abort_unless($request->hasSession(), 401);

            return;
        }
        if ($isMiniApp) {
            if ($purpose === 'unlink') {
                abort_unless(SecurityEmailDelivery::transportAvailable(), 503, 'Chức năng gửi email xác thực hiện chưa sẵn sàng.');
            } else {
                abort_unless(TelegramRuntime::miniAppPayoutAvailable(), 503, 'Tính năng đang tạm tắt.');
            }
            $session = DB::table('telegram_mini_app_sessions')->where('id', $request->attributes->get('telegram_mini_session_id'))
                ->where('user_id', $user->id)->where('telegram_id', $user->telegram_id)->where('token_hash', hash('sha256', (string) $request->bearerToken()))
                ->whereNull('revoked_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_if($session === null, 401);
            abort_unless(LegalDocument::hasAccepted($user), 403, 'Vui lòng chấp thuận điều khoản.');

            return;
        }
        abort_unless(SecurityEmailDelivery::transportAvailable(), 503, 'Chức năng gửi email xác thực hiện chưa sẵn sàng.');
        abort_unless($request->hasSession() && $request->user()?->id === $user->id, 401);
        abort_unless(LegalDocument::hasAccepted($user), 403, 'Vui lòng chấp thuận điều khoản.');
    }

    public function identity(User $user): string
    {
        return $this->hash([$this->security->fingerprint($user), $user->email_verified_at?->toIso8601String(), $user->bank_code, $user->bank_account_number, $user->bank_account_name, $user->bank_changed_at?->toIso8601String()]);
    }

    public function issue(Request $request, User $user, string $purpose, string $email, array $payload): array
    {
        abort_unless(in_array($purpose, self::PURPOSES, true), 422);
        $this->limit->reserve('mini-'.$purpose, $user->id);
        if (in_array($purpose, ['email', 'recovery'], true)) {
            $this->limit->reserve($purpose.'-destination', $this->hash([mb_strtolower($email)]));
        }
        $otp = SecurityEmailDelivery::code();
        $challenge = (string) Str::uuid();
        $session = self::sessionHash($request);
        $binding = $this->hash([$purpose, $this->identity($user), $email, $payload]);
        $expires = now()->addMinutes(5);
        DB::transaction(function () use ($request, $user, $purpose, $challenge, $session, $binding, $expires, $otp): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            self::assertSession($request, $locked, $purpose);
            abort_unless(hash_equals($this->identity($user), $this->identity($locked)), 409, 'Thông tin vừa thay đổi.');
            $query = DB::table('mini_app_security_codes')->where('user_id', $user->id)->where('purpose', $purpose);
            $old = (clone $query)->lockForUpdate()->first();
            if ($old && now()->diffInSeconds(Carbon::parse($old->updated_at), true) < 60) {
                throw ValidationException::withMessages(['otp' => 'Vui lòng chờ 60 giây.']);
            }
            $query->updateOrInsert(['user_id' => $user->id, 'purpose' => $purpose], [
                'challenge' => $challenge, 'session_hash' => $session, 'binding_hash' => $binding,
                'otp_hash' => $this->hash([$challenge, $session, $binding, $otp]), 'attempts' => 0,
                'expires_at' => $expires, 'delivered_at' => null, 'consumed_at' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
        $purposeLabel = match ($purpose) {
            'email' => 'xác minh email',
            'bank' => 'thay đổi ngân hàng',
            'recovery' => 'khôi phục tài khoản',
            'unlink' => 'hủy liên kết tài khoản',
        };
        $context = match ($purpose) {
            'bank' => ($payload['bank_code'] ?? null) === null
                ? 'Yêu cầu xóa tài khoản nhận tiền.'
                : 'Tài khoản nhận tiền: '.VietnamBanks::labelFor((string) $payload['bank_code']).' '.WalletHistoryService::mask((string) ($payload['bank_account_number'] ?? '')),
            'recovery' => 'Yêu cầu khôi phục quyền truy cập tài khoản Hoàn tiền Shopee. Nếu không phải bạn thực hiện, hãy bỏ qua email này.',
            'unlink' => 'Yêu cầu hủy liên kết '.(($payload['provider'] ?? '') === 'google' ? 'Google' : 'Telegram').' khỏi tài khoản. Mọi phiên đang mở sẽ bị thu hồi.',
            default => '',
        };
        $this->mail->send($email, $purposeLabel, $otp, $context);
        $updated = DB::table('mini_app_security_codes')->where('challenge', $challenge)->where('user_id', $user->id)->where('expires_at', '>', now())->whereNull('consumed_at')->update(['delivered_at' => now()]);
        abort_unless($updated === 1, 409, 'Phiên xác thực đã thay đổi.');

        return ['challenge' => $challenge, 'masked_destination' => SecurityEmailDelivery::mask($email), 'expires_at' => $expires->timestamp, 'resend_after' => 60];
    }

    // Caller holds the user row lock; consume and mutation are in the same transaction.
    public function consume(Request $request, User $user, string $purpose, string $email, array $payload, string $challenge, string $otp): bool
    {
        abort_unless(in_array($purpose, self::PURPOSES, true), 422);
        self::assertSession($request, $user, $purpose);
        $session = self::sessionHash($request);
        $binding = $this->hash([$purpose, $this->identity($user), $email, $payload]);
        $query = DB::table('mini_app_security_codes')->where('user_id', $user->id)->where('purpose', $purpose)->where('challenge', $challenge);
        $row = (clone $query)->lockForUpdate()->first();
        if (! $row || $row->consumed_at || ! $row->delivered_at || $row->expires_at <= now()->toDateTimeString()
            || $row->attempts >= 5 || ! hash_equals($row->session_hash, $session) || ! hash_equals($row->binding_hash, $binding)) {
            return false;
        }
        if (! hash_equals($row->otp_hash, $this->hash([$challenge, $session, $binding, $otp]))) {
            $query->increment('attempts');
            $failedUserId = (int) $user->id;
            DB::afterCommit(static function () use ($failedUserId, $purpose): void {
                try {
                    $member = User::query()->find($failedUserId);
                    if ($member === null) {
                        return;
                    }
                    $engine = app(MemberRiskEngine::class);
                    if (method_exists($engine, 'evaluateSafely')) {
                        $engine->evaluateSafely($member, 'security_code_failed:'.$purpose);
                    } else {
                        $engine->evaluateUser($member);
                    }
                } catch (Throwable $exception) {
                    Log::warning('Advisory risk evaluation failed on security code failure.', [
                        'user_id' => $failedUserId,
                        'purpose' => $purpose,
                        'exception_class' => $exception::class,
                    ]);
                }
            });

            return false;
        }
        $query->update(['consumed_at' => now()]);

        return true;
    }

    private function hash(array $values): string
    {
        return hash_hmac('sha256', json_encode($values, JSON_THROW_ON_ERROR), hash_hmac('sha256', 'mini-app-security', (string) config('app.key')));
    }
}
