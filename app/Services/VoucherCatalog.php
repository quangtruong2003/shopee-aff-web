<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\VoucherFeed;

class VoucherCatalog
{
    private const STATUS_RANK = ['expired' => 0, 'unknown' => 1, 'upcoming' => 2, 'active' => 3];

    public function snapshot(VoucherSyncService $sync): array
    {
        $now = now();
        $timestamp = $now->timestamp;
        $dayStart = $now->copy()->timezone('Asia/Ho_Chi_Minh')->startOfDay()->timestamp;
        $settings = AppSetting::current();
        $freshMinutes = $settings->effectiveVoucherFreshMinutes();
        $retentionHours = $settings->effectiveVoucherRetentionHours();
        $feeds = VoucherFeed::query()->whereIn('source', $sync->enabledSources())->get()->keyBy('source');
        $items = collect();
        $knownCodes = [];
        $knownIds = [];
        $sources = [];
        foreach (['accesstrade', 'addlivetag'] as $source) {
            $feed = $feeds->get($source);
            if (! $feed) {
                continue;
            }
            $syncedAt = $feed->synced_at;
            $freshUntil = $syncedAt->copy()->addMinutes($freshMinutes)->timestamp;
            $retainUntil = $syncedAt->copy()->addHours($retentionHours)->timestamp;
            $stale = $syncedAt->lt($now->copy()->subMinutes($freshMinutes));
            $tooOld = $syncedAt->lt($now->copy()->subHours($retentionHours));
            $sources[] = ['name' => $source, 'time' => $syncedAt, 'stale' => $stale, 'too_old' => $tooOld];
            if ($tooOld) {
                continue;
            }
            foreach ($feed->items as $item) {
                if (! is_array($item) || empty($item['id']) || ! is_string($item['title'] ?? null)) {
                    continue;
                }
                $item += [
                    'code' => '',
                    'description' => '',
                    'starts_at' => null,
                    'ends_at' => null,
                    'discount_value' => null,
                    'discount_percentage' => null,
                    'percentage_used' => null,
                    'coin_cap' => null,
                    'coin_percentage' => null,
                    'start_date_only' => false,
                    'end_date_only' => false,
                    'coupon_description' => null,
                    'image_url' => null,
                    'source' => $source,
                ];
                $code = mb_strtoupper($item['code'] ?? '');
                $endDateOnly = $item['end_date_only'] ?? false;
                $startDateOnly = $item['start_date_only'] ?? false;
                $state = match (true) {
                    $item['ends_at'] !== null && ($endDateOnly ? $item['ends_at'] < $dayStart : $item['ends_at'] <= $timestamp) => 'expired',
                    $stale => 'unknown',
                    $item['starts_at'] !== null && $item['starts_at'] > $timestamp => 'upcoming',
                    ($endDateOnly && $item['ends_at'] === $dayStart) || ($startDateOnly && $item['starts_at'] === $dayStart) => 'unknown',
                    $item['starts_at'] !== null && $item['ends_at'] !== null => 'active',
                    default => 'unknown',
                };
                if (! $stale && in_array($state, ['active', 'unknown'], true) && ($item['percentage_used'] ?? 0) >= 100) {
                    $state = 'expired';
                }
                $item['status'] = $state;
                $item['expired_reason'] = $state === 'expired' ? (($item['ends_at'] !== null && ($endDateOnly ? $item['ends_at'] < $dayStart : $item['ends_at'] <= $timestamp)) ? 'time' : 'usage') : null;
                $item['fresh_until'] = $freshUntil;
                $item['retain_until'] = $retainUntil;
                $item['stale'] = $stale;
                $item['category'] = $this->category($item);

                // Cross-source voucher codes are deduplicated by status priority:
                // active > upcoming > unknown > expired (ties keep Accesstrade).
                if ($source === 'addlivetag' && $code !== '' && isset($knownCodes[$code])) {
                    $existing = $knownCodes[$code];
                    if ((self::STATUS_RANK[$state] ?? 0) > $existing['rank']) {
                        $items->put($existing['index'], $item);
                        $knownCodes[$code]['rank'] = self::STATUS_RANK[$state] ?? 0;
                        $knownIds[$item['id']] = true;
                    }

                    continue;
                }
                if (! isset($knownIds[$item['id']])) {
                    $knownIds[$item['id']] = true;
                    if ($source === 'accesstrade' && $code !== '') {
                        $knownCodes[$code] = [
                            'index' => $items->count(),
                            'rank' => self::STATUS_RANK[$state] ?? 0,
                        ];
                    }
                    $items->push($item);
                }
            }
        }

        $seenOffers = [];
        $items = $items->sortBy(fn (array $item): array => [
            $item['stale'] ? 1 : 0,
            -$item['fresh_until'],
            array_search($item['status'], ['expired', 'unknown', 'upcoming', 'active'], true),
            $item['source'] === 'accesstrade' ? 0 : 1,
        ])->filter(function (array $item) use (&$seenOffers): bool {
            $key = empty($item['code']) ? $item['id'] : hash('sha256', json_encode([
                mb_strtoupper($item['code']), $item['title'], $item['description'], $item['category'],
                $item['starts_at'], $item['ends_at'], $item['start_date_only'] ?? false, $item['end_date_only'] ?? false,
                $item['discount_value'] ?? null, $item['discount_percentage'] ?? null,
                $item['coin_cap'] ?? null, $item['coin_percentage'] ?? null,
            ], JSON_THROW_ON_ERROR));
            if (isset($seenOffers[$key])) {
                return false;
            }
            $seenOffers[$key] = true;

            return true;
        })->values();

        $conflicts = [];
        $groups = $items->filter(fn (array $item): bool => filled($item['code']) && $item['starts_at'] !== null && $item['ends_at'] !== null)
            ->groupBy(fn (array $item): string => hash('sha256', json_encode([
                mb_strtoupper($item['code']), $item['title'], $item['description'], $item['category'],
                $item['discount_value'] ?? null, $item['discount_percentage'] ?? null,
                $item['coin_cap'] ?? null, $item['coin_percentage'] ?? null,
            ], JSON_THROW_ON_ERROR)));
        foreach ($groups as $group) {
            $ordered = $group->sortBy('starts_at')->values();
            $previous = null;
            $previousEnd = 0;
            foreach ($ordered as $item) {
                $end = $item['ends_at'] + (($item['end_date_only'] ?? false) ? 86400 : 0);
                if ($previous !== null && $item['starts_at'] < $previousEnd) {
                    $conflicts[$previous['id']] = true;
                    $conflicts[$item['id']] = true;
                }
                if ($end > $previousEnd) {
                    $previous = $item;
                    $previousEnd = $end;
                }
            }
        }
        $items = $items->map(function (array $item) use ($conflicts): array {
            $item['conflicting_dates'] = isset($conflicts[$item['id']]);
            if ($item['conflicting_dates'] && $item['status'] !== 'expired') {
                $item['status'] = 'unknown';
            }

            return $item;
        });

        return ['items' => $items, 'sources' => $sources];
    }

