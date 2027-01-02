<?php

namespace App\Filament\Pages;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Services\ShopeePortalApiClient;
use App\Support\ShopeeOfferObservation;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

class ShopeeApiData extends Page
{
    protected string $view = 'filament.pages.shopee-api-data';

    protected static string|UnitEnum|null $navigationGroup = 'Shopee';

    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-circle-stack';

    protected static ?string $navigationLabel = 'API & Dữ liệu Shopee';

    protected static ?string $title = 'API & Dữ liệu Shopee';

    protected static ?string $slug = 'shopee-api-data';

    #[Url(as: 'tab', except: 'offers', history: true)]
    public string $activeTab = 'offers';

    // Offers
    public string $offerType = 'product';

    public string $offerKeyword = '';

    public string $offerShopId = '';

    public int $offerPage = 1;

    public int $offerLimit = 20;

    #[Locked]
    public ?array $offerResult = null;

    #[Locked]
    public ?string $offerError = null;

    // Reports
    public string $reportType = 'conversion';

    public string $reportFrom = '';

    public string $reportTo = '';

    public int $reportPage = 1;

    public int $reportSize = 20;

    #[Locked]
    public ?array $reportResult = null;

    #[Locked]
    public ?string $reportError = null;

    // Feeds
    public int $feedPage = 1;

    public int $feedSize = 20;

    public string $datafeedId = '';

    #[Locked]
    public ?array $feedResult = null;

    #[Locked]
    public ?array $feedDataResult = null;

    #[Locked]
    public ?string $feedError = null;

    #[Locked]
    public ?string $feedDataError = null;

    // Shortlinks
    public string $shortUrl = '';

    public array $subIds = ['', '', '', '', ''];

    public string $batchUrls = '';

    #[Locked]
    public ?array $shortResult = null;

    #[Locked]
    public ?array $batchResult = null;

    #[Locked]
    public ?string $shortError = null;

    #[Locked]
    public ?string $batchError = null;

