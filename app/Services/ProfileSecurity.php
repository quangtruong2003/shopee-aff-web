<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProfileSecurity
{
    public const SCOPES = ['password', 'bank', 'connections', 'privacy'];

    private const PASSWORD_FAILURE_LIMIT = 5;

    private const PASSWORD_FAILURE_DECAY_SECONDS = 900;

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
        $user = $request->user()->fresh();
        $providerRequired = AuthPolicy::verificationRequired($user);
        if ($providerRequired && ! in_array($scope, ['password', 'connections', 'privacy'], true)) {
            return false;
        }

        $reauthRequired = AppSetting::current()->profileReauthRequired() || ($providerRequired && $scope === 'connections');
        if (! $reauthRequired) {
            return true;
        }

        $grant = $request->session()->get('profile.reauth.'.$scope);

        return is_array($grant) && ($grant['expires'] ?? 0) > now()->timestamp && hash_equals((string) ($grant['identity'] ?? ''), $this->fingerprint($user));
    }

    public function require(Request $request, string $scope): void
    {
        $providerRequired = AuthPolicy::verificationRequired($request->user()->fresh());
        if ($providerRequired && ! in_array($scope, ['password', 'connections', 'privacy'], true)) {
            throw ValidationException::withMessages(['reauth' => 'Hãy liên kết Google hoặc Telegram trước khi thay đổi thông tin nhạy cảm.']);
        }

        if (! AppSetting::current()->profileReauthRequired() && ! ($providerRequired && $scope === 'connections')) {
            return;
        }
        if (! $this->authorized($request, $scope)) {
            throw ValidationException::withMessages(['reauth' => 'Vui lòng xác minh danh tính trước khi tiếp tục.']);
        }
    }

    public function verifyPassword(Request $request, string $scope, string $password): void
    {
        $user = $request->user()->fresh();
        $rateKey = 'profile-reauth:password:'.$user->id;
        if (RateLimiter::tooManyAttempts($rateKey, self::PASSWORD_FAILURE_LIMIT)) {
            $seconds = RateLimiter::availableIn($rateKey);
            throw ValidationException::withMessages(['current_password' => "Bạn đã nhập sai mật khẩu quá nhiều lần. Vui lòng thử lại sau {$seconds} giây."]);
        }
        if (! $user->getAuthPassword() || ! Hash::check($password, $user->getAuthPassword())) {
            RateLimiter::hit($rateKey, self::PASSWORD_FAILURE_DECAY_SECONDS);
            throw ValidationException::withMessages(['current_password' => 'Mật khẩu hiện tại không chính xác.']);
        }
        RateLimiter::clear($rateKey);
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

        if ($alternative) {
            return true;
        }

        // Once verified accounts are required, email/password cannot replace the last social login.
        return ! $settings->isVerifiedAccountRequired() && (bool) ($user->email && $user->getAuthPassword());
    }

    public function notifyBankChange(User $user): void
    {
        if (! $user->wasChanged(['bank_code', 'bank_account_number', 'bank_account_name'])) {
            return;
        }

        $notice = 'Thông tin tài khoản nhận tiền đã thay đổi. Nếu không phải bạn, hãy liên hệ hỗ trợ ngay.';
        $notified = false;
        if ($user->telegram_id && AppSetting::current()->effectiveTelegramBotToken() !== '') {
            SendTelegramMessageJob::dispatch($user->telegram_id, $notice)->afterCommit();
            $notified = true;
        }
        if ($user->email) {
            try {
                $smtp = app(GmailSmtp::class);
                if ($smtp->status() !== null) {
                    $smtp->sendTemplate($user->email, 'Thông tin tài khoản nhận tiền đã thay đổi', [
                        'heading' => 'Cảnh báo thay đổi tài khoản nhận tiền',
                        'greeting' => 'Xin chào '.$user->name.',',
                        'lines' => [
                            $notice,
                            'Nếu bạn vừa thực hiện thay đổi này, không cần hành động thêm.',
                        ],
                    ]);
                    $notified = true;
                }
            } catch (Throwable $e) {
                Log::warning('Bank details changed but email alert failed.', ['exception_class' => $e::class]);
            }
        }

        if (! $notified) {
            Log::warning('Bank details changed without an available verified notification channel.');
        }
    }
}
