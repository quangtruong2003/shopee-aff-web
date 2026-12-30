<?php

namespace App\Services;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Support\ShopeeOfferDiagnostics;
use App\Support\ShopeeOfferMissReason as Miss;
use App\Support\ShopeeOfferMissStage as Stage;
use App\Support\ShopeeOfferObservation;
use Exception;
use Illuminate\Support\Facades\Cache;

class ShopeeProductOfferService
{
    public function __construct(private readonly ShopeePortalShortlinkClient $portal) {}

    /** @return array<string, mixed>|null */
    public function find(AppSetting $settings, string $shopId, string $itemId, ?int $deadlineNs = null, bool $cacheOnly = false, ?ShopeeOfferObservation $observation = null): ?array
    {
        $deadlineNs ??= hrtime(true) + 15_000_000_000;
        $account = (string) (AffiliateAccount::active()?->affiliate_id ?? $settings->effectiveShopeeFallbackAffiliateId());
        if ($observation !== null) {
            $observation->affiliateMasked = ShopeeOfferObservation::maskAffiliateId($account);
        }
        if ($account === '' || ! ctype_digit($itemId) || ! ctype_digit($shopId)) {
            ShopeeOfferDiagnostics::record(Stage::Lookup, $account === '' ? Miss::AccountUnconfigured : Miss::InvalidInput, $observation);

            return null;
        }
        $key = "shopee.offer.v2.{$account}.{$shopId}.{$itemId}";
        try {
            $cached = Cache::get($key);
            if ($cached !== null) {
                if ($observation !== null) {
                    $observation->cacheHit = true;
                }
                if (! $cached) {
                    ShopeeOfferDiagnostics::record(Stage::Lookup, Miss::NegativeCache, $observation);
                }

                return $cached ?: null;
            }

            if ($cacheOnly || hrtime(true) >= $deadlineNs) {
                ShopeeOfferDiagnostics::record(Stage::Lookup, $cacheOnly ? Miss::CacheOnlyMiss : Miss::DeadlineExhausted, $observation);

                return null;
            }
            // Optional metadata must not queue behind a slow account lookup.
            $value = Cache::lock($key.'.lock', 20)->get(function () use ($key, $settings, $account, $shopId, $itemId, $deadlineNs, $observation): ?array {
                $cached = Cache::get($key);
                if ($cached !== null) {
                    if ($observation !== null) {
                        $observation->cacheHit = true;
                    }
                    if (! $cached) {
                        ShopeeOfferDiagnostics::record(Stage::Lookup, Miss::NegativeCache, $observation);
                    }

                    return $cached ?: null;
                }
                $result = $observation === null
                    ? $this->portal->productOffer($settings, $account, $itemId, $deadlineNs)
                    : $this->portal->productOffer($settings, $account, $itemId, $deadlineNs, $observation);
                $offer = $result['offer'] ?? null;
                $normalizationMiss = null;
                $product = is_array($offer) ? $this->normalize($offer, $normalizationMiss) : null;
                if (empty($offer['commission_rate_detail']) || ! is_array($offer['commission_rate_detail']) || ($product['item_id'] ?? null) !== $itemId || ($product['shop_id'] ?? null) !== $shopId) {
                    Cache::put($key, [], 8);
                    // The transport records its own null result; avoid obscuring it as a malformed offer.
                    if ($result !== null) {
                        $miss = match (true) {
                            ! is_array($offer) => Miss::MalformedOffer,
                            empty($offer['commission_rate_detail']), ! is_array($offer['commission_rate_detail']) => Miss::CommissionDetailMissing,
                            $normalizationMiss !== null => $normalizationMiss,
                            ($product['item_id'] ?? null) !== $itemId => Miss::ItemMismatch,
                            default => Miss::ShopMismatch,
                        };
                        ShopeeOfferDiagnostics::record(Stage::Lookup, $miss, $observation);
                    }

                    return null;
                }
                $product['data_source'] = $result['source'];
                $product['account'] = $account;
                $product['similar'] = [];
                $list = $offer['similar_product_offers']['list'] ?? null;
                $product['list_partial'] = ! is_array($list) || count($list) > 30;
                foreach (is_array($list) ? array_slice($list, 0, 30) : [] as $row) {
                    if (! is_array($row)) {
                        $product['list_partial'] = true;

                        continue;
                    }
                    $alternative = $this->normalize($row);
                    if (! $alternative) {
                        $product['list_partial'] = true;

                        continue;
                    }
                    if ($alternative['stock'] !== 0 && $alternative['item_id'] !== $itemId) {
                        $product['similar'][$alternative['item_id']] = $alternative;
                    }
                }
                Cache::put($key, $product, 120);

                return $product;
            });
            if ($value === false) {
                ShopeeOfferDiagnostics::record(Stage::Lookup, Miss::LockBusy, $observation);
            }

            return is_array($value) ? $value : null;
        } catch (Exception) {
            // Do not expose upstream messages (which may include request details).
            ShopeeOfferDiagnostics::record(Stage::Lookup, Miss::LookupException, $observation);

            return null;
        }
    }

