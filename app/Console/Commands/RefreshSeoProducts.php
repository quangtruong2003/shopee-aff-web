<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\ProductSeoSnapshot;
use App\Services\AddLiveTagClient;
use App\Services\AdminNotificationService;
use App\Services\OrderImageResolver;
use App\Services\SeoProductCandidates;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RefreshSeoProducts extends Command
{
    protected $signature = 'seo:refresh-products {--limit= : Maximum history requests per run (1–10)}';

    protected $description = 'Refresh public price history from verified offer data';

    public function handle(AddLiveTagClient $client, SeoProductCandidates $queue): int
    {
        $settings = AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured()) {
            $this->warn('Chưa cấu hình nguồn dữ liệu.');

            return self::SUCCESS;
        }
        $limit = max(1, min(100, (int) ($this->option('limit') ?? $settings->effectiveSeoProductSyncLimit())));
        $queue->prune();
        $count = 0;
        $candidateBudget = 0;
        if ($settings->isSeoCandidateCollectionEnabled()) {
            // Reserve a bounded part of the existing history budget for actual lookups.
            $pending = DB::table('product_seo_candidates')->where('next_attempt_at', '<=', now())
                ->orderBy('next_attempt_at')->orderBy('id')->limit(max(1, intdiv($limit, 2)))->get();
            foreach ($pending as $candidate) {
                $candidateBudget++;
                if ($this->promoteCandidate($client, $settings, $candidate)) {
                    $count++;
                    DB::table('product_seo_candidates')->where('id', $candidate->id)->delete();
                } else {
                    DB::table('product_seo_candidates')->where('id', $candidate->id)->update([
                        'attempts' => min(65535, $candidate->attempts + 1),
                        'next_attempt_at' => now()->addDays(min(7, $candidate->attempts + 1)),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
        $limit -= $candidateBudget;
        if ($limit === 0) {
            $this->info("Đã cập nhật {$count} sản phẩm đủ dữ liệu.");

            return self::SUCCESS;
        }
        $pageKey = 'seo.product-refresh.page.v2';
        $page = max(1, min(200, (int) Cache::get($pageKey, 1)));
        $feed = $client->getOffers('product', ['page' => $page, 'limit' => 25, 'sortType' => 1], $settings);
        if (! $feed['ok'] || $feed['stale']) {
            $this->warn('Nguồn ưu đãi chưa xác minh được.');
            app(AdminNotificationService::class)->send(
                'Làm mới sản phẩm SEO thất bại',
                'Tác vụ seo:refresh-products không lấy được nguồn ưu đãi đã xác minh. Kiểm tra cấu hình AddLiveTag và nhật ký.',
                'warning',
                deduplicationKey: 'scheduled-failed:seo:refresh-products',
            );

            return self::FAILURE;
        }
        $candidates = collect($feed['items'])->filter(fn (array $item): bool => preg_match('/^\d{5,20}$/D', (string) ($item['item_id'] ?? '')) === 1
            && preg_match('/^\d{1,20}$/D', (string) ($item['shop_id'] ?? '')) === 1
            && mb_strlen(trim((string) ($item['name'] ?? ''))) >= 5)->unique('item_id')->sortBy('item_id', SORT_STRING)->values();
        if ($candidates->isEmpty()) {
            Cache::forever($pageKey, ! empty($feed['has_next_page']) && $page < 200 ? $page + 1 : 1);
            $this->info('Không có sản phẩm đủ dữ liệu đầu vào.');

            return self::SUCCESS;
        }
        $cursorKey = 'seo.product-refresh.cursor.v2.'.$page;
        $size = $candidates->count();
        $offset = max(0, (int) Cache::get($cursorKey, 0)) % $size;
        $refresh = ProductSeoSnapshot::query()->where('observed_at', '<', now()->subDays(3))
            ->orderBy('observed_at')->orderBy('id')->limit(intdiv($limit, 2))->get(['item_id', 'shop_id', 'name'])
            ->map(fn (ProductSeoSnapshot $product): array => ['item_id' => $product->item_id, 'shop_id' => $product->shop_id, 'name' => $product->name]);
        $discovery = $candidates->slice($offset)->take($limit - $refresh->count());
        $nextOffset = $offset + $discovery->count();
        Cache::forever($cursorKey, $nextOffset % $size);
        if ($nextOffset >= $size) {
            Cache::forever($pageKey, ! empty($feed['has_next_page']) && $page < 200 ? $page + 1 : 1);
        }
        $candidates = $refresh->concat($discovery)->unique('item_id')->values();
        foreach ($candidates as $item) {
            $id = (string) ($item['item_id'] ?? '');
            $shop = (string) ($item['shop_id'] ?? '');
            $name = trim((string) ($item['name'] ?? ''));
            $imageUrl = is_string($item['image'] ?? null) ? OrderImageResolver::sanitizeUrl($item['image']) : null;
            if ($this->storeHistory($client, $id, $shop, $name, $imageUrl)) {
                $count++;
            }
        }
        $this->info("Đã cập nhật {$count} sản phẩm đủ dữ liệu.");

        return self::SUCCESS;
    }

    private function promoteCandidate(AddLiveTagClient $client, AppSetting $settings, object $candidate): bool
    {
        $id = (string) $candidate->item_id;
        $shop = (string) $candidate->shop_id;
        if (ProductSeoSnapshot::query()->publiclyVisible()->where('item_id', $id)->where('shop_id', $shop)->exists()) {
            return true;
        }

        $result = $client->getProductData($id, $settings);
        $data = $result['data'] ?? [];
        if (! $result['ok'] || ! is_array($data) || AddLiveTagClient::isStaleProduct($data)) {
            return false;
        }

        $name = trim((string) ($data['product_name'] ?? ''));
        $imageUrl = is_string($data['product_image'] ?? null) ? OrderImageResolver::sanitizeUrl($data['product_image']) : null;
        $verifiedShop = $data['shop_id'] ?? null;
        if ($verifiedShop === null) {
            // The item-only provider response may omit shop identity. Verify with
            // a bounded shop catalog lookup rather than trusting pasted text or IDs.
            $feed = $client->getOffers('shop_products', ['shopId' => $shop, 'limit' => 50], $settings);
            if (! $feed['ok'] || $feed['stale']) {
                return false;
            }
            $match = collect($feed['items'])->first(fn (array $item): bool => (string) ($item['item_id'] ?? '') === $id
                && (string) ($item['shop_id'] ?? '') === $shop);
            if (! $match) {
                return false;
            }
            $verifiedShop = (string) $match['shop_id'];
            $name = trim((string) ($match['name'] ?? $name));
            $imageUrl ??= is_string($match['image'] ?? null) ? OrderImageResolver::sanitizeUrl($match['image']) : null;
        }
        if ((string) $verifiedShop !== $shop || mb_strlen($name) < 5) {
            return false;
        }

        return $this->storeHistory($client, $id, $shop, $name, $imageUrl);
    }

    private function storeHistory(AddLiveTagClient $client, string $id, string $shop, string $name, ?string $imageUrl = null): bool
    {
        $result = $client->getPriceCommissionHistory($id, 'price', 90, changesOnly: true);
        if (! $result['ok'] || $result['status'] !== 'success') {
            return false;
        }
        $chart = $result['price']['chart'] ?? [];
        $points = [];
        foreach (($chart['labels'] ?? []) as $i => $date) {
            $price = $chart['price'][$i] ?? null;
            $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
            if ($parsed && $parsed->format('Y-m-d') === $date && $date >= now()->subDays(90)->toDateString() && $date <= now()->toDateString() && is_numeric($price) && $price > 0 && $price <= 1000000000) {
                $points[$date] = (int) $price;
            }
        }
        if (count($points) < 2 || ! ProductSeoSnapshot::hasValidHistory($points)) {
            return false;
        }
        ksort($points);
        $product = ProductSeoSnapshot::query()->firstOrNew(['item_id' => $id]);
        $product->fill([
            'shop_id' => $shop,
            'slug' => $product->slug ?: trim(Str::limit(Str::slug($name), 100, ''), '-') ?: 'san-pham',
            'name' => Str::limit($name, 250, ''),
            'image_url' => $imageUrl ?? $product->image_url,
            'price_points' => $points,
            'observed_at' => now(),
        ]);
        if (! $product->isEligibleForSeo()) {
            return false;
        }
        $product->save();

        return true;
    }
}
