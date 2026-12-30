<?php

namespace App\Http\Controllers;

use App\Exceptions\ShopeeLinkException;
use App\Models\AppSetting;
use App\Models\ProductSeoSnapshot;
use App\Services\SeoManager;
use App\Services\SeoProductCandidates;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeeProductMetadataService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class PublicPriceController extends Controller
{
    public function lookup(Request $request, ShopeeAffiliateService $affiliate, ShopeeProductMetadataService $metadata): View
    {
        $isCashback = $request->routeIs('seo.check-cashback', 'seo.check-cashback.submit');
        $result = null;
        $lookupError = null;
        $input = $this->normalizePrefill($request->query('product'), $affiliate);

        if ($request->isMethod('POST')) {
            $validated = $request->validate(
                ['input' => ['required', 'string', 'max:2048']],
                [
                    'input.required' => 'Vui lòng dán liên kết sản phẩm trước khi tra cứu.',
                    'input.string' => 'Liên kết sản phẩm không hợp lệ.',
                    'input.max' => 'Liên kết sản phẩm quá dài (tối đa 2.048 ký tự).',
                ],
            );
            $input = $validated['input'];
            try {
                $product = $affiliate->resolveUrl($affiliate->extractUrl($input));
                $settings = AppSetting::current();
                $rate = $request->user()?->effectiveCashbackRate($settings) ?? (int) $settings->default_cashback_rate;
                $data = $metadata->resolveMetadata($product['country'], $product['shop_id'], $product['item_id'], $product['product_slug_name'] ?? null, null, $rate);
                app(SeoProductCandidates::class)->capture($request, $product, $data);
                $snapshot = $product['country'] === 'vn' ? ProductSeoSnapshot::query()->publiclyVisible()
                    ->where('item_id', $product['item_id'])->where('shop_id', $product['shop_id'])->first() : null;
                $result = [
                    'history_url' => $snapshot?->isEligibleForSeo() ? route('seo.price.show', ['slug' => $snapshot->slug, 'itemId' => $snapshot->item_id]) : null,
                    'name' => $data['product_name'] ?? null,
                    'price' => $data['product_price_vnd'] ?? null,
                    'cashback' => $data['estimated_cashback_vnd'] ?? null,
                    'shop_id' => $product['shop_id'],
                    'country' => $product['country'],
                    'metadata_source' => $data['metadata_source'] ?? null,
                    'image' => $data['product_image'] ?? null,
                    'shop_name' => $data['shop_name'] ?? null,
                    'rating' => $data['product_rating'] ?? null,
                    'sales' => $data['product_sales'] ?? null,
                    'item_id' => $product['item_id'] ?? null,
                    'warning' => $data['data_warning'] ?? (isset($data['estimated_cashback_vnd'])
                        && ! in_array($data['metadata_source'] ?? null, ['portal_cookie', 'lg_worker'], true)
                        ? 'Ước tính tham khảo, chưa xác minh được ưu đãi từ tài khoản liên kết.' : null),
                    'url' => $product['clean_landing_url'],
                ];
            } catch (ShopeeLinkException $e) {
                $lookupError = $e->getMessage();
            }
        }

        return view('seo.shopping-lookup', compact('isCashback', 'result', 'lookupError', 'input'));
    }

    public function index(Request $request): View
    {
        $page = $request->query('page', '1');
        abort_unless(is_scalar($page) && preg_match('/^(?:[1-9][0-9]{0,3}|10000)$/D', (string) $page), 404);
        $pageNumber = (int) $page;
        $perPage = AppSetting::current()->effectivePriceHistoryPerPage();

        $products = ProductSeoSnapshot::query()
            ->eligibleForSeo()
            ->orderBy('id')
            ->paginate(
                $perPage,
                ['id', 'item_id', 'shop_id', 'slug', 'name', 'price_points', 'observed_at'],
                'page',
                $pageNumber,
            )
            ->withPath($request->url());

        abort_if($pageNumber > $products->lastPage(), 404);

        $request->attributes->set('seo.pagination', [
            'prev' => $products->previousPageUrl(),
            'next' => $products->nextPageUrl(),
        ]);

        $origin = app(SeoManager::class)->origin();
        $request->attributes->set('seo.items', $products->getCollection()->take(12)->map(
            static fn (ProductSeoSnapshot $item): array => [
                'name' => $item->publicName(),
                'url' => $origin.'/lich-su-gia-san-pham/'.$item->publicSlug(),
            ],
        )->values()->all());

        return view('seo.price-index', compact('products'));
    }

    public function show(Request $request, string $slug, string $itemId): View|RedirectResponse
    {
        $product = ProductSeoSnapshot::query()->publiclyVisible()->where('item_id', $itemId)->firstOrFail();
        if ($slug !== $product->slug) {
            return redirect()->route('seo.price.show', ['slug' => $product->slug, 'itemId' => $product->item_id], 301);
        }
        $request->attributes->set('seo_product', $product);

        $points = $product->price_points;
        abort_unless($product->isEligibleForSeo(), 404);
        ksort($points);

        $prices = array_values($points);
        $dates = array_keys($points);
        $count = count($prices);
        $min = min($prices);
        $max = max($prices);
        $isFlat = $max === $min;
        $span = max(1, $max - $min);

        $plotLeft = 72.0;
        $plotRight = 616.0;
        $plotTop = 24.0;
        $plotBottom = 164.0;
        $plotWidth = $plotRight - $plotLeft;
        $plotHeight = $plotBottom - $plotTop;
        $midY = ($plotTop + $plotBottom) / 2;

        $firstTime = strtotime($dates[0]) ?: 0;
        $lastTime = strtotime((string) end($dates)) ?: $firstTime;
        $duration = max(1, $lastTime - $firstTime);

        $coords = [];
        $polylinePoints = [];
        $minCoord = null;
        $maxCoord = null;
        $minDate = $dates[0];
        $maxDate = $dates[0];

        foreach ($points as $date => $price) {
            $time = strtotime($date) ?: $firstTime;
            $x = $count === 1
                ? $plotLeft + $plotWidth / 2
                : $plotLeft + $plotWidth * ($time - $firstTime) / $duration;
            $y = $isFlat
                ? $midY
                : $plotBottom - $plotHeight * ($price - $min) / $span;

            $coord = ['x' => round($x, 2), 'y' => round($y, 2), 'date' => $date, 'price' => $price];
            $coords[] = $coord;
            $polylinePoints[] = sprintf('%.2F,%.2F', $coord['x'], $coord['y']);

            if ($minCoord === null && $price === $min) {
                $minCoord = $coord;
                $minDate = $date;
            }
            if ($maxCoord === null && $price === $max) {
                $maxCoord = $coord;
                $maxDate = $date;
            }
        }

        $latestCoord = $coords[$count - 1];
        $areaPath = '';
        if ($count > 1) {
            $segments = array_map(
                static fn (array $pt, int $idx): string => sprintf('%s %.2F %.2F', $idx === 0 ? 'M' : 'L', $pt['x'], $pt['y']),
                $coords,
                array_keys($coords),
            );
            $areaPath = implode(' ', $segments)
                .sprintf(' L %.2F %.2F L %.2F %.2F Z', $latestCoord['x'], $plotBottom, $coords[0]['x'], $plotBottom);
        }

        $midPrice = (int) round(($min + $max) / 2);
        $summary = [
            'min' => $min,
            'max' => $max,
            'avg' => (int) round(array_sum($prices) / $count),
            'first' => $dates[0],
            'last' => (string) end($dates),
            'first_label' => $this->formatDateLabel($dates[0]),
            'last_label' => $this->formatDateLabel((string) end($dates)),
            'min_date_label' => $this->formatDateLabel($minDate),
            'max_date_label' => $this->formatDateLabel($maxDate),
            'points' => implode(' ', $polylinePoints),
            'area_path' => $areaPath,
            'is_flat' => $isFlat,
            'latest' => (int) end($prices),
            'count' => $count,
            'y_max_label' => $this->formatAxisPrice($max, $max - $min),
            'y_mid_label' => $this->formatAxisPrice($midPrice, $max - $min),
            'y_min_label' => $this->formatAxisPrice($min, $max - $min),
            'min_coord' => $minCoord,
            'max_coord' => $maxCoord,
            'latest_coord' => $latestCoord,
        ];

        $relatedProducts = ProductSeoSnapshot::query()
            ->eligibleForSeo()
            ->whereKeyNot($product->getKey())
            ->latest('observed_at')
            ->limit(6)
            ->get();

        return view('seo.price-show', compact('product', 'points', 'summary', 'relatedProducts'));
    }

    private function normalizePrefill(mixed $prefill, ShopeeAffiliateService $affiliate): string
    {
        if (! is_string($prefill) || trim($prefill) === '') {
            return '';
        }

        try {
            $parsed = $affiliate->parseCleanProductUrl($affiliate->extractUrl($prefill));
        } catch (ShopeeLinkException) {
            return '';
        }

        return $parsed['clean_landing_url'] ?? '';
    }

    private function formatDateLabel(string $isoDate): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $isoDate) === 1) {
            return Carbon::createFromFormat('Y-m-d', $isoDate)->format('d/m/Y');
        }

        return $isoDate;
    }

    private function formatAxisPrice(int $value, int $range): string
    {
        if ($value < 1000 || $range < 2000) {
            return number_format($value, 0, ',', '.').'đ';
        }
        if ($value >= 1_000_000) {
            $decimals = $range < 50_000 ? 3 : ($range < 300_000 ? 2 : 1);

            return rtrim(rtrim(number_format($value / 1_000_000, $decimals, ',', '.'), '0'), ',').'tr';
        }
        if ($range < 10_000) {
            return rtrim(rtrim(number_format($value / 1000, 1, ',', '.'), '0'), ',').'k';
        }

        return number_format((int) round($value / 1000), 0, ',', '.').'k';
    }
}
