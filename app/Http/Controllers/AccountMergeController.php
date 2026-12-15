<?php

namespace App\Http\Controllers;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\AccountMergeService;
use App\Services\MemberNotificationOutbox;
use App\Services\MiniAppSecurityCode;
use App\Services\ProfileSecurity;
use App\Services\TelegramRuntime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
        $user = $this->miniUser($request);
        $current = (int) $request->attributes->get('telegram_mini_session_id');
        $sessions = DB::table('telegram_mini_app_sessions')->where('user_id', $user->id)->whereNull('revoked_at')
            ->where('expires_at', '>', now())->orderByDesc('id')->limit(100)->get(['id', 'created_at', 'expires_at'])
            ->map(fn ($row) => ['id' => $row->id, 'current' => (int) $row->id === $current, 'created_at' => $row->created_at, 'expires_at' => $row->expires_at]);

        return $this->json(['sessions' => $sessions]);
    }

    public function revokeSession(Request $request, int $id): JsonResponse
    {
        $user = $this->miniUser($request);
        $updated = DB::table('telegram_mini_app_sessions')->where('user_id', $user->id)->where('id', $id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        abort_unless($updated === 1, 404);

        return $this->json(['revoked' => true]);
    }

    public function revokeAll(Request $request): JsonResponse
    {
        $user = $this->miniUser($request);
        DB::table('telegram_mini_app_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

        return $this->json(['revoked' => true]);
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
