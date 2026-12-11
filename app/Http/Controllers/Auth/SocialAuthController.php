<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Services\SeoConversionTracker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class SocialAuthController extends Controller
{
    public function redirectToGoogle(): RedirectResponse
    {
        if (! $this->isGoogleConfigured()) {
            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('warning', 'Đăng nhập Google chưa được kích hoạt trên hệ thống.');
        }

        $this->applyGoogleConfig();

        return Socialite::driver('google')->redirect();
    }

    public function handleGoogleCallback(Request $request): RedirectResponse
    {
        if (! $this->isGoogleConfigured()) {
            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('warning', 'Đăng nhập Google chưa được kích hoạt trên hệ thống.');
        }

        $this->applyGoogleConfig();

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (Throwable) {
            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('error', 'Không thể xác thực với Google. Vui lòng thử lại.');
        }

        $googleId = trim((string) $googleUser->getId());
        $email = $googleUser->getEmail() ? strtolower(trim((string) $googleUser->getEmail())) : null;
        $name = trim((string) ($googleUser->getName() ?: $googleUser->getNickname() ?: 'Thành viên Google'));

        if ($googleId === '') {
            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('error', 'Google không trả về mã định danh tài khoản hợp lệ.');
        }

        // Case 1: Logged-in user linking Google from /profile
        if ($request->user() !== null) {
            $currentUser = $request->user();
            $existingOwner = User::query()
                ->where('google_id', $googleId)
                ->whereKeyNot($currentUser->id)
                ->exists();

            if ($existingOwner) {
                return redirect()
                    ->route('profile.edit')
                    ->with('error', 'Tài khoản Google này đã được liên kết với một thành viên khác.');
            }

            $updates = ['google_id' => $googleId];
            if ($currentUser->email === null && $email !== null && ! User::query()->where('email', $email)->exists()) {
                $updates['email'] = $email;
                $updates['email_verified_at'] = now();
            }

            $currentUser->update($updates);

            return redirect()
                ->route('profile.edit')
                ->with('success', 'Đã liên kết tài khoản Google thành công!');
        }

        // Case 2: Guest login or auto-register via Google
        $user = User::query()->where('google_id', $googleId)->first();

        if ($user === null && $email !== null) {
            $user = User::query()->where('email', $email)->first();
            if ($user !== null) {
                $user->update(['google_id' => $googleId]);
            }
        }

        if ($user === null) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'google_id' => $googleId,
                'password' => null,
            ]);
            if ($email !== null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }
        }

        Auth::login($user, true);
        $request->session()->regenerate();
        if ($user->wasRecentlyCreated) {
            app(SeoConversionTracker::class)->capture($request, 'sign_up', $user->id);
        }

        return redirect()
            ->intended(route('converter.index'))
            ->with('success', 'Đăng nhập bằng Google thành công!');
    }

    /**
     * Verifies Telegram Login Widget HMAC-SHA256 callback and logs in / registers / links the user.
     */
    public function handleTelegramCallback(Request $request): RedirectResponse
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

        if (! $this->verifyTelegramWidgetHash($payload, $botToken)) {
            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('error', 'Xác thực Telegram không hợp lệ hoặc phiên đã hết hạn.');
        }

        $telegramId = (int) $payload['id'];
        $telegramUsername = isset($payload['username']) && trim((string) $payload['username']) !== ''
            ? ltrim(trim((string) $payload['username']), '@')
            : null;
        $fullName = trim(implode(' ', array_filter([
            trim((string) ($payload['first_name'] ?? '')),
            trim((string) ($payload['last_name'] ?? '')),
        ])));
        $displayName = $fullName !== '' ? $fullName : ($telegramUsername ? '@'.$telegramUsername : "Telegram #{$telegramId}");

        // Case 1: Logged-in user linking Telegram from /profile
        if ($request->user() !== null) {
            $currentUser = $request->user();
            $existingOwner = User::query()
                ->where('telegram_id', $telegramId)
                ->whereKeyNot($currentUser->id)
                ->exists();

            if ($existingOwner) {
                return redirect()
                    ->route('profile.edit')
                    ->with('error', 'Tài khoản Telegram này đã được liên kết với một thành viên khác.');
            }

            $currentUser->update([
                'telegram_id' => $telegramId,
                'telegram_username' => $telegramUsername,
            ]);

            return redirect()
                ->route('profile.edit')
                ->with('success', 'Đã liên kết tài khoản Telegram thành công!');
        }

        // Case 2: Guest login or create Telegram-first user
        $user = User::query()->where('telegram_id', $telegramId)->first();

        if ($user === null) {
            $user = User::create([
                'name' => $displayName,
                'email' => null,
                'password' => null,
                'telegram_id' => $telegramId,
                'telegram_username' => $telegramUsername,
            ]);
        } elseif ($telegramUsername !== null && $user->telegram_username !== $telegramUsername) {
            $user->update(['telegram_username' => $telegramUsername]);
        }

        Auth::login($user, true);
        $request->session()->regenerate();
        if ($user->wasRecentlyCreated) {
            app(SeoConversionTracker::class)->capture($request, 'sign_up', $user->id);
        }

        return redirect()
            ->intended(route('converter.index'))
            ->with('success', 'Đăng nhập bằng Telegram thành công!');
    }

    /**
     * Consumes a 10-minute single-use Telegram /web magic-login token.
     */
    public function handleTelegramMagicLogin(Request $request, string $token): RedirectResponse
    {
        $record = TelegramLinkToken::findValid($token, TelegramLinkToken::PURPOSE_MAGIC_LOGIN);

        if ($record === null || ! $record->consume()) {
            return redirect()
                ->route('login')
                ->with('error', 'Liên kết đăng nhập nhanh đã hết hạn hoặc đã được sử dụng. Hãy gõ /web trong Bot Telegram để lấy link mới.');
        }

        $user = $record->user;
        if ($user === null) {
            return redirect()
                ->route('login')
                ->with('error', 'Không tìm thấy tài khoản tương ứng với liên kết này.');
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        $destination = $request->query('to') === 'wallet'
            ? route('wallet.index')
            : ($request->query('to') === 'orders' ? route('orders.index') : route('converter.index'));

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
        $hash = strtolower(trim((string) ($data['hash'] ?? '')));
        $telegramId = (string) ($data['id'] ?? '');
        $authDate = (int) ($data['auth_date'] ?? 0);

        if ($hash === '' || ! ctype_digit($telegramId) || (int) $telegramId <= 0 || $authDate <= 0) {
            return false;
        }

        // Reject auth payloads older than 24 hours (or far in the future) to prevent replay.
        if (abs(time() - $authDate) > 86400) {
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
