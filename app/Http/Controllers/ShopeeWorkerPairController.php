<?php

namespace App\Http\Controllers;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\ShopeeBrowserShortlinkClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ShopeeWorkerPairController
{
    public const TICKET_KEY = 'shopee.browser.worker.pair_ticket';

    public function __invoke(Request $request): JsonResponse
    {
        abort_if(app(ShopeeBrowserShortlinkClient::class)->provider() === 'lg' || app(ShopeeBrowserShortlinkClient::class)->lgAvailable(), 403);
        $data = $request->validate([
            'ticket' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'token' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
        ]);

        return Cache::lock(self::TICKET_KEY.'.lock', 10)->block(3, function () use ($data): JsonResponse {
            $pending = Cache::get(self::TICKET_KEY);
            $account = AffiliateAccount::active();
            abort_unless(is_array($pending) && hash_equals($pending['hash'], hash('sha256', $data['ticket']))
                && $account && $pending['affiliate_id'] === (string) $account->affiliate_id
                && User::query()->whereKey($pending['admin_id'])->where('is_admin', true)->exists(), 403);

            Cache::forget(self::TICKET_KEY);
            AppSetting::current(fresh: true)->update(['shopee_browser_worker_token' => $data['token']]);
            Cache::forget(ShopeeBrowserShortlinkClient::ACTIVE_KEY);
            Cache::forget(ShopeeBrowserShortlinkClient::VERIFIED_KEY);
            Cache::put(ShopeeBrowserShortlinkClient::DIAGNOSTIC_KEY, [
                'affiliate_id' => (string) $account->affiliate_id,
                'state' => 'pending',
                'generation' => $pending['hash'],
            ], now()->addMinutes(30));

            return response()->json(['ok' => true, 'affiliate_id' => (string) $account->affiliate_id])->header('Cache-Control', 'no-store');
        });
    }
}
