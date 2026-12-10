<?php

namespace App\Services;

use App\Models\HubSetting;
use App\Models\Product;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ProductStore
{
    public function __construct(private ShopeeOpenApi $openApi) {}

    public function lookup(string $country, int $item, ?int $shop, ?string $slug): ?array
    {
        $key = $this->key($country, $item);
        $ttl = HubSetting::ttlSeconds();

        if ($cached = $this->cached($key, $ttl)) {
            return $this->matchesShop($cached, $shop) ? $cached : null;
        }

        return $this->lock($key)->block(5, function () use ($country, $item, $shop, $slug, $key, $ttl) {
            if ($cached = $this->cached($key, $ttl)) {
                return $this->matchesShop($cached, $shop) ? $cached : null;
            }

            $product = Product::where(['country' => $country, 'item_id' => $item])->first();

            if ($product && $shop !== null && $product->shop_id !== null && $shop !== $product->shop_id) {
                return null;
            }

            if ($product && $product->source !== 'slug' && $product->last_synced_at->timestamp + $ttl > now()->timestamp) {
                return $this->warm($key, $product, $ttl, 'db');
            }

            if ($country === 'vn' && ($fresh = $this->refresh($key, $country, $item, $shop ?? $product?->shop_id, $ttl))) {
                return $fresh;
            }

            if ($product) {
                return $this->payload($product, $product->source === 'slug' ? 'slug' : 'db', true);
            }

            if ($slug !== null) {
                $product = $this->persist($key, $country, $item, [
                    'shop_id' => $shop,
                    'product_name' => $slug,
                ], 'slug', false);

                return $this->payload($product, 'slug', true);
            }

            return null;
        });
    }

    public function write(string $country, int $item, array $fields, string $source, bool $allowClearing = false): Product
    {
        $key = $this->key($country, $item);

        return $this->lock($key)->block(6, function () use ($key, $country, $item, $fields, $source, $allowClearing) {
            $product = $this->persist($key, $country, $item, $fields, $source, $allowClearing);
            $this->warm($key, $product, HubSetting::ttlSeconds(), $source);

            return $product;
        });
    }

    private function refresh(string $key, string $country, int $item, ?int $shop, int $ttl): ?array
    {
        $started = hrtime(true);
        $result = $this->openApi->fetch($item, $shop, HubSetting::current());

        if ($result['status'] !== 'success') {
            if ($result['status'] !== 'unconfigured') {
                SyncLog::record('open_api', $started, $result['status'], error: $result['message']);
            }

            return null;
        }

        try {
            $product = $this->persist($key, $country, $item, $result['product'], 'open_api', false);
        } catch (Throwable $error) {
            SyncLog::record('open_api', $started, 'failed', error: 'Không lưu được dữ liệu từ Shopee.');

            throw $error;
        }

        SyncLog::record('open_api', $started, 'success', 1);

        return $this->warm($key, $product, $ttl, 'open_api');
    }

    private function persist(string $key, string $country, int $item, array $fields, string $source, bool $allowClearing): Product
    {
        if (! $allowClearing) {
            $fields = array_filter($fields, fn ($value) => $value !== null && $value !== '');
        }

        $product = Product::firstOrNew(['country' => $country, 'item_id' => $item]);
        $product->fill([...$fields, 'source' => $source, 'last_synced_at' => now()]);
        Cache::forget($key);
        $product->save();
        $product->refresh();

        return $product;
    }

    private function key(string $country, int $item): string
    {
        return "product:{$country}:{$item}";
    }

    private function lock(string $key): Lock
    {
        return Cache::lock('write:'.$key, 20);
    }

    private function cached(string $key, int $ttl): ?array
    {
        $entry = Cache::get($key);
        if (! is_array($entry) || now()->timestamp >= $entry['synced_at'] + $ttl) {
            return null;
        }

        return [...$entry['payload'], 'dataSource' => 'cache'];
    }

    private function warm(string $key, Product $product, int $ttl, string $source): array
    {
        $payload = $this->payload($product, $source);
        $expires = $product->last_synced_at->copy()->addSeconds($ttl);
        Cache::put($key, ['synced_at' => $product->last_synced_at->timestamp, 'payload' => $payload], $expires);

        return $payload;
    }

    private function matchesShop(array $payload, ?int $shop): bool
    {
        return $shop === null || $payload['shopId'] === null || $shop === $payload['shopId'];
    }

    private function payload(Product $product, string $source, bool $stale = false): array
    {
        return [
            'itemId' => $product->item_id,
            'shopId' => $product->shop_id,
            'productName' => $product->product_name,
            'imageUrl' => $product->image_url,
            'price' => $product->price_vnd,
            'rating' => $product->rating,
            'sales' => $product->sales,
            'shopName' => $product->shop_name,
            'commissionRate' => $product->commission_rate,
            'commission' => $product->commission_vnd,
            'dataSource' => $source,
            'stale' => $stale,
            'updatedAt' => $product->updated_at->toIso8601String(),
        ];
    }
}
