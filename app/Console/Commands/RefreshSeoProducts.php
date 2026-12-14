<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\ProductSeoSnapshot;
use App\Services\AddLiveTagClient;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class RefreshSeoProducts extends Command
{
    protected $signature = 'seo:refresh-products {--limit= : Maximum history requests per run (1–10)}';

    protected $description = 'Refresh public price history from verified offer data';

    public function handle(AddLiveTagClient $client): int
    {
        $settings = AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured()) {
            $this->warn('Chưa cấu hình nguồn dữ liệu.');

            return self::SUCCESS;
        }
        $limit = max(1, min(10, (int) ($this->option('limit') ?? config('seo.product_sync_limit', 5))));
        $pageKey = 'seo.product-refresh.page.v2';
        $page = max(1, min(200, (int) Cache::get($pageKey, 1)));
        $feed = $client->getOffers('product', ['page' => $page, 'limit' => 25, 'sortType' => 1], $settings);
        if (! $feed['ok'] || $feed['stale']) {
            $this->warn('Nguồn ưu đãi chưa xác minh được.');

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
        $count = 0;
        foreach ($candidates as $item) {
            $id = (string) ($item['item_id'] ?? '');
            $shop = (string) ($item['shop_id'] ?? '');
            $name = trim((string) ($item['name'] ?? ''));
            $result = $client->getPriceCommissionHistory($id, 'price', 90, changesOnly: true);
            if (! $result['ok'] || $result['status'] !== 'success') {
                continue;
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
                continue;
            }
            ksort($points);
            $product = ProductSeoSnapshot::query()->firstOrNew(['item_id' => $id]);
            $product->fill(['shop_id' => $shop, 'slug' => $product->slug ?: trim(Str::limit(Str::slug($name), 100, ''), '-') ?: 'san-pham', 'name' => Str::limit($name, 250, ''), 'price_points' => $points, 'observed_at' => now()]);
            if (! $product->isEligibleForSeo()) {
                continue;
            }
            $product->save();
            $count++;
        }
        $this->info("Đã cập nhật {$count} sản phẩm đủ dữ liệu.");

        return self::SUCCESS;
    }
}
