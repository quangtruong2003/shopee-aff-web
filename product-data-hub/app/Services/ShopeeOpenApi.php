<?php

namespace App\Services;

use App\Models\HubSetting;
use App\Models\Product;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class ShopeeOpenApi
{
    public const ENDPOINT = 'https://open-api.affiliate.shopee.vn/graphql';

    public function fetch(int $itemId, ?int $shopId, HubSetting $settings): array
    {
        if (! $settings->open_api_app_id || ! $settings->open_api_secret) {
            return ['status' => 'unconfigured', 'message' => 'Chưa cấu hình App ID và Secret.'];
        }

        $payload = json_encode(['query' => "query { productOfferV2(itemId: {$itemId}, listType: 0, limit: 1) { nodes { itemId shopId productName imageUrl priceMin priceMax ratingStar sales shopName commissionRate } } }"], JSON_THROW_ON_ERROR);
        $appId = $settings->open_api_app_id;
        $timestamp = now()->timestamp;
        $signature = hash('sha256', $appId.$timestamp.$payload.$settings->open_api_secret);

        try {
            $response = Http::withoutRedirecting()->connectTimeout(1.5)->timeout(4)
                ->withHeaders(['Authorization' => "SHA256 Credential={$appId}, Timestamp={$timestamp}, Signature={$signature}"])
                ->acceptJson()
                ->withBody($payload, 'application/json')
                ->post(self::ENDPOINT);
        } catch (HttpClientException) {
            return ['status' => 'failed', 'message' => 'Không kết nối được Shopee Open API.'];
        }

        if (! $response->successful()) {
            return ['status' => 'failed', 'message' => 'Shopee Open API trả HTTP '.$response->status().'.'];
        }

        if ($response->json('errors') || ! is_array($nodes = $response->json('data.productOfferV2.nodes'))) {
            return ['status' => 'failed', 'message' => 'Shopee từ chối truy vấn GraphQL hoặc trả về dữ liệu sai định dạng.'];
        }

        $node = $nodes[0] ?? null;
        if (! is_array($node)) {
            return ['status' => 'not_found', 'message' => 'Kết nối thành công. Shopee không trả ưu đãi cho item_id này.'];
        }

        $upstreamItem = filter_var($node['itemId'] ?? null, FILTER_VALIDATE_INT);
        $upstreamShop = filter_var($node['shopId'] ?? null, FILTER_VALIDATE_INT);
        if ($upstreamItem !== $itemId || $upstreamShop < 1 || ($shopId !== null && $upstreamShop !== $shopId)) {
            return ['status' => 'failed', 'message' => 'Shopee trả về mã sản phẩm hoặc mã shop không khớp.'];
        }

        $rate = $this->number($node['commissionRate'] ?? null, 1);
        $price = $this->number($node['priceMin'] ?? $node['priceMax'] ?? null, PHP_INT_MAX / 2);
        $sales = $this->number($node['sales'] ?? null, 4294967295);
        $rating = $this->number($node['ratingStar'] ?? null, 5);
        $image = $this->label($node['imageUrl'] ?? null, 500);
        $data = [
            'shop_id' => $upstreamShop,
            'product_name' => $this->label($node['productName'] ?? null, 500),
            'image_url' => $image && Validator::make(['image' => $image], ['image' => 'url:https,http'])->passes() ? $image : null,
            'price_vnd' => $price === null ? null : (int) round($price),
            'rating' => $rating === null ? null : round($rating, 2),
            'sales' => $sales === null ? null : (int) $sales,
            'shop_name' => $this->label($node['shopName'] ?? null, 255),
            'commission_rate' => $rate === null ? null : round($rate * 100, 2),
            'commission_vnd' => $rate === null || $price === null ? null : (int) round($rate * $price),
        ];

        if (Validator::make($data, ['product_name' => 'required|string|max:500'] + Product::fieldRules())->fails()) {
            return ['status' => 'failed', 'message' => 'Shopee trả về bản ghi sản phẩm sai định dạng.'];
        }

        return ['status' => 'success', 'message' => 'Kết nối thành công.', 'product' => $data];
    }

    private function number(mixed $value, float $max): ?float
    {
        return is_numeric($value) && $value >= 0 && $value <= $max ? (float) $value : null;
    }

    private function label(mixed $value, int $length): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $length) : null;
    }
}
