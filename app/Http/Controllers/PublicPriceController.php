<?php

namespace App\Http\Controllers;

use App\Models\ProductSeoSnapshot;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PublicPriceController extends Controller
{
    public function index(Request $request): View
    {
        $products = ProductSeoSnapshot::query()->publiclyVisible()->latest('observed_at')->limit(100)->get();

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
        $summary = ['min' => $min, 'max' => $max, 'avg' => (int) round(array_sum($prices) / count($prices)), 'first' => $dates[0], 'last' => end($dates), 'points' => implode(' ', $chartPoints)];

        return view('seo.price-show', compact('product', 'summary'));
    }
}
