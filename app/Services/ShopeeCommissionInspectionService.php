<?php

namespace App\Services;

use App\Exceptions\ShopeeLinkException;
use App\Models\AppSetting;
use App\Support\ShopeeOfferObservation;
use Illuminate\Validation\ValidationException;

class ShopeeCommissionInspectionService
{
    public function __construct(
        private readonly ShopeeAffiliateService $affiliate,
        private readonly ShopeeProductMetadataService $metadata,
    ) {}

    /** @return array<string, mixed> */
    public function inspect(string $productInput): array
    {
        abort_unless((bool) auth('admin')->user()?->is_admin, 403);

        $input = trim($productInput);
        if ($input === '' || mb_strlen($input) > 2048) {
            throw ValidationException::withMessages(['productInput' => 'Vui lòng nhập link sản phẩm Shopee Việt Nam đầy đủ, tối đa 2.048 ký tự.']);
        }

        // Resolve identifiers locally only. The pasted URL is never fetched, followed, or used as an API host.
        try {
            $url = $this->affiliate->extractUrl($input);
            $parts = parse_url($url);
            if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
                throw new ShopeeLinkException('Invalid product URL.', 'BAD_URL');
            }
            $product = $this->affiliate->parseCleanProductUrl($url);
        } catch (ShopeeLinkException) {
            $product = null;
        }

        if ($product === null || $product['country'] !== 'vn') {
            throw ValidationException::withMessages(['productInput' => 'Hãy dán link đầy đủ của sản phẩm Shopee Việt Nam (không dùng link rút gọn hoặc link ngoài Shopee).']);
        }

        $rate = (int) AppSetting::current()->default_cashback_rate;
        if ($rate < 0 || $rate > 100) {
            throw ValidationException::withMessages(['productInput' => 'Tỉ lệ hoàn tiền mặc định chưa hợp lệ. Vui lòng kiểm tra cấu hình hoàn tiền.']);
        }
        $observation = new ShopeeOfferObservation;
        $data = $this->metadata->resolveMetadata(
            'vn',
            $product['shop_id'],
            $product['item_id'],
            $product['product_slug_name'] ?? null,
            userCashbackRate: $rate,
            observation: $observation,
        );

        $source = $data['metadata_source'] ?? null;
        $verified = $observation->verified && in_array($source, ['portal_cookie', 'lg_worker'], true);
        $reference = in_array($source, ['open_api', 'data_api'], true);
        $status = $verified ? 'verified' : ($reference ? 'reference' : 'unavailable');
        $total = $verified || $reference ? $this->vnd($data['estimated_commission_vnd'] ?? null) : null;
        $cashback = $verified ? $this->vnd($data['estimated_cashback_vnd'] ?? null) : null;
        $name = $data['product_name'] ?? null;

        // Explicit allowlist: never serialize the account observation, metadata envelope, or provider errors.
        return [
            'status' => $status,
            'reason' => $verified ? null : $observation->missReason?->value,
            'reason_stage' => $verified ? null : $observation->missStage?->value,
            'source' => $verified || $reference || in_array($source, ['slug', 'id_only'], true) ? $source : null,
            'affiliate_masked' => $observation->affiliateMasked,
            'cache_hit' => $observation->cacheHit,
            'product_name' => is_string($name) && $name !== '' ? mb_substr($name, 0, 500) : null,
            'shop_id' => $product['shop_id'],
            'item_id' => $product['item_id'],
            'price_vnd' => $verified || $reference ? $this->vnd($data['product_price_vnd'] ?? null) : null,
            'platform_rate_percent' => $verified ? $this->percent($data['shopee_rate_percent'] ?? null) : null,
            'platform_amount_vnd' => $verified ? $this->vnd($data['shopee_com_vnd'] ?? null) : null,
            'seller_rate_percent' => $verified ? $this->percent($data['seller_rate_percent'] ?? null) : null,
            'seller_amount_vnd' => $verified ? $this->vnd($data['seller_com_vnd'] ?? null) : null,
            'cap_vnd' => $verified ? $observation->capVnd : null,
            'total_rate_percent' => $verified || $reference ? $this->percent($data['estimated_commission_rate'] ?? null) : null,
            'total_commission_vnd' => $total,
            'cashback_rate_percent' => $rate,
            'cashback_vnd' => $cashback,
            'retained_vnd' => $total !== null && $cashback !== null && $cashback <= $total ? $total - $cashback : null,
            'is_capped' => $verified && is_bool($data['is_capped'] ?? null) ? $data['is_capped'] : null,
            'checked_at' => now('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s'),
        ];
    }

    private function vnd(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private function percent(mixed $value): ?float
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 100
            ? (float) $value : null;
    }
}
