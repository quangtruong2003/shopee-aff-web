<?php

namespace App\Services;

use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\ProductSeoSnapshot;
use Illuminate\Support\Collection;

class OrderImageResolver
{
    private const RAW_HASH_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{7,119}$/';

    private const SHOPEE_CDN_HOST_PATTERN = '/^cf\.shopee\.[a-z]+(?:\.[a-z]+)*$/';

    private const SUSERCONTENT_HOST_PATTERN = '/^(?:[a-z0-9-]+\.)*susercontent\.com$/';

    private const IMAGE_RAW_KEYS = [
        'item_image_url',
        'img_code',
        'image_url',
        'imageUrl',
        'product_image',
        'productImage',
        'image',
        'img',
        'thumbnail',
        'cover',
    ];

    /**
     * Validates an image URL against the strict Shopee HTTPS CDN allowlist or converts a raw
     * Shopee file hash (`item.img_code`) into `https://cf.shopee.vn/file/{hash}`.
     */
    public static function sanitizeUrl(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > 500 || preg_match('/[\x00-\x20"<>\']/', $trimmed) === 1) {
            return null;
        }

        if (str_contains($trimmed, '..')) {
            return null;
        }

        // Raw Shopee file hash (e.g. REST v3 item.img_code) -> canonical HTTPS CDN URL.
        if (! str_contains($trimmed, ':') && ! str_contains($trimmed, '/') && preg_match(self::RAW_HASH_PATTERN, $trimmed) === 1) {
            $url = 'https://cf.shopee.vn/file/'.$trimmed;

            return strlen($url) <= 500 ? $url : null;
        }

        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if (
            $host === ''
            || str_contains($host, '..')
            || str_starts_with($host, '.')
            || str_ends_with($host, '.')
            || filter_var($host, FILTER_VALIDATE_IP) !== false
        ) {
            return null;
        }

        if (
            preg_match(self::SHOPEE_CDN_HOST_PATTERN, $host) !== 1
            && preg_match(self::SUSERCONTENT_HOST_PATTERN, $host) !== 1
        ) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Extracts sanitized report product image URL and shop_id from a stored or incoming raw payload.
     *
     * @return array{url: ?string, shop_id: ?string}
     */
    public static function extractFromRawRow(mixed $raw): array
    {
        if (! is_array($raw)) {
            return ['url' => null, 'shop_id' => null];
        }

        $candidates = [];
        if (is_array($raw['item'] ?? null)) {
            $candidates[] = $raw['item'];
        }
        $candidates[] = $raw;
        if (is_array($raw['order'] ?? null)) {
            $candidates[] = $raw['order'];
        }

        $url = null;
        $shopId = null;

        foreach ($candidates as $node) {
            if ($url === null) {
                foreach (self::IMAGE_RAW_KEYS as $key) {
                    $val = $node[$key] ?? null;
                    if (is_string($val)) {
                        $sanitized = self::sanitizeUrl($val);
                        if ($sanitized !== null) {
                            $url = $sanitized;
                            break;
                        }
                    }
                }
            }

            if ($shopId === null) {
                foreach (['shop_id', 'shopId', 'shopid'] as $shopKey) {
                    $val = $node[$shopKey] ?? null;
                    $clean = self::normalizeShopId($val);
                    if ($clean !== null) {
                        $shopId = $clean;
                        break;
                    }
                }
            }

            if ($url !== null && $shopId !== null) {
                break;
            }
        }

        return ['url' => $url, 'shop_id' => $shopId];
    }

    public static function normalizeShopId(mixed $raw): ?string
    {
        if (! is_string($raw) && ! is_int($raw)) {
            return null;
        }

        $trimmed = trim((string) $raw);
        if ($trimmed === '' || $trimmed === '0' || $trimmed === '-') {
            return null;
        }

        if (preg_match('/^[0-9]{1,32}$/', $trimmed) === 1) {
            return $trimmed;
        }

        return mb_substr($trimmed, 0, 32);
    }

    /**
     * Resolves display-ready HTTPS image URLs for a collection of CashbackOrder rows in batch
     * (at most 1 ConvertedLink query + 1 ProductSeoSnapshot query; zero N+1, zero live HTTP).
     *
     * Priority chain:
     * 1. Report image (`item_image_url` or loaded `raw_row_json` report image)
     * 2. Owner's `ConvertedLink` matching `(user_id, item_id)` (+ `shop_id` when both set)
     * 3. Verified non-user-owned `ProductSeoSnapshot` matching `(shop_id, item_id)`
     * 4. `null`
     *
     * @param  Collection<int, CashbackOrder>  $orders
     * @return array<int, ?string>
     */
    public function resolveForOrders(Collection $orders, ?int $fallbackOwnerId = null): array
    {
        $resolved = $this->resolveWithSourceForOrders($orders, $fallbackOwnerId);
        $urls = [];

        foreach ($resolved as $orderId => $meta) {
            $urls[$orderId] = $meta['url'];
        }

        return $urls;
    }

