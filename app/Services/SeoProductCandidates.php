<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\ProductSeoSnapshot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SeoProductCandidates
{
    public function capture(Request $request, array $product, array $metadata): void
    {
        if (! AppSetting::current()->isSeoCandidateCollectionEnabled()
            || ! $request->isMethod('POST')
            || ! $request->routeIs('converter.convert', 'seo.check-price.submit', 'seo.check-cashback.submit')
            || ! $request->userAgent()
            || $request->user()?->is_admin
            || preg_match('/bot|crawler|spider|headless|preview|curl|wget/i', $request->userAgent())
            || preg_match('/prefetch|prerender/i', $request->header('Sec-Purpose', '').' '.$request->header('Purpose', ''))
            || ($product['country'] ?? null) !== 'vn'
            || ! in_array($metadata['metadata_source'] ?? null, ['data_api', 'open_api'], true)
            || ! empty($metadata['data_warning'])
            || ! is_numeric($metadata['product_price_vnd'] ?? null)
            || $metadata['product_price_vnd'] <= 0) {
            return;
        }

        $item = (string) ($product['item_id'] ?? '');
        $shop = (string) ($product['shop_id'] ?? '');
        if (! preg_match('/^[1-9][0-9]{4,19}$/D', $item) || ! preg_match('/^[1-9][0-9]{0,19}$/D', $shop)) {
            return;
        }

        try {
            if (ProductSeoSnapshot::query()->publiclyVisible()->where('item_id', $item)->where('shop_id', $shop)->exists()) {
                return;
            }
            $key = ['item_id' => $item, 'shop_id' => $shop];
            $now = now();
            if (DB::table('product_seo_candidates')->where($key)->exists()) {
                DB::table('product_seo_candidates')->where($key)->where('last_seen_at', '<', $now->copy()->subHour())->update(['last_seen_at' => $now, 'updated_at' => $now]);

                return;
            }
            Cache::lock('seo.candidate-admission', 5)->get(function () use ($key, $now): void {
                $dailyKey = 'seo.candidate-admitted.'.$now->toDateString();
                $admitted = max((int) Cache::get($dailyKey, 0), DB::table('product_seo_candidates')->where('created_at', '>=', $now->copy()->startOfDay())->count());
                if ($admitted >= 500 || DB::table('product_seo_candidates')->count() >= 10000) {
                    return;
                }
                $inserted = DB::table('product_seo_candidates')->insertOrIgnore($key + ['last_seen_at' => $now, 'next_attempt_at' => $now, 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now]);
                if ($inserted > 0) {
                    Cache::put($dailyKey, $admitted + 1, $now->copy()->addDay()->startOfDay());
                }
            });
        } catch (Throwable) {
            Log::warning('SEO candidate collection unavailable.');
        }
    }

    public function prune(): void
    {
        DB::table('product_seo_candidates')->where('last_seen_at', '<', now()->subDays(30))->delete();
    }
}
