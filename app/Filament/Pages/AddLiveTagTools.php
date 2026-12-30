<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Services\AddLiveTagClient;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeePortalApiClient;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

class AddLiveTagTools extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Shopee';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Công cụ Shopee';

    protected static ?string $title = 'Công cụ Shopee';

    protected static ?string $slug = 'addlivetag-tools';

    protected string $view = 'filament.pages.addlivetag-tools';

    public function getSubheading(): ?string
    {
        return 'Nghiên cứu thị trường Shopee theo từ khóa, gợi ý sản phẩm gắn giỏ Shopee Live và tra cứu tạo link hàng loạt tối đa 100 sản phẩm.';
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Shopee',
            $this->getTitle(),
        ];
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    #[Url(as: 'tab', except: 'market', history: true)]
    public string $activeTab = 'market';

    public bool $isConfigured = false;

    public int $sourceCooldownSeconds = 0;

    public ?string $marketError = null;

    public ?string $liveError = null;

    public ?string $batchError = null;

    // Tab 1: Market Search
    public string $marketQuery = '';

    public string $marketSort = 'revenue_all';

    public ?int $marketPriceMin = null;

    public ?int $marketPriceMax = null;

    public ?float $marketCommMin = null;

    public ?int $marketSalesMin = null;

    public int $marketLimit = 50;

    public bool $marketIncludeGifts = false;

    /** @var array<string, mixed>|null */
    public ?array $marketResult = null;

    // Tab 2: Shopee Live Cart Suggest
    public string $liveMode = 'hot';

    public string $liveQuery = '';

    public ?int $livePriceMin = 20000;

    public ?int $livePriceMax = null;

    public ?float $liveCommMin = null;

    public ?int $liveSalesMin = null;

    public int $liveLimit = 50;

    public int $liveMaxPerShop = 3;

    /** @var array<string, mixed>|null */
    public ?array $liveResult = null;

    // Tab 3: Batch Product Data (up to 100 items)
    public string $batchInput = '';

    public bool $batchCacheOnly = false;

    public int $batchMaxApi = 20;

    public string $batchSub1 = '';

    public string $batchSub2 = '';

    /** @var array<string, mixed>|null */
    public ?array $batchResult = null;

    public function mount(): void
    {
        if (! in_array($this->activeTab, ['market', 'live', 'batch'], true)) {
            $this->activeTab = 'market';
        }

        $settings = AppSetting::current(fresh: true);
        $this->isConfigured = $settings->isShopeeDataApiConfigured() || app(ShopeePortalApiClient::class)->available($settings);
        $this->sourceCooldownSeconds = app(AddLiveTagClient::class)->sourceCooldownRemainingSeconds();
    }

    public function setTab(string $tab): void
    {
        abort_unless(static::canAccess(), 403);

        if (in_array($tab, ['market', 'live', 'batch'], true)) {
            $this->activeTab = $tab;
        }
    }

    public function runMarketSearch(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->activeTab = 'market';
        $this->marketError = null;
        $q = mb_substr(trim($this->marketQuery), 0, 200);
        if ($q === '') {
            $this->marketError = 'Vui lòng nhập từ khóa phân tích thị trường.';
            Notification::make()
                ->title('Vui lòng nhập từ khóa phân tích')
                ->warning()
                ->send();

            return;
        }

        $allowedSorts = ['revenue_all', 'revenue_30d', 'sales', 'sold_30d', 'comm_rate', 'growth', 'rating_star', 'price'];
        $sort = in_array($this->marketSort, $allowedSorts, true) ? $this->marketSort : 'revenue_all';

        try {
            $res = app(AddLiveTagClient::class)->searchMarket($q, [
                'sort' => $sort,
                'price_min' => $this->marketPriceMin !== null ? max(0, $this->marketPriceMin) : null,
                'price_max' => $this->marketPriceMax !== null ? max(0, $this->marketPriceMax) : null,
                'commission_min' => $this->marketCommMin !== null ? max(0.0, min(80.0, $this->marketCommMin)) : null,
                'sales_min' => $this->marketSalesMin !== null ? max(0, $this->marketSalesMin) : null,
                'limit' => max(1, min(100, $this->marketLimit)),
                'include_gifts' => $this->marketIncludeGifts,
            ]);
        } catch (Throwable $e) {
            report($e);
            $this->marketResult = null;
            $this->marketError = 'Phân tích thị trường thất bại. Vui lòng thử lại sau.';
            Notification::make()
                ->title('Phân tích thị trường thất bại')
                ->body('Không tải được dữ liệu từ Shopee. Vui lòng thử lại sau.')
                ->danger()
                ->send();

            return;
        }

        if (! $res['ok']) {
            $this->marketResult = null;
            $this->marketError = (string) ($res['error'] ?? 'Không tải được dữ liệu từ Shopee.');
            Notification::make()
                ->title('Phân tích thị trường thất bại')
                ->body($this->marketError)
                ->danger()
                ->send();

            return;
        }

        $this->marketResult = $res;
    }

    public function resetMarketFilters(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->marketSort = 'revenue_all';
        $this->marketPriceMin = null;
        $this->marketPriceMax = null;
        $this->marketCommMin = null;
        $this->marketSalesMin = null;
        $this->marketLimit = 50;
        $this->marketIncludeGifts = false;
        $this->marketResult = null;
        $this->marketError = null;
    }

    public function runLiveCartSuggest(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->activeTab = 'live';
        $this->liveError = null;
        $mode = in_array($this->liveMode, ['hot', 'rising', 'commission'], true) ? $this->liveMode : 'hot';

        try {
            $res = app(AddLiveTagClient::class)->suggestLiveCart([
                'mode' => $mode,
                'q' => mb_substr(trim($this->liveQuery), 0, 200),
                'price_min' => $this->livePriceMin !== null ? max(0, $this->livePriceMin) : null,
                'price_max' => $this->livePriceMax !== null ? max(0, $this->livePriceMax) : null,
                'commission_min' => $this->liveCommMin !== null ? max(0.0, min(80.0, $this->liveCommMin)) : null,
                'sales_min' => $this->liveSalesMin !== null ? max(0, $this->liveSalesMin) : null,
                'limit' => max(1, min(200, $this->liveLimit)),
                'max_per_shop' => max(1, min(20, $this->liveMaxPerShop)),
            ]);
        } catch (Throwable $e) {
            report($e);
            $this->liveResult = null;
            $this->liveError = 'Lấy gợi ý giỏ Live thất bại. Vui lòng thử lại sau.';
            Notification::make()
                ->title('Lấy gợi ý giỏ Live thất bại')
                ->body('Không tải được dữ liệu giỏ Live. Vui lòng thử lại sau.')
                ->danger()
                ->send();

            return;
        }

        if (! $res['ok']) {
            $this->liveResult = null;
            $this->liveError = (string) ($res['error'] ?? 'Không tải được dữ liệu giỏ Live.');
            Notification::make()
                ->title('Lấy gợi ý giỏ Live thất bại')
                ->body($this->liveError)
                ->danger()
                ->send();

            return;
        }

        $this->liveResult = $res;
    }

    public function resetLiveFilters(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->liveMode = 'hot';
        $this->liveQuery = '';
        $this->livePriceMin = 20000;
        $this->livePriceMax = null;
        $this->liveCommMin = null;
        $this->liveSalesMin = null;
        $this->liveLimit = 50;
        $this->liveMaxPerShop = 3;
        $this->liveResult = null;
        $this->liveError = null;
    }

    public function runBatchLookup(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->activeTab = 'batch';
        $this->batchError = null;
        $lines = preg_split('/[\r\n,;]+/', trim($this->batchInput)) ?: [];
        $items = array_slice(array_values(array_filter(array_map('trim', $lines))), 0, 100);

        if ($items === []) {
            $this->batchError = 'Chưa nhập mã sản phẩm hoặc URL. Dán tối đa 100 mã item_id hoặc link sản phẩm gốc Shopee (mỗi dòng 1 sản phẩm).';
            Notification::make()
                ->title('Chưa nhập mã sản phẩm hoặc URL')
                ->body('Dán tối đa 100 mã item_id hoặc link sản phẩm gốc Shopee (mỗi dòng 1 sản phẩm).')
                ->warning()
                ->send();

            return;
        }

        $options = [
            'cache_only' => $this->batchCacheOnly,
            'max_api' => max(0, min(50, $this->batchMaxApi)),
        ];

        try {
            $activeAff = app(ShopeeAffiliateService::class)->resolveActiveAffiliateAccount();
            $options['affid'] = $activeAff['affiliate_id'];
        } catch (Throwable $e) {
            report($e);
            Notification::make()
                ->title('Không tải được tài khoản affiliate đang hoạt động. Tiếp tục tra cứu mà không gắn link affiliate.')
                ->danger()
                ->send();
            // Affiliate link generation is optional: continue without an affid.
        }

        if (trim($this->batchSub1) !== '') {
            $options['sub1'] = mb_substr(trim($this->batchSub1), 0, 50);
        }
        if (trim($this->batchSub2) !== '') {
            $options['sub2'] = mb_substr(trim($this->batchSub2), 0, 50);
        }

        $client = app(AddLiveTagClient::class);

        try {
            $res = $client->getProductDataBatch($items, $options);
        } catch (Throwable $e) {
            report($e);
            $this->batchResult = null;
            $this->batchError = 'Tra cứu hàng loạt thất bại. Vui lòng thử lại sau.';
            Notification::make()
                ->title('Tra cứu hàng loạt thất bại. Vui lòng thử lại sau.')
                ->danger()
                ->send();

            return;
        }

        $this->sourceCooldownSeconds = $client->sourceCooldownRemainingSeconds();

        if (! $res['ok']) {
            $this->batchResult = null;
            $this->batchError = (string) ($res['error'] ?? 'Lỗi không xác định khi gọi Batch API.');
            Notification::make()
                ->title('Tra cứu hàng loạt thất bại')
                ->body($this->batchError)
                ->danger()
                ->send();

            return;
        }

        $this->batchResult = $res;
    }

    public function resetBatchFilters(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->batchCacheOnly = false;
        $this->batchMaxApi = 20;
        $this->batchSub1 = '';
        $this->batchSub2 = '';
        $this->batchResult = null;
        $this->batchError = null;
    }

    public function retryBatchPending(): void
    {
        abort_unless(static::canAccess(), 403);
        if (! is_array($this->batchResult['products'] ?? null)) {
            Notification::make()
                ->title('Chưa có batch nào để thử lại.')
                ->info()
                ->send();

            return;
        }

        $pending = [];
        foreach ($this->batchResult['products'] as $row) {
            if (in_array($row['status'] ?? '', ['stale', 'skipped'], true)) {
                $pending[] = $row['item_id'] ?: $row['input'];
            }
        }

        if ($pending === []) {
            Notification::make()
                ->title('Không có sản phẩm stale hoặc skipped cần quét lại')
                ->info()
                ->send();

            return;
        }

        $this->batchInput = implode("\n", $pending);
        $this->runBatchLookup();
    }
}
