<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\TelegramAccountService;
use App\Services\TelegramMiniAppInitData;
use App\Services\TelegramRuntime;
use App\Services\WalletHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class TelegramMiniAppController extends Controller
{
    public function show(): Response
    {
        return response()->view('telegram.mini-app', [
            'enabled' => TelegramRuntime::enabled('mini_app_enabled'),
        ], 200, $this->headers());
    }

    public function launch(Request $request, TelegramMiniAppInitData $verifier, TelegramAccountService $accounts): JsonResponse
    {
        abort_unless(TelegramRuntime::enabled('mini_app_enabled'), 503, 'Mini App đang bảo trì.');
        $data = $request->input('init_data');
        $launch = is_string($data) ? $verifier->verifiedLaunch($data, AppSetting::current()->effectiveTelegramBotToken(), now()->timestamp) : null;
        abort_if($launch === null, 401, 'Phiên Telegram không hợp lệ hoặc đã hết hạn.');

        $plain = bin2hex(random_bytes(32));
        $user = DB::transaction(function () use ($launch, $accounts, $plain): User {
            $inserted = DB::table('telegram_mini_app_launches')->insertOrIgnore([
                'launch_hash' => $launch['hash'],
                'expires_at' => now()->addMinutes(10),
            ]);
            abort_unless($inserted === 1, 409, 'Phiên mở ứng dụng đã được sử dụng. Vui lòng mở lại từ Telegram.');

            $resolved = $accounts->resolveIdentity($launch['user']);
            $user = User::query()->whereKey($resolved->id)->where('telegram_id', $launch['user']['id'])->whereNull('merged_into_user_id')->lockForUpdate()->first();
            abort_if($user === null, 409, 'Tài khoản vừa thay đổi. Vui lòng mở lại ứng dụng.');
            DB::table('telegram_mini_app_sessions')->insert([
                'user_id' => $user->id,
                'telegram_id' => $launch['user']['id'],
                'token_hash' => hash('sha256', $plain),
                'expires_at' => now()->addMinutes(30),
                'created_at' => now(),
            ]);

            return $user;
        }, 3);

        return response()->json(['token' => $plain, 'account' => $this->accountData($user)], 201, $this->headers());
    }

    public function account(Request $request): JsonResponse
    {
        return response()->json(['account' => $this->accountData($this->user($request))], 200, $this->headers());
    }

    public function terms(): JsonResponse
    {
        $terms = LegalDocument::current('terms');
        $privacy = LegalDocument::current('privacy');

        return response()->json([
            'terms' => ['id' => $terms->id, 'version' => $terms->version, 'title' => $terms->title, 'sections' => $terms->sections],
            'privacy' => ['version' => $privacy->version, 'title' => $privacy->title, 'sections' => $privacy->sections],
        ], 200, $this->headers());
    }

    public function acceptTerms(Request $request): JsonResponse
    {
        $validated = $request->validate(['document_id' => ['required', 'integer'], 'accept_terms' => ['accepted']]);
        $identity = $this->user($request);
        $user = DB::transaction(function () use ($identity, $request, $validated): User {
            $user = User::query()->whereKey($identity->id)->where('telegram_id', $identity->telegram_id)->whereNull('merged_into_user_id')->lockForUpdate()->first();
            abort_if($user === null, 401);
            $session = DB::table('telegram_mini_app_sessions')->where('id', $request->attributes->get('telegram_mini_session_id'))
                ->where('user_id', $user->id)->whereNull('revoked_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_if($session === null, 401);
            LegalDocument::recordAcceptance($user, (int) $validated['document_id']);
            if ($user->legal_registration_pending) {
                $user->forceFill(['legal_registration_pending' => false])->save();
            }

            return $user;
        });

        return response()->json(['account' => $this->accountData($user)], 200, $this->headers());
    }

    public function revoke(Request $request): Response
    {
        DB::table('telegram_mini_app_sessions')->where('id', $request->attributes->get('telegram_mini_session_id'))->update(['revoked_at' => now()]);

        return response()->noContent(204, $this->headers());
    }

    private function user(Request $request): User
    {
        return $request->attributes->get('telegram_mini_user');
    }

    /** @return array<string, mixed> */
    private function accountData(User $user): array
    {
        $user = app(WalletHistoryService::class)->balanceSnapshot($user);

        return [
            'name' => $user->name,
            'member_code' => $user->trackingCode(),
            'available_balance' => (int) $user->available_balance,
            'pending_balance' => (int) $user->pending_balance,
            'held_balance' => (int) $user->held_balance,
            'email_verified' => $user->email !== null && $user->email_verified_at !== null,
            'web_linked' => $user->google_id !== null || ($user->email_verified_at !== null && $user->password !== null),
            'terms_accepted' => LegalDocument::hasAccepted($user),
            'account_merge_enabled' => TelegramRuntime::enabled('account_merge_enabled'),
            'financial_writes_enabled' => TelegramRuntime::enabled('financial_writes_enabled'),
            'shopping_bulk_enabled' => TelegramRuntime::enabled('shopping_bulk_enabled'),
        ];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'];
    }
}
