<?php

namespace App\Http\Controllers;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\AccountMergeService;
use App\Services\CanonicalAccount;
use App\Services\MemberNotificationOutbox;
use App\Services\MiniAppSecurityCode;
use App\Services\ProfileSecurity;
use App\Services\TelegramRuntime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountMergeController extends Controller
{
    public function __construct(private AccountMergeService $merges) {}

    public function show(Request $request): Response
    {
        $this->enabled();
        $user = $request->user();

        return response()->view('profile.merge-account', ['user' => $user, 'reauth' => app(ProfileSecurity::class)->hasGrant($request, 'connections')])
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function googleReauth(Request $request): RedirectResponse
    {
        $this->enabled();
        $user = $request->user()->fresh();
        abort_unless($user->google_id && ! $user->is_admin && AppSetting::current()->isGoogleConfigured(), 403);
        $request->session()->put('profile.challenge', [
            'user' => $user->id, 'scope' => 'connections', 'provider' => 'google', 'created' => now()->timestamp,
            'expires' => now()->addMinutes(5)->timestamp, 'identity' => app(ProfileSecurity::class)->fingerprint($user),
        ]);

        return redirect()->route('auth.google.redirect');
    }

    public function start(Request $request): JsonResponse
    {
        $this->enabled();
        abort_if($request->user()->is_admin, 403);
        $security = app(ProfileSecurity::class);
        if ($request->filled('current_password')) {
            $data = $request->validate(['current_password' => ['required', 'string', 'max:4096']]);
            $security->verifyPassword($request, 'connections', $data['current_password']);
        }
        abort_unless($security->hasGrant($request, 'connections'), 403, 'Cần xác minh lại tài khoản website.');

        return $this->json([...$this->merges->start($request->user(), $this->webSession($request)), 'csrf' => $request->session()->token()]);
    }

    public function webStatus(Request $request, string $id): JsonResponse
    {
        $this->enabled();

        return $this->json($this->merges->webStatus($request->user(), $id, $this->webSession($request)));
    }

    public function confirm(Request $request, string $id): JsonResponse
    {
        $this->enabled();
        $request->validate(['confirmed' => ['accepted']]);
        $result = $this->merges->confirm($request->user(), $id, $this->webSession($request));
        if ($result['status'] === 'completed') {
            if (isset($result['telegram_id']) && ! MemberNotificationOutbox::configured()) {
                try {
                    SendTelegramMessageJob::dispatch($result['telegram_id'], 'Đã hợp nhất tài khoản. Số dư và link cũ được giữ lại. Vui lòng mở lại Mini App.');
                } catch (\Throwable $e) {
                    Log::warning('Account merge notification failed', ['exception_class' => $e::class]);
                }
            }
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            unset($result['telegram_id']);
        }

        return $this->json($result);
    }

    public function claim(Request $request): JsonResponse
    {
        $this->enabled();
        $data = $request->validate(['merge_code' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/D']]);

        return $this->json($this->merges->claim($this->miniUser($request), $data['merge_code'], MiniAppSecurityCode::sessionHash($request), (int) $request->attributes->get('telegram_mini_session_id')));
    }

    public function sourceConfirm(Request $request, string $id): JsonResponse
    {
        $this->enabled();
        $request->validate(['confirmed' => ['accepted']]);

        return $this->json($this->merges->sourceConfirm($this->miniUser($request), $id, MiniAppSecurityCode::sessionHash($request), (int) $request->attributes->get('telegram_mini_session_id')));
    }

    public function webCancel(Request $request, string $id): JsonResponse
    {
        $this->enabled();
        $this->merges->cancel($request->user(), $id, $this->webSession($request), false);

        return $this->json(['status' => 'cancelled']);
    }

    public function miniCancel(Request $request, string $id): JsonResponse
    {
        $this->enabled();
        $this->merges->cancel($this->miniUser($request), $id, MiniAppSecurityCode::sessionHash($request), true);

        return $this->json(['status' => 'cancelled']);
    }

    public function sessions(Request $request): JsonResponse
    {
        $user = $this->miniUser($request)->fresh();
        abort_if($user === null || $user->merged_into_user_id !== null, 401);
        $current = (int) $request->attributes->get('telegram_mini_session_id');
        $sessions = DB::table('telegram_mini_app_sessions')
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'created_at', 'expires_at'])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'current' => (int) $row->id === $current,
                'created_at' => Carbon::parse($row->created_at)->toIso8601String(),
                'expires_at' => Carbon::parse($row->expires_at)->toIso8601String(),
            ])
            ->values();

        $webSessions = [];
        $sessionTable = (string) config('session.table', 'sessions');
        if (config('session.driver') === 'database' && Schema::connection(config('session.connection'))->hasTable($sessionTable)) {
            $cutoff = now()->subMinutes((int) config('session.lifetime', 120))->timestamp;
            $webSessions = DB::connection(config('session.connection'))
                ->table($sessionTable)
                ->where('user_id', $user->id)
                ->where('last_activity', '>=', $cutoff)
                ->orderByDesc('last_activity')
                ->limit(50)
                ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
                ->map(fn ($row): array => [
                    'hash' => $this->webSessionRowHash($user->id, (string) $row->id),
                    'ip_masked' => $this->maskIp(is_string($row->ip_address) ? $row->ip_address : null),
                    'user_agent' => mb_substr(trim((string) ($row->user_agent ?? '')), 0, 120),
                    'last_active_at' => Carbon::createFromTimestamp((int) $row->last_activity)->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        $security = app(ProfileSecurity::class);

        return $this->json([
            'sessions' => $sessions,
            'web_sessions' => $webSessions,
            'connections' => [
                'telegram' => (bool) $user->telegram_id,
                'google' => (bool) $user->google_id,
            ],
            'can_unlink_telegram' => (bool) $user->telegram_id && $security->canUnlink($user, 'telegram'),
            'can_unlink_google' => (bool) $user->google_id && $security->canUnlink($user, 'google'),
            'email_verified' => (bool) ($user->email && $user->email_verified_at),
        ]);
    }

    public function revokeSession(Request $request, int $id): JsonResponse
    {
        $user = $this->miniUser($request);
        $updated = DB::table('telegram_mini_app_sessions')->where('user_id', $user->id)->where('id', $id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        abort_unless($updated === 1, 404);

        return $this->json(['revoked' => true]);
    }

    public function revokeWebSession(Request $request, string $hash): JsonResponse
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $hash) === 1, 404);
        $user = $this->miniUser($request)->fresh();
        abort_if($user === null || $user->merged_into_user_id !== null, 401);

        $sessionTable = (string) config('session.table', 'sessions');
        if (config('session.driver') !== 'database' || ! Schema::connection(config('session.connection'))->hasTable($sessionTable)) {
            abort(404);
        }

        $deleted = DB::transaction(function () use ($user, $hash, $sessionTable): bool {
            $locked = User::query()->whereKey($user->id)->whereNull('merged_into_user_id')->lockForUpdate()->firstOrFail();
            $rows = DB::connection(config('session.connection'))
                ->table($sessionTable)
                ->where('user_id', $locked->id)
                ->get(['id']);

            $matchedId = null;
            foreach ($rows as $row) {
                if (hash_equals($this->webSessionRowHash($locked->id, (string) $row->id), $hash)) {
                    $matchedId = (string) $row->id;
                    break;
                }
            }

            if ($matchedId === null) {
                return false;
            }

            DB::connection(config('session.connection'))
                ->table($sessionTable)
                ->where('user_id', $locked->id)
                ->where('id', $matchedId)
                ->delete();

            $locked->forceFill(['remember_token' => Str::random(60)])->save();

            return true;
        }, 3);

        abort_unless($deleted, 404);

        return $this->json(['revoked' => true]);
    }

    public function revokeAll(Request $request): JsonResponse
    {
        $user = $this->miniUser($request);
        DB::transaction(function () use ($user): void {
            $locked = User::query()->whereKey($user->id)->whereNull('merged_into_user_id')->lockForUpdate()->firstOrFail();
            DB::table('telegram_mini_app_sessions')->where('user_id', $locked->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            DB::table('telegram_link_tokens')->where('user_id', $locked->id)->whereNull('used_at')->update(['used_at' => now()]);
            DB::table('mini_app_security_codes')->where('user_id', $locked->id)->delete();
            DB::table('withdrawal_otp_challenges')->where('user_id', $locked->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            DB::table('telegram_conversations')->where('user_id', $locked->id)->delete();
            $sessionTable = (string) config('session.table', 'sessions');
            if (config('session.driver') === 'database' && Schema::connection(config('session.connection'))->hasTable($sessionTable)) {
                DB::connection(config('session.connection'))->table($sessionTable)->where('user_id', $locked->id)->delete();
            }
            $locked->forceFill(['remember_token' => Str::random(60)])->save();
        }, 3);

        return $this->json(['revoked' => true]);
    }

    public function sendUnlinkOtp(Request $request, string $provider): JsonResponse
    {
        abort_unless(in_array($provider, ['telegram', 'google'], true), 404);
        $user = $this->miniUser($request)->fresh();
        abort_if($user === null || $user->merged_into_user_id !== null, 401);
        abort_unless($user->email && $user->email_verified_at, 403, 'Cần xác minh email trước khi hủy liên kết.');
        $linked = $provider === 'google' ? (bool) $user->google_id : (bool) $user->telegram_id;
        if (! $linked || ! app(ProfileSecurity::class)->canUnlink($user, $provider)) {
            throw ValidationException::withMessages(['connection' => 'Cần giữ ít nhất một phương thức đăng nhập đã xác minh.']);
        }

        return $this->json(app(MiniAppSecurityCode::class)->issue($request, $user, 'unlink', (string) $user->email, ['provider' => $provider]));
    }

    public function unlinkConnection(Request $request, string $provider): JsonResponse
    {
        abort_unless(in_array($provider, ['telegram', 'google'], true), 404);
        $data = $request->validate([
            'confirmed' => ['accepted'],
            'challenge' => ['required', 'uuid'],
            'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
        ]);

        $miniUser = $this->miniUser($request);
        $ok = DB::transaction(function () use ($request, $miniUser, $provider, $data): bool {
            $locked = User::query()->whereKey($miniUser->id)->whereNull('merged_into_user_id')->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($locked);
            abort_unless($locked->email && $locked->email_verified_at, 403, 'Cần xác minh email trước khi hủy liên kết.');
            $linked = $provider === 'google' ? (bool) $locked->google_id : (bool) $locked->telegram_id;
            if (! $linked || ! app(ProfileSecurity::class)->canUnlink($locked, $provider)) {
                throw ValidationException::withMessages(['connection' => 'Cần giữ ít nhất một phương thức đăng nhập đã xác minh.']);
            }
            if (! app(MiniAppSecurityCode::class)->consume($request, $locked, 'unlink', (string) $locked->email, ['provider' => $provider], $data['challenge'], $data['otp'])) {
                return false;
            }

            $updates = $provider === 'google'
                ? ['google_id' => null, 'google_avatar_url' => null]
                : ['telegram_id' => null, 'telegram_username' => null, 'telegram_avatar_url' => null];
            $locked->forceFill([...$updates, 'remember_token' => Str::random(60)])->save();

            DB::table('telegram_mini_app_sessions')->where('user_id', $locked->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $sessionTable = (string) config('session.table', 'sessions');
            if (config('session.driver') === 'database' && Schema::connection(config('session.connection'))->hasTable($sessionTable)) {
                DB::connection(config('session.connection'))->table($sessionTable)->where('user_id', $locked->id)->delete();
            }
            DB::table('mini_app_security_codes')->where('user_id', $locked->id)->delete();
            if ($provider === 'telegram') {
                $locked->telegramLinkTokens()->whereNull('used_at')->update(['used_at' => now()]);
                DB::table('telegram_conversations')->where('user_id', $locked->id)->delete();
            }

            return true;
        }, 3);

        if (! $ok) {
            throw ValidationException::withMessages(['otp' => 'Mã không đúng, hết hạn hoặc thông tin đã thay đổi.']);
        }

        return $this->json(['unlinked' => true, 'provider' => $provider, 'sessions_revoked' => true]);
    }

    private function webSessionRowHash(int $userId, string $sessionId): string
    {
        return hash_hmac(
            'sha256',
            "web-session:{$userId}:{$sessionId}",
            hash_hmac('sha256', 'mini-app-sessions', (string) config('app.key')),
        );
    }

    private function maskIp(?string $ip): string
    {
        if ($ip === null || trim($ip) === '') {
            return '•••';
        }
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);

            return "{$parts[0]}.{$parts[1]}.{$parts[2]}.x";
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $parts = explode(':', $ip);

            return implode(':', array_slice($parts, 0, 2)).':••••';
        }

        return '•••';
    }

    private function enabled(): void
    {
        abort_unless(TelegramRuntime::enabled('account_merge_enabled'), 503, 'Tính năng đang tạm tắt.');
    }

    private function webSession(Request $request): string
    {
        return hash('sha256', 'merge-web:'.$request->session()->getId());
    }

    private function miniUser(Request $request): User
    {
        return $request->attributes->get('telegram_mini_user');
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data, 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
