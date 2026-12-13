<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProfileSecurity
{
    public const SCOPES = ['email', 'password', 'bank', 'connections', 'privacy'];

    public function fingerprint(User $user): string
    {
        return hash('sha256', json_encode([$user->id, $user->email, $user->getAuthPassword(), $user->google_id, $user->telegram_id], JSON_THROW_ON_ERROR));
    }

    public function grant(Request $request, string $scope): void
    {
        abort_unless(in_array($scope, self::SCOPES, true), 422);
        $request->session()->put('profile.reauth.'.$scope, ['identity' => $this->fingerprint($request->user()->fresh()), 'expires' => now()->addMinutes(5)->timestamp]);
    }

    public function hasGrant(Request $request, string $scope): bool
    {
        $grant = $request->session()->get('profile.reauth.'.$scope);

        return is_array($grant) && ($grant['expires'] ?? 0) > now()->timestamp && hash_equals((string) ($grant['identity'] ?? ''), $this->fingerprint($request->user()->fresh()));
    }

    public function grantWithdrawal(Request $request, string $key, int $expires): void
    {
        $request->session()->put('profile.reauth.withdrawal', [
            'identity' => $this->fingerprint($request->user()->fresh()),
            'key' => $key,
            'expires' => $expires,
        ]);
    }

    public function hasWithdrawalGrant(Request $request, string $key): bool
    {
        return $request->session()->get('profile.reauth.withdrawal.key') === $key
            && $this->hasGrant($request, 'withdrawal');
    }

    /** @return list<string> */
    public function verificationMethods(User $user): array
    {
        $settings = AppSetting::current();
        $methods = [];
        if ($settings->verificationMethodEnabled('email') && $user->email && $user->email_verified_at && ($this->mailAvailable() || app()->environment('testing'))) {
            $methods[] = 'email';
        }
        if ($settings->verificationMethodEnabled('google') && $user->google_id && $settings->isGoogleConfigured()) {
            $methods[] = 'google';
        }
        if ($settings->verificationMethodEnabled('telegram') && $user->telegram_id && $settings->effectiveTelegramBotUsername() && $settings->effectiveTelegramBotToken() !== '') {
            $methods[] = 'telegram';
        }

        return $methods;
    }

    public function authorized(Request $request, string $scope): bool
    {
        // ponytail: one admin switch gates profile/privacy reauth prompts; default off per owner request. Privacy export is also waived when off — owner accepted the tradeoff.
        if (! AppSetting::current()->profileReauthRequired()) {
            if (! in_array($scope, ['email', 'privacy'], true) && AuthPolicy::verificationRequired($request->user()->fresh())) {
                return false;
            }

            return true;
        }
        if (! in_array($scope, ['email', 'privacy'], true) && AuthPolicy::verificationRequired($request->user()->fresh())) {
            return false;
        }
        $grant = $request->session()->get('profile.reauth.'.$scope);

        return is_array($grant) && ($grant['expires'] ?? 0) > now()->timestamp && hash_equals((string) ($grant['identity'] ?? ''), $this->fingerprint($request->user()->fresh()));
    }

    public function require(Request $request, string $scope): void
    {
        if (! AppSetting::current()->profileReauthRequired()) {
            if (! in_array($scope, ['email', 'privacy'], true) && AuthPolicy::verificationRequired($request->user()->fresh())) {
                throw ValidationException::withMessages(['reauth' => 'Xác minh email trước khi thay đổi thông tin nhạy cảm.']);
            }

            return;
        }
        if (! in_array($scope, ['email', 'privacy'], true) && AuthPolicy::verificationRequired($request->user()->fresh())) {
            throw ValidationException::withMessages(['reauth' => 'Xác minh email trước khi thay đổi thông tin nhạy cảm.']);
        }
        if (! $this->authorized($request, $scope)) {
            throw ValidationException::withMessages(['reauth' => 'Vui lòng xác minh danh tính trước khi tiếp tục.']);
        }
    }

    public function verifyPassword(Request $request, string $scope, string $password): void
    {
        $user = $request->user()->fresh();
        if (! $user->getAuthPassword() || ! Hash::check($password, $user->getAuthPassword())) {
            throw ValidationException::withMessages(['current_password' => 'Mật khẩu hiện tại không chính xác.']);
        }
        $request->session()->regenerate(true);
        $this->grant($request, $scope);
    }

    public function clear(Request $request): void
    {
        $request->session()->forget(['profile.reauth', 'profile.challenge']);
    }

    public function revokeOtherSessions(Request $request): void
    {
        $user = $request->user();
        $user->forceFill(['remember_token' => Str::random(60)])->save();
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        }
        $this->clear($request);
        $request->session()->regenerate(true);
    }

    public function canUnlink(User $user, string $provider): bool
    {
        $settings = AppSetting::current();
        $alternative = $provider === 'google'
            ? ($user->telegram_id && $settings->effectiveTelegramBotUsername() && $settings->effectiveTelegramBotToken() !== '')
            : ($user->google_id && $settings->isGoogleConfigured());

        return (bool) ($alternative || ($user->email && $user->email_verified_at && $user->getAuthPassword()));
    }

    public function mailAvailable(): bool
    {
        return app(TransactionalEmail::class)->available();
    }

    public function notifyBankChange(User $user): void
    {
        if (! $user->wasChanged(['bank_code', 'bank_account_number', 'bank_account_name'])) {
            return;
        }

        $notice = 'Thông tin tài khoản nhận tiền đã thay đổi. Nếu không phải bạn, hãy liên hệ hỗ trợ ngay.';
        if ($user->email && $user->email_verified_at && $this->mailAvailable()) {
            try {
                app(TransactionalEmail::class)->text($user->email, 'Thông tin nhận tiền đã thay đổi', $notice);

                return;
            } catch (Throwable) {
                Log::warning('Unable to deliver bank change alert by email.');
            }
        }

        if ($user->telegram_id && AppSetting::current()->effectiveTelegramBotToken() !== '') {
            SendTelegramMessageJob::dispatch($user->telegram_id, $notice)->afterCommit();

            return;
        }

        Log::warning('Bank details changed without an available verified notification channel.');
    }
}
