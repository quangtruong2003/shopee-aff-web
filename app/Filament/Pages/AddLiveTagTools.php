<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Services\AddLiveTagClient;
use App\Services\ShopeeAffiliateService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class AddLiveTagTools extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Affiliate & Dữ liệu';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Công cụ AddLiveTag';

    protected static ?string $title = 'Công cụ AddLiveTag (Thị trường · Giỏ Live · Batch)';

    protected static ?string $slug = 'addlivetag-tools';

    protected string $view = 'filament.pages.addlivetag-tools';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public string $activeTab = 'market';

    public bool $isConfigured = false;

    public int $sourceCooldownSeconds = 0;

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
        $this->isConfigured = AppSetting::current(fresh: true)->isShopeeDataApiConfigured();
        $this->sourceCooldownSeconds = app(AddLiveTagClient::class)->sourceCooldownRemainingSeconds();
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['market', 'live', 'batch'], true)) {
            $this->activeTab = $tab;
        }
    }

    public function runMarketSearch(): void
    {
        $this->activeTab = 'market';
        $q = trim($this->marketQuery);
        if ($q === '') {
            Notification::make()
                ->title('Vui lòng nhập từ khóa phân tích')
                ->warning()
                ->send();

            return;
        }

        $res = app(AddLiveTagClient::class)->searchMarket($q, [
            'sort' => $this->marketSort,
            'price_min' => $this->marketPriceMin,
            'price_max' => $this->marketPriceMax,
            'commission_min' => $this->marketCommMin,
            'sales_min' => $this->marketSalesMin,
            'limit' => $this->marketLimit,
            'include_gifts' => $this->marketIncludeGifts,
        ]);

        if (! $res['ok']) {
            $this->marketResult = null;
            Notification::make()
                ->title('Phân tích thị trường thất bại')
                ->body($res['error'] ?? 'Không tải được dữ liệu từ AddLiveTag.')
                ->danger()
                ->send();

            return;
        }

        $this->marketResult = $res;
    }

    public function runLiveCartSuggest(): void
    {
        $this->activeTab = 'live';
        $res = app(AddLiveTagClient::class)->suggestLiveCart([
            'mode' => $this->liveMode,
            'q' => $this->liveQuery,
            'price_min' => $this->livePriceMin,
            'price_max' => $this->livePriceMax,
            'commission_min' => $this->liveCommMin,
            'sales_min' => $this->liveSalesMin,
            'limit' => $this->liveLimit,
            'max_per_shop' => $this->liveMaxPerShop,
        ]);

        if (! $res['ok']) {
            $this->liveResult = null;
            Notification::make()
                ->title('Lấy gợi ý giỏ Live thất bại')
                ->body($res['error'] ?? 'Không tải được dữ liệu giỏ Live.')
                ->danger()
                ->send();

            return;
        }

        $this->liveResult = $res;
    }

    public function runBatchLookup(): void
    {
        $this->activeTab = 'batch';
        $lines = preg_split('/[\r\n,;]+/', trim($this->batchInput)) ?: [];
        $items = array_values(array_filter(array_map('trim', $lines)));

        if ($items === []) {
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
        } catch (\Throwable $e) {
            report($e);
            Notification::make()
                ->title('Không tải được tài khoản affiliate đang hoạt động. Tiếp tục tra cứu mà không gắn link affiliate.')
                ->danger()
                ->send();
            // Affiliate link generation is optional: continue without an affid.
        }

        if (trim($this->batchSub1) !== '') {
            $options['sub1'] = trim($this->batchSub1);
        }
        if (trim($this->batchSub2) !== '') {
            $options['sub2'] = trim($this->batchSub2);
        }

        $client = app(AddLiveTagClient::class);

        try {
            $res = $client->getProductDataBatch($items, $options);
        } catch (\Throwable $e) {
            report($e);
            Notification::make()
                ->title('Tra cứu hàng loạt thất bại. Vui lòng thử lại sau.')
                ->danger()
                ->send();

            return;
        }

        $this->sourceCooldownSeconds = $client->sourceCooldownRemainingSeconds();

        if (! $res['ok']) {
            $this->batchResult = null;
            Notification::make()
                ->title('Tra cứu hàng loạt thất bại')
                ->body($res['error'] ?? 'Lỗi không xác định khi gọi Batch API.')
                ->danger()
                ->send();

            return;
        }

        $this->batchResult = $res;
    }

    public function retryBatchPending(): void
    {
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
