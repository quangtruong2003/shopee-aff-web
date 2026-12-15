<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Services\AccountVerificationCode;
use App\Services\AuthPolicy;
use App\Services\CanonicalAccount;
use App\Services\MemberNotificationOutbox;
use App\Services\ProfileSecurity;
use App\Services\TelegramRuntime;
use App\Support\VietnamBanks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function edit(Request $request, ProfileSecurity $security): Response
    {
        $user = $request->user();
        $settings = AppSetting::current();
        $section = $request->query('section');
        $section = in_array($section, ['personal', 'security', 'bank', 'connections'], true) ? $section : 'overview';
        [$telegramLinkUrl, $telegramLinkExpiresAt] = $this->resolvePendingTelegramLink($request, $user);

        $data = [
            'appSetting' => $settings,
            'user' => $user,
            'section' => $section,
            'googleEnabled' => $settings->isGoogleConfigured(),
            'telegramBotUsername' => $settings->effectiveTelegramBotUsername(),
            'hasPassword' => ! empty($user->getAuthPassword()),
            'canUnlink' => ['google' => $security->canUnlink($user, 'google'), 'telegram' => $security->canUnlink($user, 'telegram')],
            'grants' => collect(ProfileSecurity::SCOPES)->mapWithKeys(fn ($scope) => [$scope => $security->authorized($request, $scope)])->all(),
            'telegramLinkUrl' => $telegramLinkUrl,
            'telegramLinkExpiresAt' => $telegramLinkExpiresAt,
        ];

        return response()->view($request->ajax() || $request->boolean('partial') ? 'profile._workspace' : 'profile.edit', $data)->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, follow');
    }

    public function reauth(Request $request, ProfileSecurity $security, AccountVerificationCode $codes): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in(ProfileSecurity::SCOPES)],
            'current_password' => ['nullable', 'string', 'max:4096'],
            'provider' => ['nullable', Rule::in(['google', 'telegram', 'email'])],
            'otp' => ['nullable', 'string', 'regex:/^[0-9]{6}$/D'],
            'popup' => ['nullable', 'boolean'],
        ], [
            'scope.required' => 'Thiếu phạm vi xác minh.',
            'scope.in' => 'Phạm vi xác minh không hợp lệ.',
            'current_password.max' => 'Mật khẩu hiện tại không hợp lệ.',
            'provider.in' => 'Phương thức xác minh không hợp lệ.',
            'otp.regex' => 'Mã xác minh gồm 6 chữ số.',
        ]);
        $user = $request->user();
        if (! in_array($data['scope'], ['password', 'connections', 'privacy'], true) && AuthPolicy::verificationRequired($user)) {
            throw ValidationException::withMessages(['reauth' => 'Hãy liên kết Google hoặc Telegram trước khi thay đổi thông tin nhạy cảm.']);
        }
        $provider = $data['provider'] ?? '';
        if ($data['scope'] === 'bank') {
            if (! empty($data['otp'])) {
                $codes->consume($user, 'bank', $data['otp'], $request->session()->getId());
                $request->session()->regenerate(true);
                $security->grant($request, 'bank');

                return $this->result($request, 'Đã xác minh tài khoản nhận tiền.', 'bank');
            }
            if (in_array($provider, ['telegram', 'email'], true)) {
                $codes->send($user, 'bank', $provider, $request->session()->getId());
                $message = $provider === 'email'
                    ? 'Đã gửi mã xác minh qua email đã xác thực.'
                    : 'Đã yêu cầu gửi mã qua Telegram.';

                return $this->result($request, $message, 'bank', ['stay' => true]);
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
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['prohibited'],
            'password' => ['prohibited'],
        ], [
            'name.required' => 'Vui lòng nhập tên hiển thị.',
            'name.min' => 'Tên hiển thị cần tối thiểu 2 ký tự.',
            'name.max' => 'Tên hiển thị không được vượt quá 100 ký tự.',
            'email.prohibited' => 'Không thể thay đổi email tại mục này.',
            'password.prohibited' => 'Không thể thay đổi mật khẩu tại mục này.',
        ]);
        DB::transaction(function () use ($request, $data): void {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($user);
            $user->update(['name' => trim($data['name'])]);
        });
        $request->user()->refresh();

        return $this->result($request, 'Đã cập nhật tên hiển thị.', 'personal');
    }

    public function updatePassword(Request $request, ProfileSecurity $security): JsonResponse|RedirectResponse
    {
        $security->require($request, 'password');
        $data = $request->validate(['password' => AuthPolicy::passwordRules()], ['password.confirmed' => 'Mật khẩu xác nhận không khớp.', 'password.required' => 'Vui lòng nhập mật khẩu mới.']);
        $user = $request->user();
        if (! $user->email || ! $user->email_verified_at) {
            if (! $user->getAuthPassword()) {
                throw ValidationException::withMessages(['password' => 'Thiết lập mật khẩu cần địa chỉ email đăng nhập đã xác minh qua Google.']);
            }
        }
        DB::transaction(function () use ($user, $data): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($locked);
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
        $data = $request->validate([
            'bank_code' => ['required', 'string', Rule::in(array_keys(VietnamBanks::all()))],
            'bank_account_number' => ['required', 'string', 'min:4', 'max:40'],
            'bank_account_name' => ['required', 'string', 'min:2', 'max:120'],
            'confirmed' => ['accepted'],
        ], [
            'bank_code.required' => 'Vui lòng chọn ngân hàng nhận tiền.',
            'bank_code.in' => 'Ngân hàng nhận tiền không hợp lệ.',
            'bank_account_number.required' => 'Vui lòng nhập số tài khoản ngân hàng.',
            'bank_account_number.min' => 'Số tài khoản ngân hàng cần tối thiểu 4 ký tự.',
            'bank_account_number.max' => 'Số tài khoản ngân hàng không được vượt quá 40 ký tự.',
            'bank_account_name.required' => 'Vui lòng nhập tên chủ tài khoản.',
            'bank_account_name.min' => 'Tên chủ tài khoản cần tối thiểu 2 ký tự.',
            'bank_account_name.max' => 'Tên chủ tài khoản không được vượt quá 120 ký tự.',
            'confirmed.accepted' => 'Vui lòng xác nhận bạn đã kiểm tra kỹ thông tin ngân hàng.',
        ]);
        $number = VietnamBanks::normalizeAccountNumber($data['bank_account_number']);
        $name = VietnamBanks::normalizeAccountName($data['bank_account_name']);
        $errors = [];
        if (strlen($number) < 4 || strlen($number) > 32) {
            $errors['bank_account_number'] = 'Số tài khoản ngân hàng cần từ 4 đến 32 ký tự chữ hoặc số.';
        }
        if (strlen($name) < 2) {
            $errors['bank_account_name'] = 'Tên chủ tài khoản cần tối thiểu 2 chữ cái không dấu.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $user = DB::transaction(function () use ($request, $data, $number, $name, $security): User {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($user);
            $user->update(['bank_code' => $data['bank_code'], 'bank_account_number' => $number, 'bank_account_name' => $name]);

            if (MemberNotificationOutbox::configured()) {
                $security->notifyBankChange($user);
            }

            return $user;
        });
        if (! MemberNotificationOutbox::configured()) {
            $security->notifyBankChange($user);
        }
        $request->user()->refresh();

        return $this->result($request, 'Đã lưu tài khoản nhận tiền.', 'bank');
    }

    public function deleteBank(Request $request, ProfileSecurity $security): JsonResponse|RedirectResponse
    {
        $security->require($request, 'bank');
        $request->validate([
            'confirmed' => ['accepted'],
        ], [
            'confirmed.accepted' => 'Vui lòng xác nhận trước khi xóa tài khoản ngân hàng.',
        ]);
        $user = DB::transaction(function () use ($request, $security): User {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($user);
            $user->update(['bank_code' => null, 'bank_account_number' => null, 'bank_account_name' => null]);

            if (MemberNotificationOutbox::configured()) {
                $security->notifyBankChange($user);
            }

            return $user;
        });
        if (! MemberNotificationOutbox::configured()) {
            $security->notifyBankChange($user);
        }
        $request->user()->refresh();

        return $this->result($request, 'Đã xóa tài khoản ngân hàng mặc định.', 'bank');
    }

    public function generateTelegramLink(Request $request, ProfileSecurity $security): JsonResponse|RedirectResponse
    {
        $security->require($request, 'connections');
        if (TelegramRuntime::enabled('account_merge_enabled')) {
            return $request->expectsJson() ? response()->json(['url' => route('profile.merge.show')]) : redirect()->route('profile.merge.show');
        }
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
        $expiresLabel = $token->expires_at->timezone('Asia/Ho_Chi_Minh')->format('H:i');
        $request->session()->forget('profile.reauth.connections');
        $request->session()->put('profile.telegram_link', [
            'user' => $user->id,
            'url' => $url,
            'expires_at' => $token->expires_at->timestamp,
            'expires_label' => $expiresLabel,
        ]);
        $request->session()->flash('telegram_link_url', $url);
        $request->session()->flash('telegram_link_expires_at', $expiresLabel);

        return $this->result($request, 'Đã tạo liên kết Telegram.', 'connections', [
            'telegram_url' => $url,
            'expires_at' => $expiresLabel,
        ]);
    }

    public function unlink(Request $request, ProfileSecurity $security, string $provider): JsonResponse|RedirectResponse
    {
        $security->require($request, 'connections');
        $request->validate([
            'confirmed' => ['accepted'],
        ], [
            'confirmed.accepted' => 'Vui lòng xác nhận trước khi hủy liên kết.',
        ]);
        abort_unless(in_array($provider, ['google', 'telegram'], true), 404);
        DB::transaction(function () use ($request, $provider, $security): void {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($user);
            if (! $security->canUnlink($user, $provider)) {
                throw ValidationException::withMessages(['connection' => 'Cần giữ ít nhất một phương thức đăng nhập đã xác minh.']);
            }
            $user->update($provider === 'google' ? ['google_id' => null, 'google_avatar_url' => null] : ['telegram_id' => null, 'telegram_username' => null, 'telegram_avatar_url' => null]);
            if ($provider === 'telegram') {
                $user->telegramLinkTokens()->whereNull('used_at')->update(['used_at' => now()]);
                DB::table('telegram_mini_app_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                DB::table('telegram_conversations')->where('user_id', $user->id)->delete();
            }
        });
        $request->user()->refresh();
        $security->revokeOtherSessions($request);

        return $this->result($request, 'Đã hủy liên kết.', 'connections');
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolvePendingTelegramLink(Request $request, User $user): array
    {
        if ($user->telegram_id) {
            $request->session()->forget('profile.telegram_link');

            return [null, null];
        }

        $pending = $request->session()->get('profile.telegram_link');
        if (is_array($pending) && ($pending['user'] ?? null) === $user->id && ($pending['expires_at'] ?? 0) > now()->timestamp && is_string($pending['url'] ?? null)) {
            $hasActiveToken = $user->telegramLinkTokens()
                ->where('purpose', TelegramLinkToken::PURPOSE_LINK_TELEGRAM)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->exists();

            if ($hasActiveToken) {
                return [$pending['url'], is_string($pending['expires_label'] ?? null) ? $pending['expires_label'] : null];
            }

            $request->session()->forget('profile.telegram_link');
        }

        $flashed = session('telegram_link_url');

        return [is_string($flashed) ? $flashed : null, is_string(session('telegram_link_expires_at')) ? session('telegram_link_expires_at') : null];
    }

    private function sectionFor(string $scope): string
    {
        return match ($scope) {
            'password' => 'security', default => $scope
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