    public function eligibleCategories(VoucherSyncService $sync): array
    {
        $snapshot = $this->snapshot($sync);

        return $snapshot['items']->filter(fn (array $item): bool => $item['status'] === 'active')
            ->countBy('category')->filter(fn (int $count): bool => $count >= 1)->keys()->all();
    }

    private function category(array $item): string
    {
        // Classify only from explicit source labels, never from guessed voucher codes.
        $title = mb_strtolower($item['title']);

        return match (true) {
            preg_match('/\b(?:shopee\s*vip|svip|vip)\b/u', $title) === 1 => 'vip',
            preg_match('/(?:scan\s*(?:&|and|và)\s*pay)/u', $title) === 1 => 'scan',
            preg_match('/(?:nạp điện thoại|nạp thẻ|thanh toán hóa đơn|thanh toán hoá đơn)/u', $title) === 1 => 'service',
            preg_match('/(?:freeship|miễn phí vận chuyển|giảm phí vận chuyển)/u', $title) === 1 => 'shipping',
            preg_match('/(?:toàn sàn|shopee debut|shopee live|shopee video|shopee mall)/u', $title) === 1 => 'platform',
            $item['source'] === 'accesstrade' && preg_match('/^\[[^\]]+\]/u', $title) === 1 => 'shop',
            default => 'other',
        };
    }
}