    public static function canAccess(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $tz = 'Asia/Ho_Chi_Minh';
        $this->reportFrom = now($tz)->subDays(7)->format('Y-m-d');
        $this->reportTo = now($tz)->format('Y-m-d');
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Shopee',
            $this->getTitle(),
        ];
    }

    public function setTab(string $tab): void
    {
        abort_unless(static::canAccess(), 403);
        if (in_array($tab, ['offers', 'reports', 'feeds', 'shortlinks'], true)) {
            $this->activeTab = $tab;
        }
    }

    /** @return array{affiliate_masked: ?string, portal_status: string, portal_available: bool, worker_available: bool, last_checked_at: ?string} */
    #[Computed]
    public function sessionContext(): array
    {
        abort_unless(static::canAccess(), 403);

        $settings = AppSetting::current();
        $active = AffiliateAccount::active();
        $id = (string) ($active?->affiliate_id ?? $settings->effectiveShopeeFallbackAffiliateId());
        $meta = $settings->shopeePortalCookieMeta();
        $client = app(ShopeePortalApiClient::class);
        $checked = null;
        if (is_string($meta['last_checked_at']) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $meta['last_checked_at'])) {
            try {
                $checked = CarbonImmutable::parse($meta['last_checked_at'])->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s');
            } catch (Throwable) {
            }
        }

        return [
            'affiliate_masked' => ShopeeOfferObservation::maskAffiliateId($id),
            'portal_status' => (string) ($meta['status'] ?? 'unconfigured'),
            'portal_available' => $client->available($settings),
            'worker_available' => $client->workerAvailable(),
            'last_checked_at' => $checked,
        ];
    }

    public function runOffers(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate([
            'offerType' => ['required', 'in:shop,shopee,product'],
            'offerKeyword' => ['nullable', 'string', 'max:120'],
            'offerShopId' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]*$/'],
            'offerPage' => ['required', 'integer', 'min:1', 'max:100'],
            'offerLimit' => ['required', 'integer', 'min:1', 'max:50'],
        ], [
            'offerType.in' => 'Loại dữ liệu offer không hợp lệ.',
            'offerKeyword.max' => 'Từ khóa tối đa 120 ký tự.',
            'offerShopId.regex' => 'Shop ID chỉ gồm chữ số.',
            'offerPage.*' => 'Trang phải từ 1 đến 100.',
            'offerLimit.*' => 'Số dòng mỗi trang phải từ 1 đến 50.',
        ]);

        $this->runGuarded('offerResult', 'offerError', function (): array {
            $client = app(ShopeePortalApiClient::class);
            $params = [
                'keyword' => trim($this->offerKeyword),
                'page_offset' => (max(1, $this->offerPage) - 1) * $this->offerLimit,
                'page_limit' => $this->offerLimit,
                'sort_type' => 1,
            ];
            if (trim($this->offerShopId) !== '') {
                $params['list_type'] = 5;
                $params['match_type'] = 1;
                $params['match_id'] = trim($this->offerShopId);
            }
            $result = match ($this->offerType) {
                'shop' => $client->shopOffers($params),
                'shopee' => $client->shopeeOffers($params),
                default => $client->productOffers($params),
            };
            if (! $result['ok']) {
                throw new \RuntimeException($this->friendlyError($result));
            }

            return [
                'type' => $this->offerType,
                'items' => array_slice($result['items'] ?? [], 0, 50),
                'page' => (int) ($result['page'] ?? 1),
                'limit' => (int) ($result['limit'] ?? $this->offerLimit),
                'has_next_page' => (bool) ($result['has_next_page'] ?? false),
                'checked_at' => now('Asia/Ho_Chi_Minh')->format('H:i:s d/m/Y'),
            ];
        });
    }

    public function runReport(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate([
            'reportType' => ['required', 'in:conversion,validated'],
            'reportFrom' => ['required', 'date_format:Y-m-d'],
            'reportTo' => ['required', 'date_format:Y-m-d', 'after_or_equal:reportFrom'],
            'reportPage' => ['required', 'integer', 'min:1', 'max:100'],
            'reportSize' => ['required', 'integer', 'min:1', 'max:100'],
        ], [
            'reportFrom.*' => 'Ngày bắt đầu không hợp lệ (YYYY-MM-DD).',
            'reportTo.*' => 'Ngày kết thúc không hợp lệ hoặc nhỏ hơn ngày bắt đầu.',
            'reportPage.*' => 'Trang phải từ 1 đến 100.',
            'reportSize.*' => 'Số dòng mỗi trang phải từ 1 đến 100.',
        ]);

        $this->runGuarded('reportResult', 'reportError', function (): array {
            $client = app(ShopeePortalApiClient::class);
            $params = [
                'from' => $this->reportFrom,
                'to' => $this->reportTo,
                'page_num' => max(1, $this->reportPage),
                'page_size' => $this->reportSize,
            ];
            $result = $this->reportType === 'validated'
                ? $client->validatedReport($params)
                : $client->conversionReport($params);
            if (! $result['ok']) {
                throw new \RuntimeException($this->friendlyError($result));
            }
            $rows = is_array($result['data']['list'] ?? null) ? $result['data']['list'] : [];

            return [
                'type' => $this->reportType,
                'rows' => array_slice(array_values(array_filter($rows, 'is_array')), 0, 100),
                'total' => isset($result['data']['total_count']) && is_numeric($result['data']['total_count'])
                    ? (int) $result['data']['total_count'] : count($rows),
                'checked_at' => now('Asia/Ho_Chi_Minh')->format('H:i:s d/m/Y'),
            ];
        });
    }

    public function runFeeds(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate([
            'feedPage' => ['required', 'integer', 'min:1', 'max:100'],
            'feedSize' => ['required', 'integer', 'min:1', 'max:100'],
        ], [
            'feedPage.*' => 'Trang phải từ 1 đến 100.',
            'feedSize.*' => 'Số dòng mỗi trang phải từ 1 đến 100.',
        ]);

        $this->runGuarded('feedResult', 'feedError', function (): array {
            $result = app(ShopeePortalApiClient::class)->listItemFeeds([
                'page_num' => max(1, $this->feedPage),
                'page_size' => $this->feedSize,
            ]);
            if (! $result['ok']) {
                throw new \RuntimeException($this->friendlyError($result));
            }
            $rows = is_array($result['data']['list'] ?? null) ? $result['data']['list'] : [];

            return [
                'rows' => array_slice(array_values(array_filter($rows, 'is_array')), 0, 100),
                'total' => isset($result['data']['total_count']) && is_numeric($result['data']['total_count'])
                    ? (int) $result['data']['total_count'] : count($rows),
                'checked_at' => now('Asia/Ho_Chi_Minh')->format('H:i:s d/m/Y'),
            ];
        });
    }

    public function runFeedData(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate([
            'datafeedId' => ['required', 'string', 'max:160', 'regex:/^[A-Za-z0-9_.-]+$/'],
        ], [
            'datafeedId.required' => 'Vui lòng nhập Datafeed ID.',
            'datafeedId.regex' => 'Datafeed ID chỉ gồm chữ, số, dấu chấm, gạch dưới hoặc gạch ngang.',
        ]);

        $this->runGuarded('feedDataResult', 'feedDataError', function (): array {
            $result = app(ShopeePortalApiClient::class)->getItemFeedData(trim($this->datafeedId));
            if (! $result['ok']) {
                throw new \RuntimeException($this->friendlyError($result));
            }

            return [
                'datafeed_id' => trim($this->datafeedId),
                'links' => array_values(array_filter(is_array($result['links'] ?? null) ? $result['links'] : [], 'is_string')),
                'amount' => (int) ($result['amount'] ?? 0),
                'checked_at' => now('Asia/Ho_Chi_Minh')->format('H:i:s d/m/Y'),
            ];
        });
    }

    public function runShortLink(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate([
            'shortUrl' => ['required', 'string', 'max:2048'],
            'subIds' => ['array', 'size:5'],
            'subIds.*' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9_]*$/'],
        ], [
            'shortUrl.required' => 'Vui lòng nhập URL Shopee cần tạo link.',
            'subIds.*' => 'Sub ID chỉ gồm chữ không dấu, số và dấu gạch dưới, tối đa 50 ký tự.',
        ]);

        $this->runGuarded('shortResult', 'shortError', function (): array {
            $result = app(ShopeePortalApiClient::class)->generateShortLink(trim($this->shortUrl), $this->subIds);
            if (! $result['ok'] || ! is_string($result['short_link'] ?? null)) {
                throw new \RuntimeException($this->friendlyError($result));
            }

            return [
                'short_link' => $result['short_link'],
                'long_link' => $result['long_link'] ?? null,
                'checked_at' => now('Asia/Ho_Chi_Minh')->format('H:i:s d/m/Y'),
            ];
        });
    }

    public function runBatchShortLink(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate([
            'batchUrls' => ['required', 'string', 'max:20000'],
            'subIds' => ['array', 'size:5'],
            'subIds.*' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9_]*$/'],
        ], [
            'batchUrls.required' => 'Vui lòng nhập ít nhất một URL Shopee.',
            'subIds.*' => 'Sub ID chỉ gồm chữ không dấu, số và dấu gạch dưới, tối đa 50 ký tự.',
        ]);

        $urls = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $this->batchUrls) ?: [])));
        if ($urls === [] || count($urls) > 20) {
            $this->addError('batchUrls', 'Cần từ 1 đến 20 URL Shopee.');

            return;
        }

        $this->runGuarded('batchResult', 'batchError', function () use ($urls): array {
            $result = app(ShopeePortalApiClient::class)->generateBatchShortLink($urls, $this->subIds);
            if (! $result['ok']) {
                throw new \RuntimeException($this->friendlyError($result));
            }

            return [
                'items' => array_slice(is_array($result['items'] ?? null) ? $result['items'] : [], 0, 20),
                'checked_at' => now('Asia/Ho_Chi_Minh')->format('H:i:s d/m/Y'),
            ];
        });
    }

    private function runGuarded(string $resultProperty, string $errorProperty, callable $callback): void
    {
        $this->{$errorProperty} = null;
        $this->{$resultProperty} = null;
        $key = 'admin.shopee-api.'.auth('admin')->id();
        $lock = Cache::lock($key.'.lock', 50);
        if (! $lock->get()) {
            $this->{$errorProperty} = 'Đang có tác vụ Shopee API khác. Vui lòng chờ hoàn tất.';

            return;
        }
        try {
            if (RateLimiter::tooManyAttempts($key.'.rate', 30)) {
                $this->{$errorProperty} = 'Đã đến giới hạn gọi Shopee API. Vui lòng chờ trước khi thử lại.';

                return;
            }
            RateLimiter::hit($key.'.rate', 60);
            $this->{$resultProperty} = $callback();
        } catch (Throwable $exception) {
            $this->{$errorProperty} = $exception->getMessage() !== ''
                ? $exception->getMessage()
                : 'Không thể hoàn tất yêu cầu Shopee API. Vui lòng thử lại.';
        } finally {
            $lock->release();
        }
    }

    private function friendlyError(array $result): string
    {
        $status = (string) ($result['status'] ?? 'error');
        $message = trim((string) ($result['error'] ?? ''));

        return match ($status) {
            'unconfigured', 'cookie_expired', 'cookie_unavailable', 'needs_login' => 'Phiên Portal Cookie chưa sẵn sàng hoặc đã hết hạn. Hãy kiểm tra kết nối Shopee.',
            'verification_required' => 'Shopee yêu cầu xác minh phiên. Hãy hoàn tất xác minh hợp lệ trước khi thử lại.',
            'rate_limited' => 'Shopee đang giới hạn tần suất. Vui lòng thử lại sau.',
            'worker_unconfigured', 'bridge_unconfigured' => 'LG Shopee Browser Worker chưa được cấu hình.',
            'login_required', 'account_mismatch' => 'Phiên LG Shopee Browser Worker chưa đăng nhập đúng tài khoản.',
            'invalid_input' => $message !== '' ? $message : 'Dữ liệu đầu vào không hợp lệ.',
            'forbidden', 'access_refused' => 'Shopee từ chối truy cập dữ liệu này.',
            default => $message !== '' ? $message : 'Không thể hoàn tất yêu cầu Shopee API.',
        };
    }
}
