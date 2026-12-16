<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Services\AuthPolicy;
use App\Services\CanonicalAccount;
use App\Services\ProfileSecurity;
use App\Services\SeoConversionTracker;
use App\Services\TelegramAccountService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class SocialAuthController extends Controller
{
    public function redirectToGoogle(Request $request, ProfileSecurity $security): RedirectResponse
    {
        if (! $this->isGoogleConfigured()) {
            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('warning', 'Đăng nhập Google chưa được kích hoạt trên hệ thống.');
        }

        $this->applyGoogleConfig();

        if ($request->user()) {
            $challenge = $request->session()->get('profile.challenge');
            $reauth = is_array($challenge) && ($challenge['user'] ?? null) === $request->user()->id && ($challenge['provider'] ?? null) === 'google' && ($challenge['expires'] ?? 0) > now()->timestamp;
            if (! $reauth && (! $security->authorized($request, 'connections') || $request->user()->google_id)) {
                return redirect()->route('profile.edit', ['section' => 'connections'])->with('warning', 'Vui lòng xác minh danh tính trước khi liên kết Google.');
            }
            $request->session()->put('profile.google_flow', [
                'user' => $request->user()->id,
                'mode' => $reauth ? 'reauth' : 'link',
                'expires' => now()->addMinutes(5)->timestamp,
                'challenge' => $reauth ? $request->session()->pull('profile.challenge') : null,
            ]);

            return Socialite::driver('google')->with(['prompt' => 'select_account'])->redirect();
        }
        $request->session()->forget('profile.google_flow');

        return Socialite::driver('google')->redirect();
    }

    public function handleGoogleCallback(Request $request): RedirectResponse|Response
    {
        if (! $this->isGoogleConfigured()) {
            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('warning', 'Đăng nhập Google chưa được kích hoạt trên hệ thống.');
        }

        $this->applyGoogleConfig();
        $flow = $request->session()->pull('profile.google_flow');
        $challenge = $flow['challenge'] ?? null;

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (Throwable) {
            if ($challenge['popup'] ?? false) {
                return $this->googleResult($challenge['scope'], false);
            }

            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('error', 'Không thể xác thực với Google. Vui lòng thử lại.');
        }

        $googleId = trim((string) $googleUser->getId());
        $email = $googleUser->getEmail() ? strtolower(trim((string) $googleUser->getEmail())) : null;
        $name = trim((string) ($googleUser->getName() ?: $googleUser->getNickname() ?: 'Thành viên Google'));

        if ($googleId === '') {
            if ($challenge['popup'] ?? false) {
                return $this->googleResult($challenge['scope'], false);
            }

            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('error', 'Google không trả về mã định danh tài khoản hợp lệ.');
        }

        $raw = method_exists($googleUser, 'getRaw') ? $googleUser->getRaw() : [];
        $avatarUrl = User::validatedAvatarUrl($raw['picture'] ?? null, 'google');
        $verifiedEmail = ($raw['email_verified'] ?? $raw['verified_email'] ?? false) === true;
        // Case 1: Logged-in user linking Google from /profile
        if ($request->user() !== null) {
            $currentUser = $request->user()->fresh();
            $security = app(ProfileSecurity::class);
            if (! is_array($flow) || ($flow['user'] ?? null) !== $currentUser->id || ($flow['expires'] ?? 0) <= now()->timestamp) {
                return redirect()->route('profile.edit', ['section' => 'connections'])->with('error', 'Yêu cầu xác thực đã hết hạn.');
            }
            if ($flow['mode'] === 'reauth') {
                if (! is_array($challenge) || $challenge['user'] !== $currentUser->id || $challenge['provider'] !== 'google' || (in_array($challenge['scope'], ['bank', 'withdrawal'], true) && ! AppSetting::current()->verificationMethodEnabled('google')) || $challenge['expires'] <= now()->timestamp || $currentUser->google_id !== $googleId || (isset($challenge['identity']) && ! hash_equals($challenge['identity'], $security->fingerprint($currentUser)))) {
                    if ($challenge['popup'] ?? false) {
                        return $this->googleResult($challenge['scope'], false);
                    }

                    return redirect()->route('profile.edit', ['section' => 'security'])->with('error', 'Google không khớp với tài khoản đã liên kết.');
                }
                $request->session()->regenerate(true);
                if ($challenge['scope'] === 'withdrawal') {
                    $security->grantWithdrawal($request, $challenge['key'], $challenge['expires']);

                    return $this->googleResult('withdrawal', true);
                }
                $security->grant($request, $challenge['scope']);
                if ($challenge['popup'] ?? false) {
                    return $this->googleResult($challenge['scope'], true);
                }

                if ($challenge['scope'] === 'privacy') {
                    return redirect()->route('seo.privacy-center')->with('success', 'Đã xác minh danh tính.');
                }

                return redirect()->route('profile.edit', ['section' => match ($challenge['scope']) {
                    'password' => 'security',default => $challenge['scope']
                }])->with('success', 'Đã xác minh danh tính qua Google.');
            }
            if (! $security->authorized($request, 'connections') || $currentUser->google_id) {
                return redirect()->route('profile.edit', ['section' => 'connections'])->with('error', 'Không thể thay thế liên kết hiện tại.');
            }
            $linked = DB::transaction(function () use ($currentUser, $googleId, $avatarUrl, $email, $verifiedEmail): bool {
                $owner = User::query()->whereKey($currentUser->id)->lockForUpdate()->firstOrFail();
                CanonicalAccount::assertActive($owner);
                if ($owner->google_id || User::query()->where('google_id', $googleId)->exists()) {
                    return false;
                }
                $updates = ['google_id' => $googleId, 'google_avatar_url' => $avatarUrl];
                $shouldVerifyEmail = false;
                if ($owner->email === null && $verifiedEmail && $email !== null && ! User::query()->where('email', $email)->exists()) {
                    $updates['email'] = $email;
                    $shouldVerifyEmail = true;
                }
                $owner->update($updates);
                if ($shouldVerifyEmail) {
                    $owner->forceFill(['email_verified_at' => now()])->save();
                }

                return true;
            });
            $request->session()->forget('profile.reauth.connections');

            return redirect()->route('profile.edit', ['section' => 'connections'])->with($linked ? 'success' : 'error', $linked ? 'Đã liên kết Google.' : 'Google đã thuộc tài khoản khác.');
        }
        if ($flow) {
            return redirect()->route('login')->with('error', 'Phiên xác thực liên kết đã hết hạn.');
        }

        // Case 2: Guest login or auto-register via Google
        $user = User::query()->where('google_id', $googleId)->first();

        if ($user !== null && $user->merged_into_user_id !== null) {
            return redirect()->route('login')->with('error', 'Tài khoản này đã được hợp nhất. Vui lòng đăng nhập bằng tài khoản chính.');
        }

        if ($user === null && $email !== null && User::query()->where('email', $email)->exists()) {
            return redirect()->route('login')->with('error', 'Email đã có tài khoản. Hãy đăng nhập bằng phương thức hiện tại rồi liên kết Google.');
        }

        if ($user === null) {
            try {
                $user = User::query()->firstOrCreate(['google_id' => $googleId], [
                    'name' => $name,
                    'email' => $verifiedEmail ? $email : null,
                    'google_id' => $googleId,
                    'password' => null,
                ]);
                if ($user->wasRecentlyCreated && $verifiedEmail && $email !== null) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                }
            } catch (UniqueConstraintViolationException) {
                return redirect()->route('login')->with('error', 'Không thể tạo tài khoản Google. Hãy đăng nhập bằng phương thức hiện tại.');
            }
        }

        $user->update(['google_avatar_url' => $avatarUrl]);
        Auth::login($user, false);
        $request->session()->regenerate(true);

        if ($user->wasRecentlyCreated) {
            app(SeoConversionTracker::class)->capture($request, 'sign_up', $user->id);
        }
        // Ordinary Google sign-in always opens the converter. Reauthentication and
        // account linking above retain their explicitly requested destinations.
        $request->session()->forget('url.intended');

        return redirect()->route('converter.index')->with('success', 'Đăng nhập bằng Google thành công!');
    }

    /**
     * Verifies Telegram Login Widget HMAC-SHA256 callback and logs in / registers / links the user.
     */
    public function handleTelegramCallback(Request $request): RedirectResponse|Response
    {
        $botToken = AppSetting::current()->effectiveTelegramBotToken();
        if ($botToken === '') {
            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('warning', 'Đăng nhập Telegram chưa được cấu hình trên hệ thống.');
        }

        $payload = $request->only([
            'id',
            'first_name',
            'last_name',
            'username',
            'photo_url',
            'auth_date',
            'hash',
        ]);

        if ($request->isMethod('post')) {
            $pending = $request->session()->pull('auth.telegram_payload', []);
            if (! is_array($pending) || ! is_string($request->input('intent')) || ! isset($pending['intent'],$pending['payload']) || ! hash_equals($pending['intent'], $request->input('intent'))) {
                return redirect()->route('login')->with('error', 'Yêu cầu xác thực Telegram đã hết hạn. Vui lòng thử lại.');
            }
            $payload = $pending['payload'];
        }
        if (! $this->verifyTelegramWidgetHash($payload, $botToken)) {
            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('error', 'Xác thực Telegram không hợp lệ hoặc phiên đã hết hạn.');
        }

        if ($request->isMethod('get')) {
            if ($request->user()) {
                return redirect()->route('profile.edit', ['section' => 'connections']);
            }
            $intent = Str::random(48);
            $request->session()->put('auth.telegram_payload', ['intent' => $intent, 'payload' => $payload]);

            return response()->view('auth.telegram-confirm', [
                'appSetting' => AppSetting::current(),
                'name' => trim((string) ($payload['first_name'] ?? '').' '.(string) ($payload['last_name'] ?? '')),
                'username' => isset($payload['username']) && trim((string) $payload['username']) !== '' ? trim((string) $payload['username']) : null,
                'isAuthenticated' => false,
                'action' => route('auth.telegram.confirm'),
                'intent' => $intent,
            ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }

        $telegramId = (int) $payload['id'];
        $avatarUrl = User::validatedAvatarUrl($payload['photo_url'] ?? null, 'telegram');
        $telegramUsername = isset($payload['username']) && trim((string) $payload['username']) !== ''
            ? ltrim(trim((string) $payload['username']), '@')
            : null;
        $fullName = trim(implode(' ', array_filter([
            trim((string) ($payload['first_name'] ?? '')),
            trim((string) ($payload['last_name'] ?? '')),
        ])));
        $displayName = $fullName !== '' ? $fullName : ($telegramUsername ? '@'.$telegramUsername : "Telegram #{$telegramId}");

        // Authenticated linking uses an explicitly authorized Bot deep link.
        if ($request->user() !== null) {
            return redirect()->route('profile.edit', ['section' => 'connections'])->with('warning', 'Dùng liên kết Bot trong phần Tài khoản để kết nối Telegram.');
        }

        if (! Cache::add('telegram-widget:'.hash('sha256', strtolower((string) $payload['hash'])), true, now()->addMinutes(6))) {
            return redirect()->route('login')->with('error', 'Yêu cầu Telegram đã được sử dụng.');
        }
        // All Telegram entry points resolve the same canonical user.
        $user = app(TelegramAccountService::class)->resolve(
            $telegramId,
            $telegramUsername !== null ? mb_substr($telegramUsername, 0, 64) : null,
            mb_substr($displayName, 0, 255),
        );

        if ($user->fresh()?->merged_into_user_id !== null) {
            return redirect()->route('login')->with('error', 'Tài khoản này đã được hợp nhất. Vui lòng đăng nhập bằng tài khoản chính.');
        }

        $user->update(['telegram_avatar_url' => $avatarUrl]);
        Auth::login($user, false);
        $request->session()->regenerate(true);

        if ($user->wasRecentlyCreated) {
            app(SeoConversionTracker::class)->capture($request, 'sign_up', $user->id);
        }

        return redirect(AuthPolicy::intended($request))->with('success', 'Đăng nhập bằng Telegram thành công!');
    }

    /**
     * Consumes a 10-minute single-use Telegram /web magic-login token.
     */
    public function handleTelegramMagicLogin(Request $request, string $token): RedirectResponse|Response
    {
        $record = TelegramLinkToken::findValid($token, TelegramLinkToken::PURPOSE_MAGIC_LOGIN);

        if ($request->isMethod('get') && $record?->user) {
            if ($record->user->merged_into_user_id !== null) {
                return redirect()
                    ->route('login')
                    ->with('error', 'Không tìm thấy tài khoản tương ứng với liên kết này.');
            }
            if ($request->user() && $record->user_id !== $request->user()->id) {
                return redirect()->route('profile.edit')->with('error', 'Đăng xuất trước khi chuyển tài khoản.');
            }

            return response()->view('auth.telegram-confirm', [
                'appSetting' => AppSetting::current(),
                'name' => $record->user->name,
                'username' => $record->user->telegram_username,
                'isAuthenticated' => $request->user() !== null,
                'action' => route('auth.telegram.magic.confirm', ['token' => $token, 'to' => in_array($request->query('to'), ['wallet', 'orders'], true) ? $request->query('to') : null]),
            ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }

        $challenge = $request->session()->get('profile.challenge');
        if ($request->user() && is_array($challenge) && ($challenge['provider'] ?? null) === 'telegram') {
            if (! $record || $record->user_id !== $request->user()->id || $challenge['user'] !== $request->user()->id || $challenge['expires'] <= now()->timestamp || $record->created_at?->timestamp < $challenge['created'] || ! $request->user()->telegram_id || ! $record->consume()) {
                return redirect()->route('profile.edit', ['section' => 'security'])->with('error', 'Yêu cầu xác minh Telegram không hợp lệ. Hãy tạo link /web mới.');
            }
            $request->session()->forget('profile.challenge');
            $request->session()->regenerate(true);
            app(ProfileSecurity::class)->grant($request, $challenge['scope']);

            if ($challenge['scope'] === 'privacy') {
                return redirect()->route('seo.privacy-center')->with('success', 'Đã xác minh danh tính.');
            }

            return redirect()->route('profile.edit', ['section' => match ($challenge['scope']) {
                'password' => 'security',default => $challenge['scope']
            }])->with('success', 'Đã xác minh danh tính qua Telegram.');
        }
        if ($request->user() && $record && $record->user_id !== $request->user()->id) {
            return redirect()->route('profile.edit')->with('error', 'Đăng xuất trước khi chuyển sang tài khoản khác.');
        }
        if ($record === null || ! $record->consume()) {
            return redirect()
                ->route('login')
                ->with('error', 'Liên kết đăng nhập nhanh đã hết hạn hoặc đã được sử dụng. Hãy gõ /web trong Bot Telegram để lấy link mới.');
        }

        $user = $record->user;
        if ($user === null || $user->fresh()?->merged_into_user_id !== null) {
            return redirect()
                ->route('login')
                ->with('error', 'Không tìm thấy tài khoản tương ứng với liên kết này.');
        }

        Auth::login($user, false);
        $request->session()->regenerate(true);

        $destination = $request->query('to') === 'wallet'
            ? route('wallet.index')
            : ($request->query('to') === 'orders' ? route('orders.index') : AuthPolicy::intended($request));

        return redirect($destination)
            ->with('success', 'Đăng nhập nhanh từ Bot Telegram thành công!');
    }

    /**
     * Official Telegram Login Widget HMAC-SHA256 verification.
     *
     * @param  array<string, mixed>  $data
     */
    public function verifyTelegramWidgetHash(array $data, string $botToken): bool
    {
        foreach ($data as $value) {
            if (! is_scalar($value) && $value !== null) {
                return false;
            }
        }
        $hash = strtolower(trim((string) ($data['hash'] ?? '')));
        $telegramId = (string) ($data['id'] ?? '');
        $authDate = (int) ($data['auth_date'] ?? 0);

        if ($hash === '' || ! ctype_digit($telegramId) || (int) $telegramId <= 0 || $authDate <= 0) {
            return false;
        }

        // Reject expired or future payloads before consuming the canonical HMAC.
        if ($authDate > time() + 30 || time() - $authDate > 300) {
            return false;
        }

        $checkPairs = [];
        foreach ($data as $key => $value) {
            if ($key === 'hash' || $value === null || $value === '') {
                continue;
            }
            $checkPairs[$key] = (string) $value;
        }

        ksort($checkPairs);

        $lines = [];
        foreach ($checkPairs as $key => $value) {
            $lines[] = "{$key}={$value}";
        }

        $dataCheckString = implode("\n", $lines);
        $secretKey = hash('sha256', $botToken, true);
        $expectedHash = hash_hmac('sha256', $dataCheckString, $secretKey);

        return hash_equals($expectedHash, $hash);
    }

    private function googleResult(string $scope, bool $verified): Response
    {
        return response()->view('auth.google-verified', [
            'appSetting' => AppSetting::current(),
            'scope' => $scope,
            'verified' => $verified,
        ])
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function isGoogleConfigured(): bool
    {
        return AppSetting::current()->isGoogleConfigured();
    }

    private function applyGoogleConfig(): void
    {
        $settings = AppSetting::current();

        config([
            'services.google.client_id' => $settings->effectiveGoogleClientId(),
            'services.google.client_secret' => $settings->effectiveGoogleClientSecret(),
            'services.google.redirect' => $settings->effectiveGoogleRedirectUri(),
        ]);
    }
}
