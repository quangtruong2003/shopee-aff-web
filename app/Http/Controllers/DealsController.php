<?php

namespace App\Http\Controllers;

use App\Exceptions\ShopeeLinkException;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\ProductSeoSnapshot;
use App\Models\User;
use App\Services\AddLiveTagClient;
use App\Services\InternalAnalyticsService;
use App\Services\SeoConversionTracker;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeePortalApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DealsController extends Controller
{
    /**
     * Shopee Vietnam category catalog (20 categories, 2 rows x 10 columns on desktop).
     *
     * @var array<int, array{slug: string, label: string, keyword: string, icon: string, tone: string, subs: array<int, string>}>
     */
    public const CATEGORIES = [
        [
            'slug' => 'thoi-trang-nam',
            'label' => 'Thời Trang Nam',
            'keyword' => 'thời trang nam',
            'icon' => 'menswear',
            'tone' => '#dbeafe',
            'subs' => ['Áo khoác nam', 'Áo hoodie', 'Áo thun nam', 'Quần jeans nam', 'Áo sơ mi nam'],
        ],
        [
            'slug' => 'dien-thoai-phu-kien',
            'label' => 'Điện Thoại & Phụ Kiện',
            'keyword' => 'phụ kiện điện thoại',
            'icon' => 'phone',
            'tone' => '#e0e7ff',
            'subs' => ['Ốp lưng điện thoại', 'Sạc dự phòng', 'Cáp sạc nhanh', 'Tai nghe bluetooth', 'Kính cường lực'],
        ],
        [
            'slug' => 'thiet-bi-dien-tu',
            'label' => 'Thiết Bị Điện Tử',
            'keyword' => 'thiết bị điện tử',
            'icon' => 'electronics',
            'tone' => '#e0f2fe',
            'subs' => ['Tai nghe chống ồn', 'Loa bluetooth', 'Camera wifi', 'Micro thu âm', 'Chuột không dây'],
        ],
        [
            'slug' => 'may-tinh-laptop',
            'label' => 'Máy Tính & Laptop',
            'keyword' => 'phụ kiện laptop',
            'icon' => 'laptop',
            'tone' => '#ede9fe',
            'subs' => ['Bàn phím cơ', 'Chuột gaming', 'Giá đỡ laptop', 'Ổ cứng SSD', 'USB Hub'],
        ],
        [
            'slug' => 'may-anh-quay-phim',
            'label' => 'Máy Ảnh & Quay Phim',
            'keyword' => 'chân máy ảnh',
            'icon' => 'camera',
            'tone' => '#f3f4f6',
            'subs' => ['Tripod điện thoại', 'Đèn livestream', 'Gimbal chống rung', 'Thẻ nhớ', 'Micro cài áo'],
        ],
        [
            'slug' => 'dong-ho',
            'label' => 'Đồng Hồ',
            'keyword' => 'đồng hồ',
            'icon' => 'watch',
            'tone' => '#fef3c7',
            'subs' => ['Đồng hồ thông minh', 'Đồng hồ nam', 'Đồng hồ nữ', 'Dây đồng hồ'],
        ],
        [
            'slug' => 'giay-dep-nam',
            'label' => 'Giày Dép Nam',
            'keyword' => 'giày nam',
            'icon' => 'menshoes',
            'tone' => '#e0e7ff',
            'subs' => ['Giày thể thao nam', 'Dép nam', 'Giày sneaker', 'Sandal nam'],
        ],
        [
            'slug' => 'thiet-bi-gia-dung',
            'label' => 'Thiết Bị Gia Dụng',
            'keyword' => 'điện gia dụng',
            'icon' => 'appliance',
            'tone' => '#cffafe',
            'subs' => ['Nồi chiên không dầu', 'Máy xay sinh tố', 'Ấm siêu tốc', 'Quạt tích điện', 'Máy hút bụi'],
        ],
        [
            'slug' => 'the-thao-du-lich',
            'label' => 'Thể Thao & Du Lịch',
            'keyword' => 'thể thao',
            'icon' => 'sport',
            'tone' => '#dcfce7',
            'subs' => ['Vali du lịch', 'Bình nước thể thao', 'Thảm tập yoga', 'Quần áo tập gym'],
        ],
        [
            'slug' => 'o-to-xe-may',
            'label' => 'Ô Tô & Xe Máy',
            'keyword' => 'phụ kiện xe máy',
            'icon' => 'vehicle',
            'tone' => '#dbeafe',
            'subs' => ['Mũ bảo hiểm', 'Áo mưa', 'Giá đỡ xe máy', 'Phụ kiện ô tô'],
        ],
        [
            'slug' => 'thoi-trang-nu',
            'label' => 'Thời Trang Nữ',
            'keyword' => 'thời trang nữ',
            'icon' => 'womenswear',
            'tone' => '#ffedd5',
            'subs' => ['Váy đầm nữ', 'Áo kiểu nữ', 'Quần ống rộng', 'Áo khoác nữ', 'Đồ ngủ nữ'],
        ],
        [
            'slug' => 'me-va-be',
            'label' => 'Mẹ & Bé',
            'keyword' => 'mẹ và bé',
            'icon' => 'baby',
            'tone' => '#fef9c3',
            'subs' => ['Tã bỉm cho bé', 'Bình sữa', 'Đồ chơi trẻ em', 'Quần áo trẻ em'],
        ],
        [
            'slug' => 'nha-cua-doi-song',
            'label' => 'Nhà Cửa & Đời Sống',
            'keyword' => 'nhà cửa đời sống',
            'icon' => 'home',
            'tone' => '#fee2e2',
            'subs' => ['Bình giữ nhiệt', 'Chăn ga gối', 'Kệ để đồ', 'Hộp đựng thực phẩm', 'Đèn ngủ'],
        ],
        [
            'slug' => 'sac-dep',
            'label' => 'Sắc Đẹp',
            'keyword' => 'mỹ phẩm',
            'icon' => 'beauty',
            'tone' => '#fce7f3',
            'subs' => ['Kem chống nắng', 'Son môi', 'Sữa rửa mặt', 'Serum dưỡng da', 'Nước tẩy trang'],
        ],
        [
            'slug' => 'suc-khoe',
            'label' => 'Sức Khỏe',
            'keyword' => 'sức khỏe',
            'icon' => 'health',
            'tone' => '#d1fae5',
            'subs' => ['Vitamin C', 'Khẩu trang y tế', 'Bàn chải điện', 'Thực phẩm chức năng'],
        ],
        [
            'slug' => 'giay-dep-nu',
            'label' => 'Giày Dép Nữ',
            'keyword' => 'giày nữ',
            'icon' => 'womenshoes',
            'tone' => '#ffedd5',
            'subs' => ['Giày sneaker nữ', 'Dép nữ', 'Giày cao gót', 'Sandal nữ'],
        ],
        [
            'slug' => 'tui-vi-nu',
            'label' => 'Túi Ví Nữ',
            'keyword' => 'túi xách nữ',
            'icon' => 'bag',
            'tone' => '#fee2e2',
            'subs' => ['Túi đeo chéo', 'Balo thời trang', 'Ví cầm tay', 'Túi tote'],
        ],
        [
            'slug' => 'phu-kien-trang-suc',
            'label' => 'Phụ Kiện & Trang Sức',
            'keyword' => 'phụ kiện trang sức',
            'icon' => 'jewelry',
            'tone' => '#fef3c7',
            'subs' => ['Kính mát', 'Vòng cổ', 'Kẹp tóc', 'Dây chuyền bạc'],
        ],
        [
            'slug' => 'bach-hoa-online',
            'label' => 'Bách Hóa Online',
            'keyword' => 'đồ ăn vặt',
            'icon' => 'grocery',
            'tone' => '#f5ebe0',
            'subs' => ['Cà phê hòa tan', 'Đồ ăn vặt', 'Hạt dinh dưỡng', 'Trà sữa', 'Nước giặt'],
        ],
        [
            'slug' => 'nha-sach-online',
            'label' => 'Nhà Sách Online',
            'keyword' => 'sách văn phòng phẩm',
            'icon' => 'book',
            'tone' => '#fee2e2',
            'subs' => ['Sách kỹ năng', 'Bút viết', 'Sổ tay', 'Văn phòng phẩm'],
        ],
    ];

    /** @var array<int, array{label: string, min: ?int, max: ?int}> */
    private const PRICE_PRESETS = [
        ['label' => 'Dưới 100k', 'min' => null, 'max' => 100000],
        ['label' => '100k – 300k', 'min' => 100000, 'max' => 300000],
        ['label' => '300k – 1tr', 'min' => 300000, 'max' => 1000000],
        ['label' => 'Trên 1tr', 'min' => 1000000, 'max' => null],
    ];

    /** @var array<string, string> */
    private const CAMPAIGN_CATEGORY_VI = [
        'health' => 'Sức khỏe',
        'home appliances' => 'Thiết bị gia dụng',
        'home & living' => 'Nhà cửa & Đời sống',
        'mobile & gadgets' => 'Điện thoại & Phụ kiện',
        'computers & accessories' => 'Máy tính & Laptop',
        'audio' => 'Thiết bị âm thanh',
        'cameras & drones' => 'Máy ảnh & Quay phim',
        'food & beverages' => 'Bách hóa Online',
        'beauty' => 'Sắc đẹp',
        'fashion accessories' => 'Phụ kiện & Trang sức',
        'men clothes' => 'Thời trang nam',
        'women clothes' => 'Thời trang nữ',
        'men shoes' => 'Giày dép nam',
        'women shoes' => 'Giày dép nữ',
        'women bags' => 'Túi ví nữ',
        'men bags' => 'Túi ví nam',
        'watches' => 'Đồng hồ',
        'mom & baby' => 'Mẹ & Bé',
        'babies & kids' => 'Mẹ & Bé',
        'sports & outdoors' => 'Thể thao & Du lịch',
        'automobiles' => 'Ô tô & Xe máy',
        'motorcycles' => 'Ô tô & Xe máy',
        'pets' => 'Chăm sóc thú cưng',
        'books & stationery' => 'Nhà sách Online',
        'hobbies & collections' => 'Sở thích & Sưu tầm',
        'gaming & consoles' => 'Gaming & Console',
    ];

    public function index(Request $request, AddLiveTagClient $client, ShopeeAffiliateService $affiliateService): View
    {
        $settings = AppSetting::current();
        $user = $request->user();
        $cashbackRate = $user !== null
            ? $user->effectiveCashbackRate($settings)
            : (int) $settings->default_cashback_rate;

        $tab = (string) $request->string('tab', 'products', strict: true);
        if (! in_array($tab, ['products', 'campaigns', 'shops'], true)) {
            $tab = 'products';
        }

        $categorySlug = trim((string) $request->string('category', '', strict: true));
        $activeCategory = $tab === 'products' ? $this->findCategory($categorySlug) : null;

        $keyword = trim((string) $request->string('q', '', strict: true));
        $page = max(1, min(50, $request->integer('page', 1, strict: true)));

        $rawSort = trim((string) $request->string('sort', '1', strict: true));
        $allowedSorts = ['1', '2', '5', 'price_asc', 'price_desc'];
        $sortKey = in_array($rawSort, $allowedSorts, true) ? $rawSort : '1';
        $upstreamSortType = in_array($sortKey, ['1', '2', '5'], true) ? (int) $sortKey : 1;

        $shopId = max(0, $request->integer('shop_id', 0, strict: true));
        $priceMin = $this->parseOptionalPositiveInt($request->query('price_min'));
        $priceMax = $this->parseOptionalPositiveInt($request->query('price_max'));
        if ($priceMin !== null && $priceMax !== null && $priceMin > $priceMax) {
            [$priceMin, $priceMax] = [$priceMax, $priceMin];
        }

        $commMin = $user?->is_admin ? $this->parseOptionalPositiveFloat($request->query('comm_min'), 80.0) : null;
        $ratingMin = $this->parseOptionalPositiveFloat($request->query('rating_min'), 5.0);
        $cashbackMin = $user?->is_admin ? $this->parseOptionalPositiveFloat($request->query('cashback_min'), 100.0) : null;

        $isConfigured = $settings->isShopeeDataApiConfigured() || app(ShopeePortalApiClient::class)->available($settings);

        $effectiveKind = match (true) {
            $tab === 'shops' && $shopId > 0 => 'shop_products',
            $tab === 'campaigns' => 'shopee',
            $tab === 'shops' => 'shop',
            default => 'product',
        };

        $isProductGrid = in_array($effectiveKind, ['product', 'shop_products'], true);
        $hasLocalFilters = $isProductGrid && ($priceMin !== null || $priceMax !== null || $commMin !== null || $cashbackMin !== null || $ratingMin !== null);
        $effectiveKeyword = $keyword !== ''
            ? $keyword
            : ($activeCategory['keyword'] ?? '');

        $limit = match (true) {
            $hasLocalFilters => $settings->effectiveDealsFilteredLimit(),
            $isProductGrid => $settings->effectiveDealsPerPage(),
            default => $settings->effectiveDealsCampaignsPerPage(),
        };

        $feed = [
            'ok' => false,
            'items' => [],
            'page' => $page,
            'limit' => $limit,
            'has_next_page' => false,
            'count' => 0,
            'raw_count' => 0,
            'shop_id' => $shopId > 0 ? $shopId : null,
            'shop_name' => null,
            'data_source' => null,
            'stale' => false,
            'warning' => null,
            'error' => null,
        ];

        $isDefaultLanding = $tab === 'products'
            && $keyword === ''
            && $activeCategory === null
            && $page === 1
            && ! $hasLocalFilters
            && $sortKey === '1'
            && $shopId === 0;
        $browserNavigation = ! $request->boolean('partial')
            && ! $request->boolean('eager')
            && $request->header('Sec-Fetch-Mode') === 'navigate'
            && ! $isDefaultLanding;
        $feedPending = $isConfigured && ($request->header('X-Deals-Shell') === '1' || $browserNavigation);

        if ($isConfigured) {
            $loadedFeed = $client->getOffers($effectiveKind, [
                'keyword' => $effectiveKeyword,
                'sortType' => $upstreamSortType,
                'page' => $page,
                'limit' => $limit,
                ...($shopId > 0 ? ['shopId' => $shopId] : []),
            ], $settings, cacheOnly: $feedPending);

            if (! $feedPending || $loadedFeed['ok']) {
                $feed = $loadedFeed;
                $feedPending = false;
            }

            if ($feed['ok']) {
                $items = array_map(
                    fn (array $item): array => $this->enrichOfferCashback($item, $cashbackRate, $affiliateService, $user),
                    $feed['items'],
                );

                $feed['raw_count'] = count($items);

                if ($isProductGrid) {
                    $items = $this->applyProductFiltersAndSort(
                        $items,
                        $priceMin,
                        $priceMax,
                        $commMin,
                        $cashbackMin,
                        $ratingMin,
                        $sortKey,
                    );
                }

                if ($isProductGrid && $items !== []) {
                    $snapshots = ProductSeoSnapshot::query()
                        ->eligibleForSeo()
                        ->whereIn('item_id', array_filter(array_column($items, 'item_id')))
                        ->get()
                        ->keyBy('item_id');
                    foreach ($items as &$item) {
                        $snapshot = $snapshots->get((string) ($item['item_id'] ?? ''));
                        $item['public_price_url'] = $snapshot && (string) $snapshot->shop_id === (string) ($item['shop_id'] ?? '') && $snapshot->isEligibleForSeo()
                            ? route('seo.price.show', ['slug' => $snapshot->slug, 'itemId' => $snapshot->item_id])
                            : null;
                    }
                    unset($item);
                }

                $feed['items'] = $items;
                $feed['count'] = count($items);

                if ($isProductGrid && ! $request->boolean('partial') && $items !== []) {
                    $seoItems = [];
                    foreach (array_slice($items, 0, 12) as $dealItem) {
                        if (! empty($dealItem['public_price_url']) && ! empty($dealItem['name'])) {
                            $seoItems[] = [
                                'name' => (string) $dealItem['name'],
                                'url' => (string) $dealItem['public_price_url'],
                            ];
                        }
                    }
                    if ($seoItems !== []) {
                        $request->attributes->set('seo.items', $seoItems);
                    }
                }
            }
        }

        $activeFilters = array_filter([
            'tab' => $tab !== 'products' ? $tab : null,
            'category' => $activeCategory['slug'] ?? null,
            'q' => $keyword !== '' ? $keyword : null,
            'sort' => $sortKey !== '1' ? $sortKey : null,
            'shop_id' => $shopId > 0 ? $shopId : null,
            'price_min' => $priceMin,
            'price_max' => $priceMax,
            'comm_min' => $commMin,
            'cashback_min' => $cashbackMin,
            'rating_min' => $ratingMin,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        $viewData = [
            'appSetting' => $settings,
            'isConfigured' => $isConfigured,
            'tab' => $tab,
            'effectiveKind' => $effectiveKind,
            'categories' => self::CATEGORIES,
            'activeCategory' => $activeCategory,
            'pricePresets' => self::PRICE_PRESETS,
            'keyword' => $keyword,
            'page' => $page,
            'sortKey' => $sortKey,
            'sortType' => $upstreamSortType,
            'shopId' => $shopId,
            'priceMin' => $priceMin,
            'priceMax' => $priceMax,
            'commMin' => $commMin,
            'cashbackMin' => $cashbackMin,
            'ratingMin' => $ratingMin,
            'hasAnyFilter' => $activeCategory !== null || $keyword !== '' || $hasLocalFilters,
            'activeFilters' => $activeFilters,
            'cashbackRate' => $cashbackRate,
            'feed' => $feed,
            'feedPending' => $feedPending,
            'isAdmin' => (bool) ($user?->is_admin ?? false),
        ];

        if ($request->boolean('partial') && $request->ajax()) {
            return view('deals._grid', $viewData);
        }

        return view('deals.index', $viewData);
    }

    /**
     * Seamless "Mở Shopee" endpoint: converts a Shopee product (strictly validated numeric shop_id + item_id)
     * into the user's cashback affiliate link in the background and redirects straight to Shopee (or returns JSON for copy).
     */
    public function go(Request $request, ShopeeAffiliateService $affiliateService): RedirectResponse|JsonResponse
    {
        $rawShopId = trim((string) $request->string('shop_id', '', strict: true));
        $rawItemId = trim((string) $request->string('item_id', '', strict: true));

        if (! preg_match('/^[1-9]\d{0,19}$/', $rawShopId) || ! preg_match('/^[1-9]\d{0,19}$/', $rawItemId)) {
            $message = 'Mã sản phẩm không hợp lệ.';
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => $message], 422);
            }

            return redirect()->route('deals.index')->with('error', $message);
        }

        // Reconstruct canonical Shopee URL strictly server-side (zero open-redirect risk).
        $canonicalUrl = "https://shopee.vn/product/{$rawShopId}/{$rawItemId}";

        try {
            $result = $affiliateService->convertForUser(
                input: $canonicalUrl,
                user: $request->user(),
                source: ConvertedLink::SOURCE_WEB,
            );
        } catch (ShopeeLinkException $e) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            return redirect()->route('deals.index')->with('error', $e->getMessage());
        }

        if (! empty($result['converted_link_id'])) {
            $linkId = (int) $result['converted_link_id'];
            $tracker = app(SeoConversionTracker::class);
            $tracker->capture($request, 'affiliate_link_created', $linkId, $linkId);
            if (! $request->expectsJson() && $request->isMethod('GET')) {
                $tracker->capture($request, 'affiliate_click', $linkId, $linkId);
                app(InternalAnalyticsService::class)->record($request, 'affiliate_click', 'deals');
            }
        }

        $headers = [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'affiliate_link' => $result['affiliate_link'],
                'short_link' => $result['short_link'] ?? null,
                'share_link' => $result['share_link'] ?? $result['affiliate_link'],
                'shop_id' => $result['shop_id'],
                'item_id' => $result['item_id'],
                ...($request->user()?->is_admin ? ['cashback_rate_percent' => $result['cashback_rate_snapshot']] : []),
            ], 200, $headers);
        }

        return redirect()->away($result['affiliate_link'], 302, $headers);
    }

    /**
     * @return array{slug: string, label: string, keyword: string, icon: string, tone: string, subs: array<int, string>}|null
     */
    private function findCategory(string $slug): ?array
    {
        if ($slug === '') {
            return null;
        }

        foreach (self::CATEGORIES as $cat) {
            if ($cat['slug'] === $slug) {
                return $cat;
            }
        }

        return null;
    }

    private function parseOptionalPositiveInt(mixed $value): ?int
    {
        if (! is_scalar($value)) {
            return null;
        }

        $digits = preg_replace('/[^\d]/', '', trim((string) $value)) ?? '';
        if ($digits === '') {
            return null;
        }

        $int = (int) $digits;

        return $int > 0 ? min($int, 500_000_000) : null;
    }

    private function parseOptionalPositiveFloat(mixed $value, float $max): ?float
    {
        if (! is_scalar($value)) {
            return null;
        }

        $raw = str_replace(',', '.', trim((string) $value));
        if ($raw === '' || ! is_numeric($raw)) {
            return null;
        }

        $num = (float) $raw;

        return $num > 0 ? min($num, $max) : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function applyProductFiltersAndSort(
        array $items,
        ?int $priceMin,
        ?int $priceMax,
        ?float $commMin,
        ?float $cashbackMin,
        ?float $ratingMin,
        string $sortKey,
    ): array {
        $filtered = array_values(array_filter($items, static function (array $item) use ($priceMin, $priceMax, $commMin, $cashbackMin, $ratingMin): bool {
            $price = isset($item['price_vnd']) && is_numeric($item['price_vnd']) ? (int) $item['price_vnd'] : null;
            if ($priceMin !== null && ($price === null || $price < $priceMin)) {
                return false;
            }
            if ($priceMax !== null && ($price === null || $price > $priceMax)) {
                return false;
            }

            $rate = isset($item['commission_rate']) && is_numeric($item['commission_rate']) ? (float) $item['commission_rate'] : 0.0;
            if ($commMin !== null && $rate < $commMin) {
                return false;
            }

            if ($cashbackMin !== null && ($item['estimated_cashback_rate'] === null || $item['estimated_cashback_rate'] < $cashbackMin)) {
                return false;
            }

            $rating = isset($item['rating']) && is_numeric($item['rating']) ? (float) $item['rating'] : 0.0;
            if ($ratingMin !== null && $rating < $ratingMin) {
                return false;
            }

            return true;
        }));

        if ($sortKey === 'price_asc' || $sortKey === 'price_desc') {
            $asc = $sortKey === 'price_asc';
            usort($filtered, static function (array $a, array $b) use ($asc): int {
                $pa = isset($a['price_vnd']) && (int) $a['price_vnd'] > 0 ? (int) $a['price_vnd'] : null;
                $pb = isset($b['price_vnd']) && (int) $b['price_vnd'] > 0 ? (int) $b['price_vnd'] : null;
                if ($pa === null && $pb === null) {
                    return 0;
                }
                if ($pa === null) {
                    return 1;
                }
                if ($pb === null) {
                    return -1;
                }

                return $asc ? ($pa <=> $pb) : ($pb <=> $pa);
            });
        }

        return $filtered;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function brandFreeName(string $name): string
    {
        $name = preg_replace('/\bShopeeVIP\b/iu', 'VIP', $name) ?? $name;
        $name = preg_replace('/\bShopee\b/iu', '', $name) ?? $name;

        return trim(preg_replace('/\s{2,}/u', ' ', $name) ?? $name);
    }

    private function enrichOfferCashback(
        array $item,
        int $cashbackRate,
        ShopeeAffiliateService $affiliateService,
        ?User $user = null,
    ): array {
        if (isset($item['name']) && is_string($item['name'])) {
            $item['name'] = $this->brandFreeName($item['name']);
        }

        $price = isset($item['price_vnd']) && is_numeric($item['price_vnd']) ? (int) $item['price_vnd'] : null;
        $rate = isset($item['commission_rate']) && is_numeric($item['commission_rate']) ? (float) $item['commission_rate'] : null;

        $estCashback = null;
        if ($price !== null && $price > 0 && $rate !== null && $rate >= 0 && $cashbackRate >= 0) {
            $estCashback = (int) floor($price * ($rate / 100) * ($cashbackRate / 100));
        }

        $shopId = isset($item['shop_id']) && preg_match('/^[1-9]\d{0,19}$/', (string) $item['shop_id'])
            ? (string) $item['shop_id']
            : null;
        $itemId = isset($item['item_id']) && preg_match('/^[1-9]\d{0,19}$/', (string) $item['item_id'])
            ? (string) $item['item_id']
            : null;

        $goUrl = ($shopId !== null && $itemId !== null)
            ? route('deals.go', ['shop_id' => $shopId, 'item_id' => $itemId])
            : null;

        $sales = isset($item['sales']) && is_numeric($item['sales']) ? (int) $item['sales'] : null;

        $rating = isset($item['rating']) && is_numeric($item['rating']) ? (float) $item['rating'] : null;

        $kind = (string) ($item['kind'] ?? 'product');
        $rawLink = is_string($item['link'] ?? null) ? trim($item['link']) : '';
        $openUrl = null;
        if ($rawLink !== '' && in_array($kind, ['shopee', 'shop'], true)) {
            $builtUrl = $affiliateService->buildGeneralAffiliateUrl(
                $rawLink,
                $user,
                $kind === 'shopee' ? 'deals_campaign' : 'deals_shop',
            );
            $openUrl = $builtUrl !== '' ? $builtUrl : null;
        }

        $campaignBadge = null;
        $campaignTitle = (string) ($item['name'] ?? '');
        $daysLeft = null;
        if ($kind === 'shopee') {
            $campaignBadge = $this->extractCampaignBadge($campaignTitle);
            $campaignTitle = $this->formatCampaignDisplayTitle($campaignTitle, $campaignBadge);
            if (isset($item['end_time']) && is_numeric($item['end_time']) && (int) $item['end_time'] > time()) {
                $daysLeft = (int) max(1, ceil(((int) $item['end_time'] - time()) / 86400));
            }
        }

        return [
            ...$item,
            'thumbnail' => $this->buildThumbnailUrl(is_string($item['image'] ?? null) ? $item['image'] : null),
            'estimated_cashback_vnd' => $estCashback,
            'estimated_cashback_rate' => $rate !== null && $rate >= 0 ? $rate * $cashbackRate / 100 : null,
            'commission_label' => $rate !== null && $rate > 0
                ? rtrim(rtrim(number_format($rate, 2, ',', ''), '0'), ',').'%'
                : null,
            'is_high_comm' => ($rate ?? 0.0) >= 12.0,
            'is_favorite' => ($rating ?? 0.0) >= 4.9,
            'sales_compact' => $this->formatCompactSales($sales),
            'go_url' => $goUrl,
            'open_url' => $openUrl,
            'campaign_badge' => $campaignBadge,
            'campaign_display_name' => $campaignTitle,
            'days_left' => $daysLeft,
        ];
    }

    private function buildThumbnailUrl(?string $image): ?string
    {
        if ($image === null) {
            return null;
        }

        $trimmed = trim($image);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('~^https://(?:cf\.shopee\.vn|down-[a-z]{2}\.img\.susercontent\.com)/file/([A-Za-z0-9._-]+)$~D', $trimmed, $match) === 1) {
            $fileId = preg_replace('/(?:_tn|@resize_[^\/]+)$/i', '', $match[1]) ?: $match[1];

            return 'https://down-vn.img.susercontent.com/file/'.$fileId.'@resize_w240_nl.webp';
        }

        return $trimmed;
    }

    private function formatCampaignDisplayTitle(string $rawName, string $badge): string
    {
        $trimmed = trim($rawName);
        if (preg_match('/^Social\s+media\s*-\s*Special\s+commission\s+rate\s+during\s+([\d.]+)\s*-\s*([\d.]+)\s*-\s*(.+)$/i', $trimmed, $m)) {
            $category = $badge !== 'Chiến dịch ưu đãi' ? $badge : trim($m[3]);

            return "Ưu đãi hoa hồng đặc biệt ngành {$category} ({$m[1]} – {$m[2]})";
        }

        return $trimmed;
    }

    private function extractCampaignBadge(string $name): string
    {
        $parts = array_values(array_filter(array_map('trim', explode(' - ', trim($name))), static fn (string $p): bool => $p !== ''));
        if (count($parts) >= 2) {
            $tail = strtolower((string) end($parts));
            if (isset(self::CAMPAIGN_CATEGORY_VI[$tail])) {
                return self::CAMPAIGN_CATEGORY_VI[$tail];
            }
        }

        return 'Chiến dịch ưu đãi';
    }

    private function formatCompactSales(?int $sales): ?string
    {
        if ($sales === null || $sales <= 0) {
            return null;
        }

        if ($sales < 1000) {
            return (string) $sales;
        }

        if ($sales >= 100_000) {
            return (int) floor($sales / 1000).'k+';
        }

        $thousands = floor($sales / 100) / 10;

        return rtrim(rtrim(number_format($thousands, 1, ',', ''), '0'), ',').'k';
    }
}
