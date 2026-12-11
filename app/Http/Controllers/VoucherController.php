<?php

namespace App\Http\Controllers;

use App\Models\VoucherFeed;
use App\Services\VoucherSyncService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class VoucherController extends Controller
{
    public function index(Request $request, VoucherSyncService $sync): View
    {
        $query = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:all,active,upcoming,unknown,expired'],
            'type' => ['nullable', 'in:all,discount,coin'],
            'category' => ['nullable', 'in:all,platform,vip,shop,shipping,service,scan,other'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $search = trim($query['q'] ?? '');
        $status = $query['status'] ?? 'all';
        $type = $query['type'] ?? 'all';
        $category = $query['category'] ?? 'all';
        $categories = ['all' => 'Tất cả', 'platform' => 'Shopee', 'vip' => 'ShopeeVIP', 'shop' => 'Shop', 'shipping' => 'Freeship', 'service' => 'Nạp điện thoại & Dịch vụ', 'scan' => 'Scan & Pay', 'other' => 'Khác'];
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

        $items = $items->unique('id')->filter(function (array $item) use ($search, $type): bool {
            $matchSearch = $search === '' || mb_stripos(implode(' ', [$item['code'], $item['title'], $item['description']]), $search) !== false;
            $matchType = match ($type) {
                'discount' => ($item['discount_value'] ?? 0) > 0 || ($item['discount_percentage'] ?? 0) > 0 || str_contains(mb_strtolower($item['title'].' '.($item['description'] ?? '')), 'giảm'),
                'coin' => ($item['coin_cap'] ?? 0) > 0 || ($item['coin_percentage'] ?? 0) > 0,
                default => true,
            };

            return $matchSearch && $matchType;
        });
        $categoryCounts = $items->filter(fn (array $item): bool => $status === 'all' ? $item['status'] !== 'expired' : $item['status'] === $status)->countBy('category');
        $categoryCounts['all'] = $categoryCounts->sum();
        if ($category !== 'all') {
            $items = $items->where('category', $category);
        }
        $counts = $items->countBy('status');
        $items = $items->filter(fn (array $item): bool => $status === 'all' ? $item['status'] !== 'expired' : $item['status'] === $status)
            ->sortBy(fn (array $item): array => [array_search($item['status'], ['active', 'upcoming', 'unknown', 'expired'], true), $item['ends_at'] ?? PHP_INT_MAX, $item['id']])->values();
        $page = (int) ($query['page'] ?? 1);
        $vouchers = new LengthAwarePaginator($items->forPage($page, 24)->values(), $items->count(), 24, $page, ['path' => $request->url(), 'query' => $request->only(['q', 'status', 'type', 'category'])]);

        return view('vouchers.index', [
            'vouchers' => $vouchers, 'counts' => $counts, 'search' => $search, 'status' => $status,
            'type' => $type, 'category' => $category, 'categories' => $categories, 'categoryCounts' => $categoryCounts, 'sources' => $sources, 'enabledSources' => $sync->enabledSources(),
        ]);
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
