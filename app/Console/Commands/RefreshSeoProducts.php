<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\ProductSeoSnapshot;
use App\Services\AddLiveTagClient;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class RefreshSeoProducts extends Command
{
    protected $signature = 'seo:refresh-products {--limit=5}';

    protected $description = 'Refresh public price history from verified offer data';

    public function handle(AddLiveTagClient $client): int
    {
        $settings = AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured()) {
            $this->warn('Chưa cấu hình nguồn dữ liệu.');

            return self::SUCCESS;
        }
        $limit = max(1, min(10, (int) $this->option('limit')));
        $feed = $client->getOffers('product', ['page' => 1, 'limit' => 25, 'sortType' => 1], $settings);
        if (! $feed['ok'] || $feed['stale']) {
            $this->warn('Nguồn ưu đãi chưa xác minh được.');

            return self::FAILURE;
        }
        $count = 0;
        foreach (array_slice($feed['items'], 0, $limit) as $item) {
            $id = (string) ($item['item_id'] ?? '');
            $shop = (string) ($item['shop_id'] ?? '');
            $name = trim((string) ($item['name'] ?? ''));
            if (! preg_match('/^\d{5,20}$/D', $id) || ! preg_match('/^\d{1,20}$/D', $shop) || mb_strlen($name) < 5) {
                continue;
            }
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
            if (count($points) < 2) {
                continue;
            }
            ksort($points);
            $product = ProductSeoSnapshot::query()->firstOrNew(['item_id' => $id]);
            $product->fill(['shop_id' => $shop, 'slug' => $product->slug ?: trim(Str::limit(Str::slug($name), 100, ''), '-') ?: 'san-pham', 'name' => Str::limit($name, 250, ''), 'price_points' => $points, 'observed_at' => now()])->save();
            $count++;
        }
        $this->info("Đã cập nhật {$count} sản phẩm đủ dữ liệu.");

        return self::SUCCESS;
    }
}
