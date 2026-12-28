<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Services\ShopeeAffiliateService;
use App\Services\VoucherCatalog;
use App\Services\VoucherSyncService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\View\View;

class VoucherController extends Controller
{
    public function index(Request $request, VoucherSyncService $sync, ShopeeAffiliateService $affiliateService): View
    {
        $rawPage = $request->query('page');
        if ($rawPage !== null && (! is_scalar($rawPage) || preg_match('/^(?:[1-9][0-9]{0,3}|10000)$/D', (string) $rawPage) !== 1)) {
            abort(404);
        }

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
        $landing = $request->routeIs('vouchers.category') ? config('seo.voucher_categories')[$request->route('slug')] ?? null : null;
        abort_if($request->routeIs('vouchers.category') && ! $landing, 404);
        $category = $landing['category'] ?? $query['category'] ?? 'all';
        $categories = ['all' => 'Tất cả', 'platform' => 'Toàn sàn', 'vip' => 'VIP', 'shop' => 'Shop', 'shipping' => 'Freeship', 'service' => 'Dịch vụ', 'scan' => 'Scan & Pay', 'other' => 'Khác'];
        $snapshot = app(VoucherCatalog::class)->snapshot($sync);
        $items = $snapshot['items']->map(fn (array $item): array => $this->sanitizeVoucherItem($item));
        $sources = $snapshot['sources'];

        $items = $items->filter(function (array $item) use ($search, $type): bool {
            $matchSearch = $search === '' || $this->matchesSearch($item, $search);
            $matchType = match ($type) {
                'discount' => ($item['discount_value'] ?? 0) > 0 || ($item['discount_percentage'] ?? 0) > 0 || str_contains(mb_strtolower($item['title'].' '.($item['description'] ?? '')), 'giảm'),
                'coin' => ($item['coin_cap'] ?? 0) > 0 || ($item['coin_percentage'] ?? 0) > 0,
                default => true,
            };

            return $matchSearch && $matchType;
        });
        $activeCategoryCounts = $items->where('status', 'active')->countBy('category');
        $categoryCounts = $items->filter(fn (array $item): bool => $status === 'all' ? $item['status'] !== 'expired' : $item['status'] === $status)->countBy('category');
        $categoryCounts['all'] = $categoryCounts->sum();
        if ($category !== 'all') {
            $items = $items->where('category', $category);
        }
        $counts = $items->countBy('status');
        $items = $items->filter(fn (array $item): bool => $status === 'all' ? $item['status'] !== 'expired' : $item['status'] === $status)
            ->sortBy(fn (array $item): array => [array_search($item['status'], ['active', 'upcoming', 'unknown', 'expired'], true), $search !== '' && strcasecmp((string) $item['code'], $search) === 0 ? 0 : 1, ($item['status'] === 'upcoming' ? $item['starts_at'] : $item['ends_at']) ?? PHP_INT_MAX, $item['id']])->values();
        if ($landing) {
            $request->attributes->set('seo_voucher_landing', $landing);
            $request->attributes->set('seo_voucher_eligible', ($counts['active'] ?? 0) > 0);
        }
        $page = (int) ($query['page'] ?? 1);
        $perPage = AppSetting::current()->effectiveVouchersPerPage();
        $vouchers = new LengthAwarePaginator($items->forPage($page, $perPage)->values(), $items->count(), $perPage, $page, ['path' => $request->url(), 'query' => $request->only(['q', 'status', 'type', 'category'])]);

        abort_if($page > $vouchers->lastPage(), 404);

        $request->attributes->set('seo.pagination', [
            'prev' => $vouchers->previousPageUrl(),
            'next' => $vouchers->nextPageUrl(),
        ]);

        $shopeeVoucherUrl = $affiliateService->buildGeneralAffiliateUrl(
            'https://shopee.vn/m/ma-giam-gia',
            $request->user(),
            'voucher_hub',
        );

        return view('vouchers.index', [
            'landing' => $landing, 'vouchers' => $vouchers, 'counts' => $counts, 'search' => $search, 'status' => $status,
            'type' => $type, 'category' => $category, 'categories' => $categories, 'categoryCounts' => $categoryCounts, 'activeCategoryCounts' => $activeCategoryCounts, 'sources' => $sources, 'enabledSources' => $sync->enabledSources(),
            'shopeeVoucherUrl' => $shopeeVoucherUrl,
        ]);
    }

    private function matchesSearch(array $item, string $search): bool
    {
        $normalize = static function (string $value): string {
            $value = Str::lower(Str::ascii($value));
            $value = str_replace(['mien phi van chuyen', 'giam phi van chuyen'], 'freeship', $value);
            $value = preg_replace_callback('/(?<![a-z0-9])(\d+)\s*k\b/', static fn (array $m): string => (string) ((int) $m[1] * 1000), $value);
            $value = preg_replace('/(?<=\d)[.,](?=\d{3}(?:\D|$))/', '', $value);

            return trim(preg_replace('/\s+/', ' ', $value));
        };
        $haystack = $normalize(implode(' ', [$item['code'], $item['title'], $item['description'], $item['discount_value'] ?? '', $item['discount_percentage'] ?? '']));
        $needle = $normalize($search);

        if (ctype_digit($needle)) {
            return preg_match('/(?<!\\d)'.preg_quote($needle, '/').'(?!\\d)/', $haystack) === 1;
        }

        return $needle !== '' && str_contains($haystack, $needle);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function sanitizeVoucherItem(array $item): array
    {
        foreach (['title', 'coupon_description', 'description'] as $field) {
            if (! isset($item[$field]) || ! is_string($item[$field])) {
                continue;
            }

            $original = trim($item[$field]);
            $cleaned = $this->stripZeroVoucherClauses($this->removeBrandName($original));

            if ($field === 'title') {
                $item[$field] = $cleaned !== '' ? $cleaned : $original;
            } else {
                $item[$field] = $cleaned;
            }
        }

        return $item;
    }

    private function removeBrandName(string $text): string
    {
        $text = preg_replace('/\bShopeeVIP\b/iu', 'VIP', $text) ?? $text;
        $text = preg_replace('/\bShopee\b/iu', '', $text) ?? $text;

        return trim(preg_replace('/\s{2,}/u', ' ', $text) ?? $text);

    }

    private function stripZeroVoucherClauses(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $zeroNum = '(?<!\d)0(?:[.,]0+)?(?:\s*(?:vnđ|vnd|đồng|₫|đ|k|triệu))?(?!\p{L}|\d|[.,]\d)';
        $cleaned = (string) preg_replace('/\s*\(\s*tối\s+đa\s+'.$zeroNum.'\s*\)/iu', '', $text);
        $cleaned = (string) preg_replace('/\s*[-–—,:·]?\s*tối\s+đa\s*[: ]*\s*'.$zeroNum.'/iu', '', $cleaned);
        $cleaned = (string) preg_replace('/\s*[-–—,:·]?\s*(?:cho\s+|áp\s+dụng\s+cho\s+)?đơn(?:\s+hàng)?\s+(?:tối\s+thiểu|từ)\s*[: ]*\s*'.$zeroNum.'/iu', '', $cleaned);
        $cleaned = (string) preg_replace('/\s*·\s*(?:·\s*)+/u', ' · ', $cleaned);
        $cleaned = (string) preg_replace('/\s{2,}/u', ' ', $cleaned);

        return trim($cleaned, " \t\n\r\0\x0B-–—,·:");
    }
}
