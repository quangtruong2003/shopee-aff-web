<?php

namespace App\Filament\Pages;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Services\ShopeeCommissionInspectionService;
use App\Support\ShopeeOfferObservation;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;
use UnitEnum;

class ShopeeCommissionCheck extends Page
{
    protected string $view = 'filament.pages.shopee-commission-check';

    protected static string|UnitEnum|null $navigationGroup = 'Affiliate & Công cụ';

    protected static ?string $navigationParentItem = 'Shopee Browser Worker';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    protected static ?string $navigationLabel = 'Kiểm tra hoa hồng';

    protected static ?string $title = 'Kiểm tra hoa hồng';

    protected static ?string $slug = 'shopee-commission-check';

    public string $productInput = '';

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $commissionResult = null;

    #[Locked]
    public ?string $commissionError = null;

    public static function canAccess(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Affiliate & Công cụ',
            ShopeeBrowserWorker::getUrl() => 'Shopee Browser Worker',
            $this->getTitle(),
        ];
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /** @return array{affiliate_masked: ?string, account_kind: string, session_status: string, last_checked_at: ?string} */
    #[Computed]
    public function accountContext(): array
    {
        abort_unless(static::canAccess(), 403);

        $settings = AppSetting::current();
        $active = AffiliateAccount::active();
        $id = (string) ($active?->affiliate_id ?? $settings->effectiveShopeeFallbackAffiliateId());
        $meta = $settings->shopeePortalCookieMeta();
        $status = $meta['status'];
        if ($meta['affiliate_id'] !== null && $meta['affiliate_id'] !== $id) {
            $status = 'account_mismatch';
        }
        if (! in_array($status, ['ready', 'unconfigured', 'unverified', 'cookie_expired', 'account_mismatch', 'verification_required', 'rate_limited', 'operator_required'], true)) {
            $status = 'unknown';
        }
        $checked = null;
        if (is_string($meta['last_checked_at']) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $meta['last_checked_at'])) {
            try {
                $checked = CarbonImmutable::parse($meta['last_checked_at'])->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s');
            } catch (Throwable) {
                // Stored metadata may be missing or invalid.
            }
        }

        return [
            'affiliate_masked' => ShopeeOfferObservation::maskAffiliateId($id),
            'account_kind' => $active !== null ? 'active' : ($id !== '' ? 'fallback' : 'unconfigured'),
            'session_status' => $status,
            'last_checked_at' => $checked,
        ];
    }

    public function updatedProductInput(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->commissionResult = null;
        $this->commissionError = null;
    }

    public function testCommission(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->commissionError = null;
        $this->validate([
            'productInput' => ['required', 'string', 'max:2048'],
        ], [
            'productInput.required' => 'Vui lòng nhập link sản phẩm Shopee.',
            'productInput.max' => 'Link sản phẩm không được vượt quá 2.048 ký tự.',
        ]);

        $input = trim($this->productInput);
        $key = 'admin.shopee-commission-test.'.auth('admin')->id();
        try {
            $lock = Cache::lock($key.'.lock', 60);
            if (! $lock->get()) {
                $this->commissionError = 'Đang có lần kiểm tra hoa hồng khác. Vui lòng chờ kết quả.';

                return;
            }
            try {
                if (RateLimiter::tooManyAttempts($key.'.rate', 6)) {
                    $this->commissionError = 'Đã đến giới hạn kiểm tra. Vui lòng chờ trước khi thử lại.';

                    return;
                }
                $duplicateKey = $key.'.duplicate.'.hash('sha256', $input);
                if (! Cache::add($duplicateKey, true, 8)) {
                    $this->commissionError = 'Sản phẩm vừa được kiểm tra. Vui lòng chờ trước khi kiểm tra lại.';

                    return;
                }

                $this->commissionResult = null;
                RateLimiter::hit($key.'.rate', 60);
                try {
                    $this->commissionResult = app(ShopeeCommissionInspectionService::class)->inspect($input);
                } catch (ValidationException $exception) {
                    Cache::forget($duplicateKey);
                    throw $exception;
                }
            } finally {
                $lock->release();
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->commissionResult = null;
            $this->commissionError = 'Chưa thể kiểm tra hoa hồng lúc này. Vui lòng kiểm tra trạng thái kết nối rồi thử lại.';
        }

        unset($this->accountContext);
    }
}
