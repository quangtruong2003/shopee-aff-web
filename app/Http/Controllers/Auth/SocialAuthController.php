<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\LegalDocument;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\AdminAuditLogService;
use App\Services\AuthPolicy;
use App\Services\ProfileSecurity;
use App\Services\ReferralService;
use App\Services\SeoConversionTracker;
use App\Services\WalletService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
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
        $googleErrorRedirect = static function (string $message) use ($challenge): RedirectResponse {
            if (Auth::check() && ($challenge['scope'] ?? null) === 'privacy') {
                return redirect()->route('seo.privacy-center')->with('error', $message);
            }

            if (Auth::check() && is_array($challenge)) {
                return redirect()->route('profile.edit', ['section' => 'security'])->with('error', $message);
            }

            return redirect()
                ->route(Auth::check() ? 'profile.edit' : 'login')
                ->with('error', $message);
        };

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (Throwable) {
            if ($challenge['popup'] ?? false) {
                return $this->googleResult($challenge['scope'], false);
            }

            return $googleErrorRedirect('Không thể xác thực với Google. Vui lòng thử lại.');
        }

        $googleId = trim((string) $googleUser->getId());
        $email = $googleUser->getEmail() ? strtolower(trim((string) $googleUser->getEmail())) : null;
        $name = trim((string) ($googleUser->getName() ?: $googleUser->getNickname() ?: 'Thành viên Google'));

        if ($googleId === '') {
            if ($challenge['popup'] ?? false) {
                return $this->googleResult($challenge['scope'], false);
            }

            return $googleErrorRedirect('Google không trả về mã định danh tài khoản hợp lệ.');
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

                    return $googleErrorRedirect('Google không khớp với tài khoản đã liên kết.');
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
                if ($owner->google_id || User::query()->where('google_id', $googleId)->exists()) {
                    return false;
                }
                $ownsEmail = $owner->email === null
                    || ($owner->email_verified_at !== null && $owner->email !== null)
                    || ($verifiedEmail && $email !== null && strcasecmp((string) $owner->email, $email) === 0);
                if (! $ownsEmail) {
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

            return redirect()->route('profile.edit', ['section' => 'connections'])->with($linked ? 'success' : 'error', $linked ? 'Đã liên kết Google.' : 'Không thể liên kết Google với tài khoản này. Vui lòng xác minh email tài khoản trước.');
        }
        if ($flow) {
            return redirect()->route('login')->with('error', 'Phiên xác thực liên kết đã hết hạn.');
        }

        // Case 2: Guest login or auto-register via Google
        $user = User::query()->where('google_id', $googleId)->first();
        $wasRecentlyCreated = false;

        if ($user === null && $email !== null) {
            $existing = User::query()->where('email', $email)->first();
            if ($existing !== null) {
                // A verified Google email matching the account email proves ownership of an
                // unverified local account created by someone else — even if that person linked
                // their own Google ID first. Claim it and remove all unproven state.
                $canClaim = $verifiedEmail
                    && ! $existing->is_admin
                    && $existing->email_verified_at === null
                    && $existing->email !== null
                    && strcasecmp((string) $existing->email, $email) === 0;
                if (! $canClaim) {
                    return redirect()->route('login')->with('error', 'Email đã có tài khoản. Hãy đăng nhập bằng phương thức hiện tại rồi liên kết Google.');
                }
                $user = $this->claimUnverifiedGoogleAccount($existing, $googleId, $avatarUrl, $email, $verifiedEmail);
                if ($user === null) {
                    return redirect()->route('login')->with('error', 'Email đã có tài khoản. Hãy đăng nhập bằng phương thức hiện tại rồi liên kết Google.');
                }
            }
        }

        if ($user === null) {
            try {
                $user = DB::transaction(function () use ($googleId, $name, $email, $verifiedEmail, &$wasRecentlyCreated): User {
                    $created = User::query()->firstOrCreate(['google_id' => $googleId], [
                        'name' => $name,
                        'email' => $verifiedEmail ? $email : null,
                        'google_id' => $googleId,
                        'password' => null,
                    ]);
                    $wasRecentlyCreated = $created->wasRecentlyCreated;
                    if ($created->wasRecentlyCreated) {
                        if ($verifiedEmail && $email !== null) {
                            $created->forceFill(['email_verified_at' => now()])->save();
                        }
                        $this->recordLegalAcceptance($created);
                    } elseif ($created->legal_registration_pending) {
                        $this->recordLegalAcceptance($created);
                    }

                    return $created;
                });
            } catch (UniqueConstraintViolationException) {
                return redirect()->route('login')->with('error', 'Không thể tạo tài khoản Google. Hãy đăng nhập bằng phương thức hiện tại.');
            } catch (HttpExceptionInterface|ModelNotFoundException) {
                return redirect()->route('login')->with('error', 'Chưa thể ghi nhận chấp thuận điều khoản. Vui lòng tải lại trang và thử lại.');
            }
        }

        try {
            $user = $this->consumePendingAcceptance($user, $wasRecentlyCreated);
        } catch (HttpExceptionInterface|ModelNotFoundException) {
            return redirect()->route('login')->with('error', 'Chưa thể ghi nhận chấp thuận điều khoản. Vui lòng tải lại trang và thử lại.');
        }
        $user->update(['google_avatar_url' => $avatarUrl]);
        Auth::login($user, false);
        $request->session()->regenerate(true);
        $request->session()->put('auth_epoch', (int) $user->session_epoch);

        if ($wasRecentlyCreated) {
            app(ReferralService::class)->bindOnSignup($user, null, $request, 'google');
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
        // Case 2: Guest login or create Telegram-first user
        $user = User::query()->where('telegram_id', $telegramId)->first();
        $wasRecentlyCreated = false;

        if ($user === null) {
            try {
                $user = DB::transaction(function () use ($telegramId, $displayName, $telegramUsername, &$wasRecentlyCreated): User {
                    $created = User::query()->firstOrCreate(['telegram_id' => $telegramId], [
                        'name' => $displayName,
                        'email' => null,
                        'password' => null,
                        'telegram_id' => $telegramId,
                        'telegram_username' => $telegramUsername,
                    ]);
                    $wasRecentlyCreated = $created->wasRecentlyCreated;
                    if ($created->wasRecentlyCreated || $created->legal_registration_pending) {
                        $this->recordLegalAcceptance($created);
                    }

                    return $created;
                });
            } catch (UniqueConstraintViolationException) {
                return redirect()->route('login')->with('error', 'Không thể tạo tài khoản Telegram. Hãy thử lại.');
            } catch (HttpExceptionInterface|ModelNotFoundException) {
                return redirect()->route('login')->with('error', 'Chưa thể ghi nhận chấp thuận điều khoản. Vui lòng tải lại trang và thử lại.');
            }
        } elseif ($telegramUsername !== null && $user->telegram_username !== $telegramUsername) {
            $user->update(['telegram_username' => $telegramUsername]);
        }

        try {
            $user = $this->consumePendingAcceptance($user, $wasRecentlyCreated);
        } catch (HttpExceptionInterface|ModelNotFoundException) {
            return redirect()->route('login')->with('error', 'Chưa thể ghi nhận chấp thuận điều khoản. Vui lòng tải lại trang và thử lại.');
        }
        $user->update(['telegram_avatar_url' => $avatarUrl]);
        Auth::login($user, false);
        $request->session()->regenerate(true);
        $request->session()->put('auth_epoch', (int) $user->session_epoch);

        if ($wasRecentlyCreated) {
            app(ReferralService::class)->bindOnSignup($user, null, $request, 'telegram');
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
        if ($user === null) {
            return redirect()
                ->route('login')
                ->with('error', 'Không tìm thấy tài khoản tương ứng với liên kết này.');
        }

        Auth::login($user, false);
        $request->session()->regenerate(true);
        $request->session()->put('auth_epoch', (int) $user->session_epoch);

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

    private function claimUnverifiedGoogleAccount(User $existing, string $googleId, ?string $avatarUrl, string $email, bool $verifiedEmail): ?User
    {
        return DB::transaction(function () use ($existing, $googleId, $avatarUrl, $email, $verifiedEmail): ?User {
            $user = User::query()->whereKey($existing->id)->lockForUpdate()->first();
            if ($user === null
                || $user->is_admin
                || $user->email_verified_at !== null
                || ! $verifiedEmail
                || $user->email === null
                || strcasecmp((string) $user->email, $email) !== 0) {
                return null;
            }
            if (User::query()->where('google_id', $googleId)->where('id', '!=', $user->id)->exists()) {
                return null;
            }

            $oldValues = [
                'google_id' => $user->google_id,
                'telegram_id' => $user->telegram_id,
                'bank_code' => $user->bank_code,
                'referred_by_user_id' => $user->referred_by_user_id,
                'referral_tier' => $user->referral_tier,
                'legal_registration_pending' => (bool) $user->legal_registration_pending,
                'session_epoch' => (int) $user->session_epoch,
            ];
            $pendingWithdrawals = Withdrawal::query()
                ->where('user_id', $user->id)
                ->where('status', Withdrawal::STATUS_PENDING)
                ->lockForUpdate()
                ->get();
            $commissions = ReferralCommission::query()
                ->where(function ($query) use ($user): void {
                    $query->where('referred_user_id', $user->id)->orWhere('referrer_id', $user->id);
                })
                ->where('status', '!=', ReferralCommission::STATUS_REVERSED)
                ->lockForUpdate()
                ->get();
            $hadBank = $user->hasBankInfo();
            $convertedLinkCount = ConvertedLink::query()->where('user_id', $user->id)->count();
            $legalAcceptanceCount = DB::table('legal_acceptances')->where('user_id', $user->id)->count();

            $newEpoch = (int) $user->session_epoch + 1;
            $user->forceFill([
                'google_id' => $googleId,
                'google_avatar_url' => $avatarUrl,
                'email_verified_at' => now(),
                'telegram_id' => null,
                'telegram_username' => null,
                'telegram_avatar_url' => null,
                'password' => null,
                'remember_token' => Str::random(60),
                'session_epoch' => $newEpoch,
                'bank_code' => null,
                'bank_account_number' => null,
                'bank_account_name' => null,
                'bank_account_hash' => null,
                'referred_by_user_id' => null,
                'referral_tier' => 'bronze',
                'referral_frozen' => false,
                'referral_frozen_reason' => null,
                'referral_frozen_at' => null,
                'attribution_code' => 'a'.bin2hex(random_bytes(16)),
                'legal_registration_pending' => false,
            ])->save();
            $user->telegramLinkTokens()->whereNull('used_at')->update(['used_at' => now()]);

            foreach ($pendingWithdrawals as $withdrawal) {
                app(WalletService::class)->rejectWithdrawal(
                    $withdrawal->fresh(),
                    $user,
                    'Hủy lệnh rút tiền chưa xác minh sau khi chủ email xác minh Google.',
                );
            }
            foreach ($commissions as $commission) {
                app(ReferralService::class)->reverseCommissionByAdmin(
                    $commission->fresh(),
                    $user,
                    'Thu hồi hoa hồng sau khi chủ tài khoản xác minh email Google.',
                );
            }
            Referral::query()->where(function ($query) use ($user): void {
                $query->where('referred_user_id', $user->id)->orWhere('referrer_id', $user->id);
            })->delete();
            DB::table('referral_clicks')->where('referrer_id', $user->id)->delete();
            ConvertedLink::query()->where('user_id', $user->id)->delete();
            DB::table('legal_acceptances')->where('user_id', $user->id)->delete();
            $this->recordLegalAcceptance($user);

            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))
                    ->table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->delete();
            }
            if ($user->email !== null) {
                DB::table(config('auth.passwords.users.table', 'password_reset_tokens'))
                    ->where('email', $user->email)
                    ->delete();
            }

            app(AdminAuditLogService::class)->record(
                action: 'auth.google_claim',
                admin: null,
                subject: $user,
                oldValues: $oldValues,
                newValues: [
                    'google_id' => $googleId,
                    'session_epoch' => $newEpoch,
                    'bank_cleared' => $hadBank,
                    'pending_withdrawals_cancelled' => $pendingWithdrawals->count(),
                    'referral_commissions_reversed' => $commissions->count(),
                    'referrals_cleared' => true,
                    'converted_links_deleted' => $convertedLinkCount,
                    'legal_acceptances_cleared' => $legalAcceptanceCount,
                ],
                reason: 'Xác minh email Google và thu hồi các dữ liệu chưa được xác minh.',
            );

            return $user;
        });
    }

    private function recordLegalAcceptance(User $user): void
    {
        LegalDocument::recordAcceptance($user, LegalDocument::current('terms')->id);
        if ($user->legal_registration_pending) {
            $user->forceFill(['legal_registration_pending' => false])->save();
        }
    }

    private function consumePendingAcceptance(User $user, bool $wasRecentlyCreated): User
    {
        if ($wasRecentlyCreated || ! $user->legal_registration_pending) {
            return $user;
        }

        DB::transaction(function () use ($user): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if ($locked !== null && $locked->legal_registration_pending) {
                $this->recordLegalAcceptance($locked);
            }
        });

        return $user->refresh();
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