    /** @return array{items: list<array<string, mixed>>, has_more: bool, partial: bool, baseline_cashback_vnd: int}|null */
    public function compare(AppSetting $settings, string $shopId, string $itemId, int $rate, int $page): ?array
    {
        if ($rate === 0) {
            return ['items' => [], 'has_more' => false, 'partial' => false, 'baseline_cashback_vnd' => 0];
        }
        $deadline = hrtime(true) + 20_000_000_000;
        $original = $this->find($settings, $shopId, $itemId, $deadline);
        if (! $original || $rate < 0 || $rate > 100) {
            return null;
        }

        $baseline = intdiv($original['estimated_commission_vnd'] * $rate, 100);
        $revision = hash('sha256', serialize([$original['estimated_commission_vnd'], $original['similar'], $original['list_partial']]));
        $key = "shopee.comparison.v2.{$original['account']}.{$shopId}.{$itemId}.{$rate}.{$revision}";
        try {
            $snapshot = Cache::get($key);
            if (! is_array($snapshot)) {
                $snapshot = Cache::lock($key.'.lock', 25)->get(function () use ($settings, $original, $rate, $key, $deadline, $baseline): array {
                    $cached = Cache::get($key);
                    if (is_array($cached)) {
                        return $cached;
                    }
                    $cards = array_values($original['similar']);
                    // Card totals only prioritize verification. They are never money shown to a customer.
                    usort($cards, static fn (array $a, array $b): int => $b['estimated_commission_vnd'] <=> $a['estimated_commission_vnd']);
                    $items = [];
                    $partial = $original['list_partial'];
                    foreach ($cards as $card) {
                        // Leave enough of the shared budget for one signed browser lookup instead of
                        // aborting a worker request midway and triggering a transport cooldown.
                        if (hrtime(true) + 8_000_000_000 >= $deadline) {
                            $partial = true;
                            ShopeeOfferDiagnostics::record(Stage::Comparison, Miss::DeadlineExhausted);
                            break;
                        }
                        $product = $this->find($settings, $card['shop_id'], $card['item_id'], $deadline);
                        if (! $product || $product['account'] !== $original['account']) {
                            // Do not fan out repeated requests if the session or source is not ready.
                            $partial = true;
                            if ($product && $product['account'] !== $original['account']) {
                                ShopeeOfferDiagnostics::record(Stage::Comparison, Miss::AccountMismatch);
                            }
                            break;
                        }
                        $cashback = intdiv($product['estimated_commission_vnd'] * $rate, 100);
                        if ($product['stock'] === null) {
                            $partial = true;

                            continue;
                        }
                        if ($product['stock'] > 0 && $cashback > $baseline) {
                            $items[] = [
                                'name' => $product['product_name'],
                                'image' => $product['product_image'],
                                'price_vnd' => $product['product_price_vnd'],
                                'cashback_vnd' => $cashback,
                                'url' => "https://shopee.vn/product/{$product['shop_id']}/{$product['item_id']}",
                            ];
                        }
                    }
                    usort($items, static fn (array $a, array $b): int => $b['cashback_vnd'] <=> $a['cashback_vnd']
                        ?: $a['price_vnd'] <=> $b['price_vnd'] ?: strcmp($a['url'], $b['url']));
                    $snapshot = ['items' => $items, 'partial' => $partial];
                    Cache::put($key, $snapshot, $partial ? 45 : 120);

                    return $snapshot;
                });
            }
            if (! is_array($snapshot)) {
                ShopeeOfferDiagnostics::record(Stage::Comparison, Miss::LockBusy);

                return null;
            }

            return ['items' => array_slice($snapshot['items'], ($page - 1) * 3, 3),
                'baseline_cashback_vnd' => $baseline, 'has_more' => count($snapshot['items']) > $page * 3, 'partial' => $snapshot['partial']];
        } catch (Exception) {
            ShopeeOfferDiagnostics::record(Stage::Comparison, Miss::LookupException);

            return null;
        }
    }