    /**
     * Resolves sanitized image URL, provenance source, and shop_id for a collection of CashbackOrders.
     *
     * @param  Collection<int, CashbackOrder>  $orders
     * @return array<int, array{url: ?string, source: ?string, shop_id: ?string}>
     */
    public function resolveWithSourceForOrders(Collection $orders, ?int $fallbackOwnerId = null): array
    {
        if ($orders->isEmpty()) {
            return [];
        }

        /** @var array<int, array{url: ?string, source: ?string, shop_id: ?string}> $results */
        $results = [];
        /** @var array<int, array{order: CashbackOrder, owner_id: ?int, item_id: ?string, shop_id: ?string, converted_link_id: ?int}> $pending */
        $pending = [];

        $ownerIds = [];
        $itemIdsForLinks = [];

        foreach ($orders as $order) {
            $orderKey = (int) $order->getKey();
            $attrs = $order->getAttributes();

            $storedUrl = self::sanitizeUrl(is_string($attrs['item_image_url'] ?? null) ? $attrs['item_image_url'] : null);
            $storedSource = is_string($attrs['item_image_source'] ?? null) && trim($attrs['item_image_source']) !== ''
                ? trim($attrs['item_image_source'])
                : null;
            $shopId = self::normalizeShopId($attrs['shop_id'] ?? null);

            // Inspect raw_row_json ONLY if already selected/loaded on the model (never lazy-loads or breaks buyer column whitelists).
            $rawExtracted = ['url' => null, 'shop_id' => null];
            if (array_key_exists('raw_row_json', $attrs) && $attrs['raw_row_json'] !== null) {
                $rawExtracted = self::extractFromRawRow($order->raw_row_json);
                $shopId ??= $rawExtracted['shop_id'];
            }

            if ($storedUrl !== null) {
                $results[$orderKey] = [
                    'url' => $storedUrl,
                    'source' => $storedSource ?? CashbackOrder::IMAGE_SOURCE_REPORT,
                    'shop_id' => $shopId,
                ];

                continue;
            }

            if ($rawExtracted['url'] !== null) {
                $results[$orderKey] = [
                    'url' => $rawExtracted['url'],
                    'source' => CashbackOrder::IMAGE_SOURCE_REPORT,
                    'shop_id' => $shopId,
                ];

                continue;
            }

            $results[$orderKey] = [
                'url' => null,
                'source' => null,
                'shop_id' => $shopId,
            ];

            $itemId = is_string($attrs['item_id'] ?? null) || is_int($attrs['item_id'] ?? null)
                ? trim((string) $attrs['item_id'])
                : '';
            if ($itemId === '') {
                continue;
            }

            $ownerId = array_key_exists('user_id', $attrs)
                ? ($attrs['user_id'] !== null ? (int) $attrs['user_id'] : null)
                : $fallbackOwnerId;
            $convertedLinkId = array_key_exists('converted_link_id', $attrs) && $attrs['converted_link_id'] !== null
                ? (int) $attrs['converted_link_id']
                : null;

            $pending[$orderKey] = [
                'order' => $order,
                'owner_id' => $ownerId,
                'item_id' => $itemId,
                'shop_id' => $shopId,
                'converted_link_id' => $convertedLinkId,
            ];

            if ($ownerId !== null) {
                $ownerIds[$ownerId] = $ownerId;
                $itemIdsForLinks[$itemId] = $itemId;
            }
        }

        if ($pending === []) {
            return $results;
        }

        // Priority 2: Batch-load owner ConvertedLinks matching exact (user_id, item_id) (+ shop_id when both set).
        /** @var array<string, list<array{id: int, shop_id: ?string, url: string}>> $linksByOwnerItem */
        $linksByOwnerItem = [];
        if ($ownerIds !== [] && $itemIdsForLinks !== []) {
            $links = ConvertedLink::query()
                ->whereIn('user_id', array_values($ownerIds))
                ->whereIn('item_id', array_values($itemIdsForLinks))
                ->whereNotNull('product_image')
                ->where('product_image', '!=', '')
                ->orderByDesc('id')
                ->get(['id', 'user_id', 'shop_id', 'item_id', 'product_image']);

            foreach ($links as $link) {
                $sanitized = self::sanitizeUrl(is_string($link->product_image) ? $link->product_image : null);
                if ($sanitized === null) {
                    continue;
                }

                $pairKey = (int) $link->user_id.'|'.trim((string) $link->item_id);
                $linksByOwnerItem[$pairKey][] = [
                    'id' => (int) $link->id,
                    'shop_id' => self::normalizeShopId($link->shop_id),
                    'url' => $sanitized,
                ];
            }
        }

        $catalogShopIds = [];
        $catalogItemIds = [];
        $stillUnresolved = [];

        foreach ($pending as $orderKey => $meta) {
            $ownerId = $meta['owner_id'];
            $itemId = (string) $meta['item_id'];
            $orderShopId = $meta['shop_id'];
            $preferredLinkId = $meta['converted_link_id'];

            $matched = null;
            if ($ownerId !== null) {
                $pairKey = $ownerId.'|'.$itemId;
                $candidates = $linksByOwnerItem[$pairKey] ?? [];
                foreach ($candidates as $candidate) {
                    if ($orderShopId !== null && $candidate['shop_id'] !== null && $candidate['shop_id'] !== $orderShopId) {
                        continue;
                    }
                    if ($preferredLinkId !== null && $candidate['id'] === $preferredLinkId) {
                        $matched = $candidate;
                        break;
                    }
                    $matched ??= $candidate;
                }
            }

            if ($matched !== null) {
                $results[$orderKey] = [
                    'url' => $matched['url'],
                    'source' => CashbackOrder::IMAGE_SOURCE_CONVERTED_LINK,
                    'shop_id' => $orderShopId ?? $matched['shop_id'],
                ];

                continue;
            }

            if ($orderShopId !== null) {
                $catalogShopIds[$orderShopId] = $orderShopId;
                $catalogItemIds[$itemId] = $itemId;
                $stillUnresolved[$orderKey] = ['shop_id' => $orderShopId, 'item_id' => $itemId];
            }
        }

        // Priority 3: Batch-load verified non-user-owned catalog snapshots matching exact (shop_id, item_id).
        if ($stillUnresolved !== []) {
            $snapshots = ProductSeoSnapshot::query()
                ->whereIn('item_id', array_values($catalogItemIds))
                ->whereIn('shop_id', array_values($catalogShopIds))
                ->whereNotNull('image_url')
                ->where('image_url', '!=', '')
                ->get(['shop_id', 'item_id', 'image_url']);

            /** @var array<string, string> $catalogByShopItem */
            $catalogByShopItem = [];
            foreach ($snapshots as $snapshot) {
                $sanitized = self::sanitizeUrl(is_string($snapshot->image_url) ? $snapshot->image_url : null);
                if ($sanitized === null) {
                    continue;
                }
                $key = trim((string) $snapshot->shop_id).'|'.trim((string) $snapshot->item_id);
                $catalogByShopItem[$key] = $sanitized;
            }

            foreach ($stillUnresolved as $orderKey => $meta) {
                $key = $meta['shop_id'].'|'.$meta['item_id'];
                if (isset($catalogByShopItem[$key])) {
                    $results[$orderKey] = [
                        'url' => $catalogByShopItem[$key],
                        'source' => CashbackOrder::IMAGE_SOURCE_CATALOG,
                        'shop_id' => $meta['shop_id'],
                    ];
                }
            }
        }

        return $results;
    }

