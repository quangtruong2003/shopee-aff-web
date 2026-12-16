<?php

namespace App\Services;

use App\Exceptions\ShopeeLinkException;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\LegalDocument;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class ShoppingService
{
    public function __construct(private ShopeeAffiliateService $affiliate, private AddLiveTagClient $data, private VoucherCatalog $catalog, private VoucherSyncService $voucherSync) {}

    public function requireTerms(User $user): void
    {
        abort_unless(LegalDocument::hasAccepted($user), 403, 'Vui lòng chấp thuận điều khoản trước khi đổi link.');
    }

    public function bulkEnabled(): bool
    {
        return TelegramRuntime::enabled('shopping_bulk_enabled');
    }

    public function convert(User $user, string $input, string $source): array
    {
        try {
            $result = $this->convertRaw($user, $input, $source);
        } catch (ShopeeLinkException $e) {
            throw ValidationException::withMessages(['input' => $e->getMessage()]);
        }

        return $this->conversionData($result);
    }

    public function convertRaw(User $user, string $input, string $source): array
    {
        $this->requireTerms($user);
        $key = 'shopping-convert:'.$user->id;
        abort_if(RateLimiter::tooManyAttempts($key, 30), 429, 'Bạn đã đạt giới hạn đổi link. Vui lòng thử lại sau.');
        RateLimiter::hit($key, 60);

        return $this->affiliate->convertForUser(input: $input, user: $user, source: $source);
    }

    public function conversionData(array $result): array
    {
        return [...$this->linkData($result['converted_link']),
            'estimated_cashback_vnd' => $result['estimated_cashback_vnd'] ?? null,
            'data_warning' => ! empty($result['data_warning']) ? 'Dữ liệu sản phẩm có thể chưa được cập nhật.' : null,
            'metadata_source' => $result['metadata_source'] ?? 'id_only',
        ];
    }

    public function history(User $user, array $filters): array
    {
        $query = $user->convertedLinks()->latest('id');
        if (filled($filters['q'] ?? null)) {
            $term = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']);
            $query->where(fn ($q) => $q->whereRaw("product_name LIKE ? ESCAPE '!'", ['%'.$term.'%'])->orWhere('item_id', $filters['q']));
        }
        if (filled($filters['source'] ?? null)) {
            $query->where('source', $filters['source']);
        }
        if (filled($filters['from'] ?? null)) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'], 'Asia/Ho_Chi_Minh')->startOfDay()->setTimezone(config('app.timezone')));
        }
        if (filled($filters['to'] ?? null)) {
            $query->where('created_at', '<', Carbon::parse($filters['to'], 'Asia/Ho_Chi_Minh')->addDay()->startOfDay()->setTimezone(config('app.timezone')));
        }
        $page = $query->simplePaginate(15, ['*'], 'page', $filters['page'] ?? 1);

        return ['items' => $page->getCollection()->map(fn (ConvertedLink $link) => $this->linkData($link))->values(), 'has_more' => $page->hasMorePages()];
    }

    public function ownedLink(User $user, int $id): ConvertedLink
    {
        return $user->convertedLinks()->whereKey($id)->firstOrFail();
    }

    public function saveFavorite(User $user, int $linkId): void
    {
        DB::transaction(function () use ($user, $linkId): void {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($user);
            $this->requireTerms($user);
            $link = $this->ownedLink($user, $linkId);
            DB::table('shopping_favorites')->upsert([[
                'user_id' => $user->id, 'country' => $link->country, 'shop_id' => $link->shop_id, 'item_id' => $link->item_id,
                'converted_link_id' => $link->id, 'created_at' => now(), 'updated_at' => now(),
            ]], ['user_id', 'country', 'shop_id', 'item_id'], ['converted_link_id', 'updated_at']);
        });
    }

    public function removeFavorite(User $user, int $linkId): void
    {
        DB::transaction(function () use ($user, $linkId): void {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($user);
            $link = $this->ownedLink($user, $linkId);
            DB::table('shopping_favorites')->where('user_id', $user->id)->where('country', $link->country)
                ->where('shop_id', $link->shop_id)->where('item_id', $link->item_id)->delete();
        });
    }

    public function setPriceAlert(User $user, int $linkId, bool $enabled): void
    {
        DB::transaction(function () use ($user, $linkId, $enabled): void {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($user);
            $this->requireTerms($user);
            $link = $this->ownedLink($user, $linkId);
            abort_if($enabled && ($link->country !== 'vn' || ! $user->telegram_id), 422, 'Cần sản phẩm Shopee Việt Nam và tài khoản Telegram để nhận báo giá.');
            $query = DB::table('shopping_favorites')->where('user_id', $user->id)->where('country', $link->country)
                ->where('shop_id', $link->shop_id)->where('item_id', $link->item_id);
            abort_unless((clone $query)->exists(), 404);
            (clone $query)->where('price_alert_enabled', '!=', $enabled)->update([
                'price_alert_enabled' => $enabled, 'last_price_vnd' => null, 'price_checked_at' => null, 'updated_at' => now(),
            ]);
        });
    }

    public function favorites(User $user, int $page = 1): array
    {
        $paginator = $user->convertedLinks()->join('shopping_favorites as f', 'f.converted_link_id', '=', 'converted_links.id')
            ->where('f.user_id', $user->id)->orderByDesc('f.id')->simplePaginate(15, ['converted_links.*', 'f.price_alert_enabled'], 'page', $page);

        return ['items' => $paginator->getCollection()->map(fn (ConvertedLink $link) => [...$this->linkData($link), 'price_alert_enabled' => (bool) $link->price_alert_enabled])->values(), 'has_more' => $paginator->hasMorePages(), 'price_alert_delivery_enabled' => TelegramRuntime::enabled('price_alerts_enabled')];
    }

    public function deals(User $user, string $keyword, int $page): array
    {
        $settings = AppSetting::current();
        $feed = $this->data->getOffers('product', ['keyword' => $keyword, 'sortType' => 2, 'page' => $page, 'limit' => 15], $settings);
        abort_unless($feed['ok'], 503, 'Chưa tải được danh sách deal. Vui lòng thử lại.');
        $items = [];
        foreach ($feed['items'] as $item) {
            $shop = (string) ($item['shop_id'] ?? '');
            $id = (string) ($item['item_id'] ?? '');
            if (! ctype_digit($shop) || ! ctype_digit($id)) {
                continue;
            }
            $price = $item['price_vnd'] ?? null;
            $rate = $item['commission_rate'] ?? null;
            $items[] = [
                'input' => "https://shopee.vn/product/{$shop}/{$id}", 'item_id' => $id, 'shop_id' => $shop,
                'product_name' => $item['name'] ?: 'Sản phẩm Shopee', 'product_image' => $this->image($item['image'] ?? null),
                'product_price_vnd' => $price, 'product_rating' => $item['rating'] ?? null, 'product_sales' => $item['sales'] ?? null,
                'estimated_cashback_vnd' => $price > 0 && $rate > 0 ? (int) floor($price * $rate / 100 * $user->effectiveCashbackRate($settings) / 100) : null,
            ];
        }

        return ['items' => $items, 'has_more' => $feed['has_next_page'], 'stale' => AddLiveTagClient::isStaleProduct($feed) || ! empty($feed['warning'])];
    }

    public function vouchers(string $keyword = '', int $page = 1): array
    {
        $snapshot = $this->catalog->snapshot($this->voucherSync);
        $items = $snapshot['items']->filter(fn ($item) => $item['status'] !== 'expired')
            ->filter(fn ($item) => $keyword === '' || mb_stripos($item['title'].' '.$item['code'], $keyword) !== false)->values();
        $slice = $items->forPage($page, 15)->map(fn ($item) => [
            'id' => (string) $item['id'], 'code' => (string) $item['code'], 'title' => $item['title'],
            'description' => $item['description'], 'status' => $item['status'], 'stale' => $item['stale'],
            'ends_at' => $item['ends_at'],
            'ends_at_iso' => is_int($item['ends_at']) ? Carbon::createFromTimestamp($item['ends_at'], 'UTC')->toIso8601String() : null,
            'category' => $item['category'],
        ])->values();

        return ['items' => $slice, 'has_more' => $items->count() > $page * 15, 'available' => $snapshot['sources'] !== []];
    }

    public function price(string $itemId, int $days): array
    {
        $result = $this->data->getPriceCommissionHistory($itemId, 'price', $days, changesOnly: true);
        abort_unless($result['ok'], 503, 'Chưa tải được lịch sử giá. Vui lòng thử lại.');
        $chart = $result['price']['chart'] ?? [];
        $points = [];
        foreach (($chart['labels'] ?? []) as $i => $label) {
            $price = $chart['price'][$i] ?? null;
            if (is_string($label) && is_numeric($price) && $price >= 0) {
                $points[] = ['date' => $label, 'price_vnd' => (int) round((float) $price)];
            }
        }

        return ['points' => $points, 'status' => $result['status']];
    }

    private function image(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    private function linkData(ConvertedLink $link): array
    {
        return [
            'id' => $link->id, 'country' => $link->country, 'shop_id' => (string) $link->shop_id, 'item_id' => (string) $link->item_id,
            'product_name' => $link->product_name ?: 'Sản phẩm Shopee', 'product_image' => $this->image($link->product_image),
            'product_price_vnd' => $link->product_price_vnd, 'product_rating' => $link->product_rating, 'product_sales' => $link->product_sales,
            'affiliate_link' => $link->affiliate_link, 'input' => $link->clean_landing_url, 'source' => $link->source,
            'created_at' => $link->created_at?->toIso8601String(),
        ];
    }
}