    /**
     * Portal details use hundred-thousandths for amounts and fractions. Related cards
     * supply localized percentages, with the seller share already included in the total.
     *
     * @param  array<string, mixed>  $offer
     * @return array<string, mixed>|null
     */
    private function normalize(array $offer, ?Miss &$miss = null): ?array
    {
        $card = $offer['batch_item_for_item_card_full'] ?? [];
        if (! is_array($card)) {
            $miss = Miss::MalformedProduct;

            return null;
        }
        $itemId = $this->identifier($offer['item_id'] ?? null);
        $shopId = $this->identifier($card['shopid'] ?? null);
        $name = is_string($card['name'] ?? null) ? trim($card['name']) : '';
        $rawPrice = $this->units($card['price'] ?? null);
        $cardItemId = $this->identifier($card['itemid'] ?? null);
        if ($itemId === null || $shopId === null || $cardItemId !== $itemId
            || $name === '' || $rawPrice === null || ($card['currency'] ?? 'VND') !== 'VND') {
            $miss = $itemId !== null && $cardItemId !== null && $cardItemId !== $itemId ? Miss::ItemMismatch : Miss::MalformedProduct;

            return null;
        }
        $price = intdiv($rawPrice, 100000);
        $rates = $offer['commission_rate_detail'] ?? [];
        if (! is_array($rates)) {
            $miss = Miss::CommissionDetailMissing;

            return null;
        }
        $platform = $this->units($rates['shopee_commission_detail']['social_media_shop_base_exist_commission_rate'] ?? null);
        $seller = $this->units($rates['seller_commission_detail']['social_media_default_exist_commission_rate'] ?? $rates['seller_commission_rate'] ?? null);
        $rawCap = $rates['channel_cap']['exist_user']['social_media_cap'] ?? $rates['commission_cap'] ?? null;
        $capUnits = $this->units($rawCap);
        if ($rawCap !== null && $capUnits === null) {
            $miss = Miss::CapMalformed;

            return null;
        }
        // No verified convention for an absent/zero cap. Never assume unlimited platform commission.
        if ($rates !== [] && $platform > 0 && ($capUnits ?? 0) <= 0) {
            $miss = Miss::CapUnverified;

            return null;
        }
        $cap = $capUnits !== null && $capUnits > 0 ? intdiv($capUnits, 100000) : null;
        if ($rates === []) {
            $total = $this->percentUnits($offer['default_commission_rate'] ?? null);
            $seller = $this->percentUnits($offer['seller_commission_rate'] ?? null);
            $platform = $total !== null && $seller !== null ? $total - $seller : null;
        }
        if ($price <= 0 || $platform === null || $seller === null || $platform < 0 || $seller < 0
            || $platform > 100000 || $seller > 100000 || $platform + $seller > 100000) {
            $miss = $price <= 0 ? Miss::MalformedProduct : Miss::InvalidRates;

            return null;
        }

        $base = $price * (int) $platform;
        $shopee = $cap !== null ? min($base, $cap * 100000) : $base;
        $xtra = $price * (int) $seller;
        // Shopee reports VND commission rounded to the nearest dong (e.g. 21.054,88 -> 21.055).
        $roundVnd = static fn (int $units): int => intdiv($units + 50_000, 100_000);

        return [
            'item_id' => $itemId,
            'shop_id' => $shopId,
            'product_name' => mb_substr($name, 0, 500),
            'product_image' => OrderImageResolver::sanitizeUrl(is_string($card['image'] ?? null) ? $card['image'] : null),
            'product_price_vnd' => $price,
            'stock' => $this->units($card['stock'] ?? null),
            'product_rating' => is_numeric($card['item_rating']['rating_star'] ?? null) ? round((float) $card['item_rating']['rating_star'], 2) : null,
            'product_sales' => $this->units($card['historical_sold'] ?? null),
            'shop_name' => is_string($card['shop_name'] ?? null) ? mb_substr($card['shop_name'], 0, 255) : null,
            'cat_id' => $this->units($card['catid'] ?? null),
            'estimated_commission_rate' => round(($platform + $seller) / 1000, 3),
            'estimated_commission_vnd' => $roundVnd($shopee + $xtra),
            'shopee_rate_percent' => round($platform / 1000, 3),
            'seller_rate_percent' => round($seller / 1000, 3),
            'shopee_com_vnd' => $roundVnd($shopee),
            'seller_com_vnd' => $roundVnd($xtra),
            'is_xtra' => $seller > 0,
            'is_capped' => $shopee < $base,
            'cap_vnd' => $cap,
        ];
    }

    private function identifier(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $value) ? (string) $value : null;
    }

    private function units(mixed $value): ?int
    {
        if ((! is_int($value) && ! is_string($value)) || ! ctype_digit((string) $value)) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed !== false ? $parsed : null;
    }

    private function percentUnits(mixed $label): ?int
    {
        if (! is_string($label) || ! preg_match('/^\d{1,3}(?:[.,]\d{1,3})?%$/D', trim($label))) {
            return null;
        }

        return (int) round((float) str_replace(',', '.', trim($label, ' %')) * 1000);
    }
}
