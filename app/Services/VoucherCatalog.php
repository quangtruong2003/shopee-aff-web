<?php

namespace App\Services;

use App\Models\VoucherFeed;

class VoucherCatalog
{
    public function snapshot(VoucherSyncService $sync): array
    {
        $now = now();
        $feeds = VoucherFeed::query()->whereIn('source', $sync->enabledSources())->get()->keyBy('source');
        $items = collect();
        $knownCodes = [];
        $sources = [];
        foreach (['accesstrade', 'addlivetag'] as $source) {
            $feed = $feeds->get($source);
            if (! $feed) {
                continue;
            }
            $stale = $feed->synced_at->lt($now->copy()->subMinutes(config('vouchers.fresh_minutes')));
            $tooOld = $feed->synced_at->lt($now->copy()->subHours(config('vouchers.retention_hours')));
            $sources[] = ['name' => $source, 'time' => $feed->synced_at, 'stale' => $stale, 'too_old' => $tooOld];
            if ($tooOld) {
                continue;
            }
            foreach ($feed->items as $item) {
                if (! is_array($item) || empty($item['id']) || ! is_string($item['title'] ?? null)) {
                    continue;
                }
                $item += ['code' => '', 'description' => '', 'starts_at' => null, 'ends_at' => null, 'percentage_used' => null, 'source' => $source];
                $code = mb_strtoupper($item['code'] ?? '');
                if ($source === 'addlivetag' && $code !== '' && isset($knownCodes[$code])) {
                    continue;
                }
                $endDateOnly = $item['end_date_only'] ?? false;
                $startDateOnly = $item['start_date_only'] ?? false;
                $dayStart = $now->copy()->timezone('Asia/Ho_Chi_Minh')->startOfDay()->timestamp;
                $state = match (true) {
                    $item['ends_at'] !== null && ($endDateOnly ? $item['ends_at'] < $dayStart : $item['ends_at'] <= $now->timestamp) => 'expired',
                    $stale => 'unknown',
                    $item['starts_at'] !== null && $item['starts_at'] > $now->timestamp => 'upcoming',
                    ($endDateOnly && $item['ends_at'] === $dayStart) || ($startDateOnly && $item['starts_at'] === $dayStart) => 'unknown',
                    $item['starts_at'] !== null && $item['ends_at'] !== null => 'active',
                    default => 'unknown',
                };
                if ($state === 'active' && ($item['percentage_used'] ?? 0) >= 100) {
                    $state = 'expired';
                }
                if ($source === 'accesstrade' && $code !== '' && in_array($state, ['active', 'upcoming'], true)) {
                    $knownCodes[$code] = true;
                }
                $item['status'] = $state;
                $item['stale'] = $stale;
                $item['category'] = $this->category($item);
                $items->push($item);
            }
        }

        return ['items' => $items->unique('id'), 'sources' => $sources];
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
            preg_match('/\b(?:shopee\s*vip|svip)\b/u', $title) === 1 => 'vip',
            preg_match('/(?:scan\s*(?:&|and|và)\s*pay)/u', $title) === 1 => 'scan',
            preg_match('/(?:nạp điện thoại|nạp thẻ|thanh toán hóa đơn|thanh toán hoá đơn)/u', $title) === 1 => 'service',
            preg_match('/(?:freeship|miễn phí vận chuyển|giảm phí vận chuyển)/u', $title) === 1 => 'shipping',
            preg_match('/(?:toàn sàn|shopee debut|shopee live|shopee video|shopee mall)/u', $title) === 1 => 'platform',
            $item['source'] === 'accesstrade' && preg_match('/^\[[^\]]+\]/u', $title) === 1 => 'shop',
            default => 'other',
        };
    }
}
