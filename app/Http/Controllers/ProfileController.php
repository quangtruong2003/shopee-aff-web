<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Services\AccountVerificationCode;
use App\Services\AuthPolicy;
use App\Services\EmailSendLimits;
use App\Services\ProfileSecurity;
use App\Services\TransactionalEmail;
use App\Support\VietnamBanks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProfileController extends Controller
{
    public function edit(Request $request, ProfileSecurity $security): Response
    {
        $user = $request->user();
        $settings = AppSetting::current();
        $section = $request->query('section');
        $section = in_array($section, ['personal', 'security', 'bank', 'connections'], true) ? $section : 'overview';
        $data = ['appSetting' => $settings, 'user' => $user, 'section' => $section, 'googleEnabled' => $settings->isGoogleConfigured(), 'telegramBotUsername' => $settings->effectiveTelegramBotUsername(), 'hasPassword' => ! empty($user->getAuthPassword()), 'mailAvailable' => $security->mailAvailable(), 'pendingEmail' => DB::table('profile_email_changes')->where('user_id', $user->id)->where('identity', $security->fingerprint($user))->where('expires_at', '>', now())->value('email'), 'canUnlink' => ['google' => $security->canUnlink($user, 'google'), 'telegram' => $security->canUnlink($user, 'telegram')], 'grants' => collect(ProfileSecurity::SCOPES)->mapWithKeys(fn ($scope) => [$scope => $security->authorized($request, $scope)])->all(), 'telegramLinkUrl' => session('telegram_link_url'), 'telegramLinkExpiresAt' => session('telegram_link_expires_at')];

        return response()->view($request->ajax() || $request->boolean('partial') ? 'profile._workspace' : 'profile.edit', $data)->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, follow');
    }

    public function reauth(Request $request, ProfileSecurity $security, AccountVerificationCode $codes): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['scope' => ['required', Rule::in(ProfileSecurity::SCOPES)], 'current_password' => ['nullable', 'string', 'max:4096'], 'provider' => ['nullable', Rule::in(['email', 'google', 'telegram'])], 'otp' => ['nullable', 'string', 'regex:/^[0-9]{6}$/D'], 'popup' => ['nullable', 'boolean']]);
        $user = $request->user();
        if (! in_array($data['scope'], ['email', 'privacy'], true) && AuthPolicy::verificationRequired($user)) {
            throw ValidationException::withMessages(['reauth' => 'Xác minh email trước khi thay đổi thông tin nhạy cảm.']);
        }
        $provider = $data['provider'] ?? '';
        if ($data['scope'] === 'bank') {
            if (! empty($data['otp'])) {
                $codes->consume($user, 'bank', $data['otp'], $request->session()->getId());
                $request->session()->regenerate(true);
                $security->grant($request, 'bank');

                return $this->result($request, 'Đã xác minh tài khoản nhận tiền.', 'bank');
            }
            if (in_array($provider, ['email', 'telegram'], true)) {
                $codes->send($user, 'bank', $provider, $request->session()->getId());

                return $this->result($request, $provider === 'email' ? 'Đã gửi mã qua email.' : 'Đã yêu cầu gửi mã qua Telegram.', 'bank', ['stay' => true]);
            }
            if ($provider !== 'google' || ! in_array('google', $security->verificationMethods($user), true)) {
                throw ValidationException::withMessages(['reauth' => 'Hãy chọn một phương thức xác minh đang khả dụng.']);
            }
        }
        if (! empty($data['current_password']) && $data['scope'] !== 'bank') {
            $security->verifyPassword($request, $data['scope'], $data['current_password']);

            return $this->result($request, 'Đã xác minh danh tính.', $this->sectionFor($data['scope']));
        }
        if (($provider === 'google' && $user->google_id && AppSetting::current()->isGoogleConfigured()) || ($provider === 'telegram' && $user->telegram_id && AppSetting::current()->effectiveTelegramBotUsername())) {
            $request->session()->put('profile.challenge', ['user' => $user->id, 'scope' => $data['scope'], 'provider' => $provider, 'created' => now()->timestamp, 'expires' => now()->addMinutes(5)->timestamp, 'identity' => $security->fingerprint($user), 'popup' => $data['scope'] === 'bank' && $request->boolean('popup')]);

            return $this->result($request, 'Tiếp tục xác minh qua phương thức đã liên kết.', $this->sectionFor($data['scope']), ['redirect' => $provider === 'google' ? route('auth.google.redirect') : null, 'telegram' => $provider === 'telegram']);
        }
        throw ValidationException::withMessages(['current_password' => 'Hãy xác minh bằng mật khẩu hoặc phương thức đã liên kết.']);
    }

    public function updateAccount(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:100'], 'email' => ['prohibited'], 'password' => ['prohibited']]);
        $request->user()->update(['name' => trim($data['name'])]);

        return $this->result($request, 'Đã cập nhật tên hiển thị.', 'personal');
    }

    public function updatePassword(Request $request, ProfileSecurity $security): JsonResponse|RedirectResponse
    {
        $security->require($request, 'password');
        $data = $request->validate(['password' => AuthPolicy::passwordRules()], ['password.confirmed' => 'Mật khẩu xác nhận không khớp.', 'password.required' => 'Vui lòng nhập mật khẩu mới.']);
        $user = $request->user();
        if (! $user->email || ! $user->email_verified_at) {
            if (! $user->getAuthPassword()) {
                throw ValidationException::withMessages(['password' => 'Cần xác minh địa chỉ email trước khi thiết lập mật khẩu.']);
            }
        }
        DB::transaction(function () use ($user, $data): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked->update(['password' => $data['password']]);
            if ($locked->email) {
                DB::table(config('auth.passwords.users.table', 'password_reset_tokens'))->where('email', $locked->email)->delete();
            }
        });
        $user->refresh();
        $security->revokeOtherSessions($request);

        return $this->result($request, 'Đã cập nhật mật khẩu.', 'security');
    }

    public function bank(Request $request, ProfileSecurity $security): Response
    {
        $security->require($request, 'bank');

        return response()->view('profile._bank_form', ['user' => $request->user(), 'banks' => VietnamBanks::all()])->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function updateBank(Request $request, ProfileSecurity $security): JsonResponse|RedirectResponse
    {
        $security->require($request, 'bank');
        $data = $request->validate(['bank_code' => ['required', 'string', Rule::in(array_keys(VietnamBanks::all()))], 'bank_account_number' => ['required', 'string', 'min:4', 'max:40'], 'bank_account_name' => ['required', 'string', 'min:2', 'max:120'], 'confirmed' => ['accepted']]);
        $number = VietnamBanks::normalizeAccountNumber($data['bank_account_number']);
        $name = VietnamBanks::normalizeAccountName($data['bank_account_name']);
        if (strlen($number) < 4 || strlen($number) > 32 || strlen($name) < 2) {
            throw ValidationException::withMessages(['bank_account_number' => 'Kiểm tra số tài khoản và tên chủ tài khoản.']);
        }
        $request->user()->update(['bank_code' => $data['bank_code'], 'bank_account_number' => $number, 'bank_account_name' => $name]);
        $security->notifyBankChange($request->user());

        return $this->result($request, 'Đã lưu tài khoản nhận tiền.', 'bank');
    }

    public function deleteBank(Request $request, ProfileSecurity $security): JsonResponse|RedirectResponse
    {
        $security->require($request, 'bank');
        $request->validate(['confirmed' => ['accepted']]);
        $request->user()->update(['bank_code' => null, 'bank_account_number' => null, 'bank_account_name' => null]);
        $security->notifyBankChange($request->user());

        return $this->result($request, 'Đã xóa tài khoản ngân hàng mặc định.', 'bank');
    }

    public function requestEmail(Request $request, ProfileSecurity $security, EmailSendLimits $limits): JsonResponse|RedirectResponse
    {
        $security->require($request, 'email');
        if (! $security->mailAvailable()) {
            throw ValidationException::withMessages(['email' => 'Hệ thống chưa cấu hình dịch vụ gửi email xác minh.']);
        }
        AuthPolicy::normalizeEmail($request);
        $data = $request->validate(['email' => AuthPolicy::emailRules()]);
        $email = strtolower(trim($data['email']));
        $user = $request->user()->fresh();
        if (User::query()->where('email', $email)->whereKeyNot($user->id)->exists() || ($user->email === $email && $user->email_verified_at)) {
            throw ValidationException::withMessages(['email' => 'Email này đã được sử dụng.']);
        }
        $limits->reserveVerification($user->id, $email);
        $token = Str::random(64);
        DB::table('profile_email_changes')->upsert([['user_id' => $user->id, 'email' => $email, 'token_hash' => hash('sha256', $token), 'identity' => $security->fingerprint($user), 'expires_at' => now()->addMinutes(30)]], ['user_id'], ['email', 'token_hash', 'identity', 'expires_at']);
        try {
            $url = AuthPolicy::emailUrl(route('profile.email.verify', ['token' => $token], false));
            app(TransactionalEmail::class)->text($email, 'Xác minh email mới', "Xác minh địa chỉ email mới tại: {$url}\nLiên kết có hiệu lực 30 phút. Nếu không yêu cầu, hãy bỏ qua.");
        } catch (Throwable) {
            DB::table('profile_email_changes')->where('user_id', $user->id)->where('token_hash', hash('sha256', $token))->delete();
            throw ValidationException::withMessages(['email' => 'Chưa gửi được email xác minh. Hãy thử lại sau.']);
        }
        $request->session()->forget('profile.reauth.email');

        return $this->result($request, 'Đã gửi liên kết xác minh. Email hiện tại vẫn giữ nguyên.', 'personal');
    }

    public function verifyEmail(Request $request): Response
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:64']]);
        $change = DB::table('profile_email_changes')->where('user_id', $request->user()->id)->where('token_hash', hash('sha256', $data['token']))->where('expires_at', '>', now())->first();
        abort_unless($change, 404);

        return response()->view('profile.verify-email', ['token' => $data['token'], 'email' => $change->email])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function confirmEmail(Request $request, ProfileSecurity $security): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:64']]);
        $oldEmail = DB::transaction(function () use ($request, $data, $security): ?string {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $change = DB::table('profile_email_changes')->where('user_id', $user->id)->where('token_hash', hash('sha256', $data['token']))->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $change || ! hash_equals($change->identity, $security->fingerprint($user)) || User::query()->where('email', $change->email)->whereKeyNot($user->id)->exists()) {
                throw ValidationException::withMessages(['email' => 'Liên kết đã hết hạn hoặc email không còn khả dụng.']);
            }
            $old = $user->email;
            DB::table(config('auth.passwords.users.table', 'password_reset_tokens'))->whereIn('email', array_filter([$old, $change->email]))->delete();
            $user->forceFill(['email' => $change->email, 'email_verified_at' => now()])->save();
            DB::table('profile_email_changes')->where('user_id', $user->id)->delete();

            return $old;
        });
        $request->user()->refresh();
        $security->revokeOtherSessions($request);
        if ($oldEmail && $oldEmail !== $request->user()->email && $security->mailAvailable()) {
            try {
                app(TransactionalEmail::class)->text($oldEmail, 'Email tài khoản đã thay đổi', 'Email đăng nhập của tài khoản đã được thay đổi. Nếu không phải bạn, hãy liên hệ hỗ trợ.');
            } catch (Throwable) {
                // The verified email change must not be reverted because notification delivery fails.
            }
        }

        return $this->result($request, 'Đã xác minh và cập nhật email.', 'personal');
    }

    public function generateTelegramLink(Request $request, ProfileSecurity $security): JsonResponse|RedirectResponse
    {
        $security->require($request, 'connections');
        $user = $request->user();
        $bot = AppSetting::current()->effectiveTelegramBotUsername();
        if (! $bot || $user->telegram_id) {
            throw ValidationException::withMessages(['connection' => 'Không thể tạo liên kết Telegram mới.']);
        }
        $token = DB::transaction(function () use ($user): TelegramLinkToken {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $user->telegramLinkTokens()->where('purpose', TelegramLinkToken::PURPOSE_LINK_TELEGRAM)->whereNull('used_at')->update(['used_at' => now()]);

            return TelegramLinkToken::issue($user, TelegramLinkToken::PURPOSE_LINK_TELEGRAM, 10);
        });
        $url = "https://t.me/{$bot}?start=link_{$token->plainToken}";
        $request->session()->forget('profile.reauth.connections');
        $request->session()->flash('telegram_link_url', $url);
        $request->session()->flash('telegram_link_expires_at', $token->expires_at->format('H:i'));

        return $this->result($request, 'Đã tạo liên kết Telegram.', 'connections', ['telegram_url' => $url]);
    }

    public function unlink(Request $request, ProfileSecurity $security, string $provider): JsonResponse|RedirectResponse
    {
        $security->require($request, 'connections');
        $request->validate(['confirmed' => ['accepted']]);
        abort_unless(in_array($provider, ['google', 'telegram'], true), 404);
        DB::transaction(function () use ($request, $provider, $security): void {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if (! $security->canUnlink($user, $provider)) {
                throw ValidationException::withMessages(['connection' => 'Cần giữ ít nhất một phương thức đăng nhập đã xác minh.']);
            }
            $user->update($provider === 'google' ? ['google_id' => null, 'google_avatar_url' => null] : ['telegram_id' => null, 'telegram_username' => null, 'telegram_avatar_url' => null]);
            if ($provider === 'telegram') {
                $user->telegramLinkTokens()->whereNull('used_at')->update(['used_at' => now()]);
            }
        });
        $request->user()->refresh();
        $security->revokeOtherSessions($request);

        return $this->result($request, 'Đã hủy liên kết.', 'connections');
    }

    private function sectionFor(string $scope): string
    {
        return match ($scope) {
            'email' => 'personal','password' => 'security',default => $scope
        };
    }

    private function result(Request $request, string $message, string $section, array $extra = []): JsonResponse|RedirectResponse
    {
        $url = $section === 'privacy' ? route('seo.privacy-center') : route('profile.edit', ['section' => $section]);
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'url' => $url, 'csrf' => $request->session()->token(), ...$extra])->header('Cache-Control', 'private, no-store');
        }

        return redirect($extra['redirect'] ?? $url)->with('success', $message);
    }
}