    /**
     * Backfills missing `shop_id`, `item_image_url`, and `item_image_source` on stored CashbackOrder rows
     * without touching balances, payout statuses, events, or notifications.
     *
     * @param  Collection<int, CashbackOrder>  $orders
     */
    public function backfillStoredImages(Collection $orders): int
    {
        if ($orders->isEmpty()) {
            return 0;
        }

        $resolved = $this->resolveWithSourceForOrders($orders);
        $updated = 0;

        foreach ($orders as $order) {
            $orderKey = (int) $order->getKey();
            $meta = $resolved[$orderKey] ?? null;
            if ($meta === null) {
                continue;
            }

            $changes = [];

            if (! filled($order->shop_id) && $meta['shop_id'] !== null) {
                $changes['shop_id'] = $meta['shop_id'];
            }

            $currentUrl = self::sanitizeUrl(is_string($order->item_image_url) ? $order->item_image_url : null);
            if ($currentUrl === null && $meta['url'] !== null) {
                $changes['item_image_url'] = $meta['url'];
                $changes['item_image_source'] = $meta['source'];
            } elseif ($currentUrl !== null && ! filled($order->item_image_source) && $meta['source'] !== null) {
                $changes['item_image_source'] = $meta['source'];
            }

            if ($changes !== []) {
                CashbackOrder::query()->whereKey($orderKey)->update($changes);
                $order->forceFill($changes);
                $updated++;
            }
        }

        return $updated;
    }
}
