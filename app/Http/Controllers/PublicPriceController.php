<?php

namespace App\Http\Controllers;

use App\Exceptions\ShopeeLinkException;
use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ProductSeoSnapshot;
use App\Services\SeoProductCandidates;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeeProductMetadataService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PublicPriceController extends Controller
{
    public function lookup(Request $request, ShopeeAffiliateService $affiliate, ShopeeProductMetadataService $metadata): View
    {
        $isCashback = $request->routeIs('seo.check-cashback', 'seo.check-cashback.submit');
        $result = null;
        $lookupError = null;
        $prefill = $request->query('product');
        $input = is_string($prefill) && preg_match('~^https://shopee\\.vn/product/[0-9]{1,20}/[0-9]{1,20}$~D', $prefill) ? $prefill : '';

        if ($request->isMethod('POST')) {
            $validated = $request->validate(['input' => ['required', 'string', 'max:2048']]);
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
                    'name' => $data['product_name'],
                    'price' => $data['product_price_vnd'],
                    'cashback' => $data['estimated_cashback_vnd'],
                    'warning' => $data['data_warning'],
                    'url' => $product['clean_landing_url'],
                ];
            } catch (ShopeeLinkException $e) {
                $lookupError = $e->getMessage();
            }
        }

        $guides = $this->guides($isCashback ? 'hoan-tien' : 'lich-su-gia');

        return view('seo.shopping-lookup', compact('isCashback', 'result', 'lookupError', 'input', 'guides'));
    }

    public function index(Request $request): View
    {
        $page = $request->query('page', '1');
        abort_unless(is_scalar($page) && preg_match('/^(?:[1-9][0-9]{0,3}|10000)$/D', (string) $page), 404);
        $products = ProductSeoSnapshot::query()->publiclyVisible()->orderBy('id')->paginate(50);
        abort_if((int) $page > $products->lastPage(), 404);
        $products->setCollection($products->getCollection()->filter(fn (ProductSeoSnapshot $product): bool => $product->isEligibleForSeo())->values());

        $guides = $this->guides('lich-su-gia');

        return view('seo.price-index', compact('products', 'guides'));
    }

    private function guides(string $category): Collection
    {
        return Article::query()->publiclyVisible()->whereHas('category', fn ($query) => $query->where('slug', $category))
            ->latest('published_at')->orderByDesc('id')->limit(3)->get(['id', 'slug', 'title']);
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
        $min = min($prices);
        $max = max($prices);
        $span = max(1, $max - $min);
        $dates = array_keys($points);
        $firstTime = strtotime($dates[0]);
        $duration = max(1, strtotime(end($dates)) - $firstTime);
        $chartPoints = [];
        foreach ($points as $date => $price) {
            $x = 32 + 576 * (strtotime($date) - $firstTime) / $duration;
            $y = 160 - 136 * ($price - $min) / $span;
            $chartPoints[] = sprintf('%.2F,%.2F', $x, $y);
        }
        $summary = ['min' => $min, 'max' => $max, 'avg' => (int) round(array_sum($prices) / count($prices)), 'first' => $dates[0], 'last' => end($dates), 'points' => implode(' ', $chartPoints), 'latest' => end($prices), 'count' => count($prices)];

        $guides = $this->guides('lich-su-gia');

        return view('seo.price-show', compact('product', 'summary', 'guides'));
    }
}
