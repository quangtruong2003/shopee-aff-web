<?php

namespace App\Filament\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Models\AppSetting;
use App\Models\CashbackOrderEvent;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\ShopeeBrowserConversionClient;
use App\Services\ShopeeReportImportService;
use BackedEnum;
use Carbon\Carbon;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

class ImportShopeeReport extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Đơn hàng & Hoàn tiền';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Import & Đồng bộ đơn';

    protected static ?string $title = 'Import & Đồng bộ đơn Shopee';

    protected static ?string $slug = 'import-shopee-report';

    protected string $view = 'filament.pages.import-shopee-report';

    #[Url(as: 'mode', except: 'file', history: true)]
    public string $activeMode = 'file';

    public function getSubheading(): ?string
    {
        return 'Tải báo cáo hoa hồng Shopee (CSV/XLSX) hoặc đồng bộ tự động qua API. Mọi dữ liệu luôn được đối soát thử trước khi ghi vào sổ cái ví.';
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Đơn hàng & Hoàn tiền',
            $this->getTitle(),
        ];
    }

    public function setImportMode(string $mode): void
    {
        abort_unless(static::canAccess(), 403);

        if (in_array($mode, ['file', 'api'], true)) {
            $changed = $mode !== $this->activeMode;
            $this->activeMode = $mode;

            if ($changed && $this->preview !== null) {
                $this->invalidatePreviewForInputChange();
            }
        }
    }

    /**
     * Any change to the chosen file or API filters makes the old preview stale.
     * Invalidate it immediately so the commit button cannot apply old data.
     */
    public function updated(string $property, mixed $value): void
    {
        if ($this->preview === null) {
            return;
        }

        $fileInputChanged = str_starts_with($property, 'data.report_file')
            || str_starts_with($property, 'data.report_original_name');
        $apiInputChanged = $this->previewSource === 'api'
            && in_array($property, ['syncFrom', 'syncTo', 'syncStatus', 'syncSubId', 'syncOrderId', 'syncAllTime'], true);

        if ($fileInputChanged || $apiInputChanged) {
            $this->invalidatePreviewForInputChange();
        }
    }

    private function invalidatePreviewForInputChange(): void
    {
        if ($this->isValidImportPath($this->stagedRelativePath) && Storage::disk('local')->exists($this->stagedRelativePath)) {
            Storage::disk('local')->delete($this->stagedRelativePath);
        }

        $this->resetStagedState();

        Notification::make()
            ->title('Bản xem trước cũ đã được hủy')
            ->body('Đầu vào đã thay đổi. Hãy chạy lại đối soát thử trước khi ghi dữ liệu.')
            ->info()
            ->send();
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * @var array<string, mixed>|null
     */
    public ?array $preview = null;

    /** @var 'file'|'api'|null */
    public ?string $previewSource = null;

    public ?string $stagedRelativePath = null;

    public ?string $stagedOriginalName = null;

    public ?string $stagedApiDigest = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $lastBatchSummary = null;

    public string $syncFrom = '';

    public string $syncTo = '';

    public string $syncStatus = 'all';

    public string $syncSubId = '';

    public string $syncOrderId = '';

    public bool $syncAllTime = false;

    public bool $addLiveTagConfigured = false;

    public ?string $lastApiSyncAt = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $apiSyncSummary = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $stagedApiFilters = null;

    public ?string $lastError = null;

    /** @var 'file'|'api'|null */
    public ?string $lastErrorSource = null;

    public function mount(): void
    {
        if (! in_array($this->activeMode, ['file', 'api'], true)) {
            $this->activeMode = 'file';
        }

        $this->form->fill();

        $settings = AppSetting::current(fresh: true);
        $this->refreshSyncTelemetry($settings);
        $this->syncFrom = now('Asia/Ho_Chi_Minh')->subDays($settings->effectiveShopeeOrderSyncLookbackDays())->format('Y-m-d');
        $this->syncTo = now('Asia/Ho_Chi_Minh')->format('Y-m-d');
    }

    protected function getViewData(): array
    {
        return [
            'syncTelemetry' => $this->buildAutoSyncTelemetryViewData(AppSetting::current(fresh: true)),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Cách 1: Tải lên tệp báo cáo hoa hồng Shopee (CSV / XLSX)')
                    ->description('Chấp nhận file .csv hoặc .xlsx xuất từ affiliate.shopee.vn (Tiếng Việt & Tiếng Anh). Hệ thống luôn chạy đối soát thử (Dry-run) trước khi ghi dữ liệu.')
                    ->schema([
                        FileUpload::make('report_file')
                            ->label('Tệp báo cáo (.csv hoặc .xlsx)')
                            ->disk('local')
                            ->directory('shopee-imports')
                            ->visibility('private')
                            ->storeFileNamesIn('report_original_name')
                            ->acceptedFileTypes([
                                'text/csv',
                                'text/plain',
                                'text/comma-separated-values',
                                'application/csv',
                                'application/vnd.ms-excel',
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/zip',
                            ])
                            ->maxSize(20480)
                            ->required()
                            ->helperText('Tệp được lưu tạm trên ổ đĩa riêng tư, tự động xóa ngay sau khi xác nhận ghi và tối đa 24 giờ nếu không ghi.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function runDryRun(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->activeMode = 'file';
        $this->lastBatchSummary = null;
        $this->apiSyncSummary = null;
        $this->stagedApiFilters = null;
        $this->stagedApiDigest = null;
        $this->lastError = null;
        $this->lastErrorSource = null;

        $state = $this->form->getState();
        $rawPath = $state['report_file'] ?? null;
        $relativePath = is_array($rawPath) ? (string) reset($rawPath) : (string) $rawPath;

        if (! $this->isValidImportPath($relativePath) || ! Storage::disk('local')->exists($relativePath)) {
            $this->preview = null;
            $this->previewSource = null;
            $this->lastError = 'Không tìm thấy tệp tải lên. Vui lòng chọn lại tệp báo cáo .csv hoặc .xlsx.';
            $this->lastErrorSource = 'file';

            Notification::make()
                ->title('Không tìm thấy tệp tải lên')
                ->body('Vui lòng chọn lại tệp báo cáo .csv hoặc .xlsx.')
                ->danger()
                ->send();

            return;
        }

        if ($this->stagedRelativePath !== null && $this->stagedRelativePath !== $relativePath && $this->isValidImportPath($this->stagedRelativePath)) {
            Storage::disk('local')->delete($this->stagedRelativePath);
        }

        $rawOriginal = $state['report_original_name'] ?? null;
        $originalName = is_array($rawOriginal)
            ? (string) reset($rawOriginal)
            : (filled($rawOriginal) ? (string) $rawOriginal : basename($relativePath));

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION) ?: pathinfo($relativePath, PATHINFO_EXTENSION));
        if (! in_array($ext, ['csv', 'xlsx'], true)) {
            Storage::disk('local')->delete($relativePath);
            $this->resetStagedState();
            $this->lastError = 'Định dạng tệp không hợp lệ. Chỉ hỗ trợ tệp báo cáo định dạng .csv hoặc .xlsx.';
            $this->lastErrorSource = 'file';

            Notification::make()
                ->title('Định dạng tệp không hợp lệ')
                ->body('Chỉ hỗ trợ tệp báo cáo định dạng .csv hoặc .xlsx.')
                ->danger()
                ->send();

            return;
        }

        $absolutePath = Storage::disk('local')->path($relativePath);

        try {
            /** @var ShopeeReportImportService $importService */
            $importService = app(ShopeeReportImportService::class);
            $result = $importService->dryRun($absolutePath, $originalName);

            $this->preview = $result;
            $this->previewSource = 'file';
            $this->stagedRelativePath = $relativePath;
            $this->stagedOriginalName = $originalName;
            $this->writeStagedSnapshot();

            $errorCount = count($result['errors'] ?? []);
            if ($errorCount > 0) {
                Notification::make()
                    ->title('Dry-run hoàn tất nhưng có lỗi dữ liệu')
                    ->body("Phát hiện {$errorCount} dòng lỗi trong tổng số {$result['total_rows']} dòng. Vui lòng kiểm tra trước khi ghi.")
                    ->warning()
                    ->send();
            } else {
                Notification::make()
                    ->title('Xem trước đối soát hoàn tất')
                    ->body("Đã phân tích {$result['total_rows']} dòng (Mới: {$result['inserted_rows']}, Cập nhật: {$result['updated_rows']}, Clawback: {$result['clawback_rows']}).")
                    ->success()
                    ->send();
            }
        } catch (DomainException $e) {
            $this->discardFailedUpload($relativePath);
            $this->preview = null;
            $this->previewSource = null;
            $this->lastError = $e->getMessage();
            $this->lastErrorSource = 'file';

            Notification::make()
                ->title('Không thể đọc báo cáo')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } catch (Throwable $e) {
            report($e);
            $this->discardFailedUpload($relativePath);
            $this->preview = null;
            $this->previewSource = null;
            $this->lastError = 'Không thể phân tích tệp báo cáo. Vui lòng thử lại sau.';
            $this->lastErrorSource = 'file';

            Notification::make()
                ->title('Lỗi phân tích tệp báo cáo')
                ->body('Không thể phân tích tệp báo cáo. Vui lòng thử lại sau.')
                ->danger()
                ->send();
        }
    }

    public function runApiSyncDryRun(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->activeMode = 'api';
        $this->lastBatchSummary = null;
        $this->lastError = null;
        $this->lastErrorSource = null;
        $this->resetErrorBag(['syncFrom', 'syncTo']);

        $settings = AppSetting::current(fresh: true);
        $this->refreshSyncTelemetry($settings);

        if (! $settings->canAutoSyncShopeeOrders()) {
            $this->lastError = 'Chưa cấu hình khóa API đồng bộ đơn Shopee (AddLiveTag API Key chính hoặc Shopee Open API). Hãy cấu hình tại Cài đặt hệ thống trước khi đồng bộ.';
            $this->lastErrorSource = 'api';

            Notification::make()
                ->title('Chưa cấu hình khóa API đồng bộ đơn Shopee')
                ->body('Hãy dán AddLiveTag API Key chính hoặc App ID/Secret Shopee Open API tại Cài đặt hệ thống trước khi đồng bộ đơn hàng.')
                ->warning()
                ->send();

            return;
        }

        $fromInput = trim($this->syncFrom);
        $toInput = trim($this->syncTo);

        if (! $this->syncAllTime && $fromInput !== '' && ! $this->isValidIsoDate($fromInput)) {
            $this->addError('syncFrom', 'Ngày bắt đầu không hợp lệ (cần định dạng YYYY-MM-DD và ngày tồn tại).');
            $this->failApiSyncDryRun('Ngày bắt đầu không hợp lệ (cần định dạng YYYY-MM-DD và ngày tồn tại).', 'Khoảng thời gian không hợp lệ', 'warning');

            return;
        }

        if (! $this->syncAllTime && $toInput !== '' && ! $this->isValidIsoDate($toInput)) {
            $this->addError('syncTo', 'Ngày kết thúc không hợp lệ (cần định dạng YYYY-MM-DD và ngày tồn tại).');
            $this->failApiSyncDryRun('Ngày kết thúc không hợp lệ (cần định dạng YYYY-MM-DD và ngày tồn tại).', 'Khoảng thời gian không hợp lệ', 'warning');

            return;
        }

        $filters = $this->buildApiSyncFilters();

        if (! $this->syncAllTime && $filters['from'] > $filters['to']) {
            $this->addError('syncFrom', 'Ngày bắt đầu không được lớn hơn ngày kết thúc.');
            $this->failApiSyncDryRun(
                'Ngày bắt đầu không được lớn hơn ngày kết thúc. Vui lòng chọn lại khoảng thời gian hợp lệ.',
                'Khoảng thời gian không hợp lệ',
                'warning',
            );

            return;
        }

        try {
            $result = app(AddLiveTagConversionSyncService::class)->dryRun($filters);
        } catch (Throwable $e) {
            report($e);
            $this->failApiSyncDryRun(
                'Không thể lấy dữ liệu đồng bộ từ AddLiveTag. Vui lòng thử lại sau.',
                'Không thể đồng bộ đơn từ AddLiveTag',
                'danger',
            );

            return;
        }

        if (! $result['ok'] || ! is_array($result['preview'])) {
            $this->failApiSyncDryRun(
                (string) ($result['error'] ?? 'Lỗi không xác định khi gọi Conversion API.'),
                'Không thể đồng bộ đơn từ AddLiveTag',
                'danger',
            );

            return;
        }

        if ($this->isValidImportPath($this->stagedRelativePath) && Storage::disk('local')->exists($this->stagedRelativePath)) {
            Storage::disk('local')->delete($this->stagedRelativePath);
        }

        $this->stagedRelativePath = null;
        $this->stagedOriginalName = null;
        $this->preview = $result['preview'];
        $this->previewSource = 'api';
        $this->stagedApiFilters = $filters;
        $this->stagedApiDigest = is_string($result['digest'] ?? null) ? $result['digest'] : null;
        $this->apiSyncSummary = [
            ...$result['summary'],
            'fetched_pages' => $result['fetched_pages'],
            'total_available' => $result['total_available'],
            'truncated' => $result['truncated'],
            'provider' => $result['provider'] ?? null,
            'empty' => (bool) ($result['empty'] ?? false),
        ];
        $this->writeStagedSnapshot();
        $this->refreshSyncTelemetry();

        $p = $result['preview'];
        if (! empty($result['empty']) || (int) ($p['total_rows'] ?? 0) === 0) {
            Notification::make()
                ->title('Không có đơn hàng mới trong khoảng thời gian đã chọn')
                ->body("API phản hồi bình thường nhưng không có đơn hàng khớp bộ lọc ({$filters['from']} → {$filters['to']}).")
                ->info()
                ->send();

            return;
        }

        Notification::make()
            ->title('Xem trước đồng bộ API hoàn tất')
            ->body("Lấy {$p['total_rows']} dòng đơn hàng (Mới: {$p['inserted_rows']}, Cập nhật: {$p['updated_rows']}, Clawback: {$p['clawback_rows']}).")
            ->success()
            ->send();
    }

    public function canCommit(): bool
    {
        if ($this->preview === null) {
            return false;
        }

        if ((int) ($this->preview['total_rows'] ?? 0) <= 0) {
            return false;
        }

        if (! empty($this->preview['errors'] ?? [])) {
            return false;
        }

        if ($this->previewSource === 'api') {
            return is_array($this->stagedApiFilters);
        }

        return $this->isValidImportPath($this->stagedRelativePath) && Storage::disk('local')->exists($this->stagedRelativePath);
    }

    public function commitImportAction(): Action
    {
        return Action::make('commitImport')
            ->label('Xác nhận ghi vào hệ thống')
            ->requiresConfirmation()
            ->modalHeading('Ghi dữ liệu đã xem trước?')
            ->modalDescription(function (): string {
                $notice = AdminStepUp::operationalGraceNotice();
                $preview = $this->preview ?? [];
                $summary = sprintf(
                    'Bản xem trước: %s dòng (Mới %s · Cập nhật %s · Hủy %s · Truy thu %s), biến động tiền hoàn %s%s',
                    number_format((int) ($preview['total_rows'] ?? 0)),
                    number_format((int) ($preview['inserted_rows'] ?? 0)),
                    number_format((int) ($preview['updated_rows'] ?? 0)),
                    number_format((int) ($preview['cancelled_rows'] ?? 0)),
                    number_format((int) ($preview['clawback_rows'] ?? 0)),
                    ((int) ($preview['total_delta_vnd'] ?? 0) > 0 ? '+' : '').number_format((int) ($preview['total_delta_vnd'] ?? 0), 0, ',', '.').'đ',
                    ($this->previewSource === 'api' ? ' · Nguồn API Shopee' : ' · Nguồn tệp '.($preview['filename'] ?? '')),
                );

                return $summary.'. Ghi đúng dữ liệu đã xem trước; mọi thay đổi so với bản xem trước sẽ bị từ chối.'.($notice ? ' '.$notice : '');
            })
            ->modalSubmitActionLabel('Xác nhận ghi vào hệ thống')
            ->schema([AdminStepUp::operationalPasswordField()])
            ->action(function (array $data): void {
                /** @var User $admin */
                $admin = auth()->user();

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                $this->performCommit();
            });
    }

    private function performCommit(): void
    {
        /** @var User|null $admin */
        $admin = auth()->user();

        if (! $admin instanceof User || ! $admin->is_admin || (AppSetting::current()->operationalReauthRequired() && ! AdminStepUp::hasFreshProof($admin))) {
            Notification::make()
                ->title('Cần xác thực lại mật khẩu quản trị')
                ->body('Nhập mật khẩu quản trị hiện tại trước khi ghi dữ liệu vào hệ thống.')
                ->danger()
                ->send();

            return;
        }

        if (! $this->snapshotMatchesStaged()) {
            Notification::make()
                ->title('Dữ liệu đã thay đổi so với bản xem trước. Vui lòng chạy xem trước lại.')
                ->danger()
                ->send();

            return;
        }

        if (! $this->canCommit()) {
            Notification::make()
                ->title('Không thể xác nhận ghi vào hệ thống')
                ->body('Vui lòng chạy "Xem trước đối soát (Dry-run)" sạch không lỗi trước khi ghi.')
                ->warning()
                ->send();

            return;
        }

        if ($this->previewSource === 'api') {
            try {
                $filters = $this->stagedApiFilters ?? $this->buildApiSyncFilters();
                $res = app(AddLiveTagConversionSyncService::class)->commit($filters, $admin, expectedDigest: $this->stagedApiDigest);
            } catch (Throwable $e) {
                report($e);

                Notification::make()
                    ->title('Ghi đồng bộ đơn từ AddLiveTag thất bại')
                    ->body('Không thể ghi dữ liệu đồng bộ. Vui lòng thử lại sau.')
                    ->danger()
                    ->send();

                return;
            }

            if (! $res['ok']) {
                $this->refreshSyncTelemetry();

                if (($res['error_code'] ?? null) === 'preview_mismatch') {
                    $this->resetStagedState();
                    Notification::make()
                        ->title('Bản xem trước đã lỗi thời')
                        ->body((string) ($res['error'] ?? 'Dữ liệu nguồn đã thay đổi so với bản xem trước. Vui lòng chạy lại xem trước.'))
                        ->warning()
                        ->send();

                    return;
                }

                $errorCode = filled($res['error_code'] ?? null) ? "[{$res['error_code']}] " : '';
                Notification::make()
                    ->title('Ghi đồng bộ đơn từ API thất bại')
                    ->body($errorCode.($res['error'] ?? 'Lỗi không xác định.'))
                    ->danger()
                    ->send();

                return;
            }

            if (! empty($res['empty']) || $res['batch'] === null) {
                $this->refreshSyncTelemetry();
                $this->resetStagedState();

                Notification::make()
                    ->title('Đồng bộ hoàn tất — không có đơn hàng mới')
                    ->body('API phản hồi thành công nhưng không có đơn hàng nào cần ghi nhận trong khoảng thời gian đã chọn. Mốc đồng bộ gần nhất đã được cập nhật.')
                    ->info()
                    ->send();

                return;
            }

            $batch = $res['batch'];
            $this->refreshSyncTelemetry();
            $this->resetStagedState();
            $this->recordLastBatchSummary($batch);

            return;
        }

        $relativePath = (string) $this->stagedRelativePath;
        if (! $this->isValidImportPath($relativePath)) {
            Notification::make()
                ->title('Đường dẫn tệp không hợp lệ')
                ->body('Vui lòng tải lên lại tệp báo cáo trước khi ghi.')
                ->danger()
                ->send();

            return;
        }

        $originalName = $this->stagedOriginalName ?? basename($relativePath);
        $absolutePath = Storage::disk('local')->path($relativePath);

        // Serialize UI submissions; ShopeeReportImportService::commit() additionally acquires the
        // shared conversion-sync lock so CSV imports cannot overlap with API sync.
        $lock = Cache::lock('shopee.import_commit.ui', 600);
        if (! $lock->get()) {
            Notification::make()
                ->title('Đang có tiến trình nhập báo cáo Shopee khác chạy song song')
                ->body('Vui lòng thử lại sau khi tiến trình nhập hiện tại hoàn tất.')
                ->warning()
                ->send();

            return;
        }

        try {
            /** @var ShopeeReportImportService $importService */
            $importService = app(ShopeeReportImportService::class);
            $batch = $importService->commit($absolutePath, $admin, $originalName);

            Storage::disk('local')->delete($relativePath);
            $this->resetStagedState();
            $this->recordLastBatchSummary($batch);
        } catch (DomainException $e) {
            if (str_contains($e->getMessage(), 'tiến trình đồng bộ') || str_contains($e->getMessage(), 'tiến trình nhập')) {
                Notification::make()
                    ->title('Đang có tiến trình đồng bộ đơn hàng Shopee khác chạy song song')
                    ->body($e->getMessage())
                    ->warning()
                    ->send();
            } else {
                report($e);
                Notification::make()
                    ->title('Lỗi khi ghi báo cáo vào hệ thống')
                    ->body('Không thể ghi báo cáo vào hệ thống. Vui lòng thử lại sau.')
                    ->danger()
                    ->send();
            }
        } catch (Throwable $e) {
            report($e);

            Notification::make()
                ->title('Lỗi khi ghi báo cáo vào hệ thống')
                ->body('Không thể ghi báo cáo vào hệ thống. Vui lòng thử lại sau.')
                ->danger()
                ->send();
        } finally {
            $lock->release();
        }
    }

    public function resetPreview(): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->isValidImportPath($this->stagedRelativePath) && Storage::disk('local')->exists($this->stagedRelativePath)) {
            Storage::disk('local')->delete($this->stagedRelativePath);
        }

        $this->resetStagedState();

        Notification::make()
            ->title('Đã xoá bản xem trước.')
            ->info()
            ->send();
    }

    private function isValidImportPath(?string $path): bool
    {
        return is_string($path)
            && $path !== ''
            && str_starts_with($path, 'shopee-imports/')
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\')
            && ! str_contains($path, "\0");
    }

    private function discardFailedUpload(string $relativePath): void
    {
        if ($this->isValidImportPath($relativePath)) {
            Storage::disk('local')->delete($relativePath);
        }

        $this->stagedRelativePath = null;
        $this->stagedOriginalName = null;
        $this->stagedApiDigest = null;
        session()->forget('admin.import_snapshot');
    }

    private function isValidIsoDate(string $value): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    private function writeStagedSnapshot(): void
    {
        $hash = $this->stagedSnapshotHash();

        if ($hash === null) {
            session()->forget('admin.import_snapshot');

            return;
        }

        session(['admin.import_snapshot' => [
            'path' => $this->stagedRelativePath,
            'filters' => $this->stagedApiFilters,
            'original_name' => $this->stagedOriginalName,
            'source' => $this->previewSource,
            'api_digest' => $this->stagedApiDigest,
            'hash' => $hash,
        ]]);
    }

    private function snapshotMatchesStaged(): bool
    {
        $snapshot = session('admin.import_snapshot');

        if (! is_array($snapshot) || ! isset($snapshot['hash']) || ! is_string($snapshot['hash'])) {
            return false;
        }

        if (($snapshot['path'] ?? null) !== $this->stagedRelativePath
            || ($snapshot['filters'] ?? null) !== $this->stagedApiFilters
            || ($snapshot['original_name'] ?? null) !== $this->stagedOriginalName
            || ($snapshot['source'] ?? null) !== $this->previewSource
            || ($snapshot['api_digest'] ?? null) !== $this->stagedApiDigest) {
            return false;
        }

        $hash = $this->stagedSnapshotHash();

        return $hash !== null && hash_equals($snapshot['hash'], $hash);
    }

    /**
     * Single hash computation shared by snapshot write and verify so the
     * two sites can never diverge. Null on encode failure (fail-closed:
     * no snapshot written, commit refused).
     */
    private function stagedSnapshotHash(): ?string
    {
        try {
            $encoded = json_encode(
                [$this->stagedRelativePath, $this->stagedApiFilters, $this->preview, $this->stagedOriginalName, $this->previewSource],
                JSON_THROW_ON_ERROR,
            );
        } catch (\JsonException) {
            return null;
        }

        return hash('sha256', $encoded);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildApiSyncFilters(): array
    {
        $tz = 'Asia/Ho_Chi_Minh';
        if ($this->syncAllTime) {
            $from = now($tz)->subDays(ShopeeBrowserConversionClient::FULL_HISTORY_DAYS)->format('Y-m-d');
            $to = now($tz)->format('Y-m-d');
        } else {
            $from = $this->isValidIsoDate(trim($this->syncFrom))
                ? trim($this->syncFrom)
                : now($tz)->subDays(7)->format('Y-m-d');
            $to = $this->isValidIsoDate(trim($this->syncTo))
                ? trim($this->syncTo)
                : now($tz)->format('Y-m-d');
        }

        $filters = [
            'from' => $from,
            'to' => $to,
        ];

        if ($this->syncAllTime) {
            $filters['all_time'] = true;
        }

        if ($this->syncStatus !== '' && $this->syncStatus !== 'all') {
            $filters['status'] = $this->syncStatus;
        }
        if (trim($this->syncSubId) !== '') {
            $filters['sub_id'] = trim($this->syncSubId);
        }
        if (trim($this->syncOrderId) !== '') {
            $filters['order_id'] = trim($this->syncOrderId);
        }

        return $filters;
    }

    private function recordLastBatchSummary(ImportBatch $batch): void
    {
        $this->lastBatchSummary = [
            'id' => $batch->id,
            'filename' => $batch->filename,
            'total_rows' => $batch->total_rows,
            'inserted_rows' => $batch->inserted_rows,
            'updated_rows' => $batch->updated_rows,
            'cancelled_rows' => $batch->cancelled_rows,
            'clawback_rows' => $batch->clawback_rows,
            'skipped_rows' => $batch->skipped_rows,
            'total_delta_vnd' => $batch->total_delta_vnd,
            'url' => ImportBatchResource::getUrl('view', ['record' => $batch]),
        ];

        $deltaSign = $batch->total_delta_vnd >= 0 ? '+' : '';
        $deltaFmt = $deltaSign.number_format($batch->total_delta_vnd, 0, ',', '.').'đ';

        Notification::make()
            ->title("Đã ghi đối soát thành công — Đợt #{$batch->id}")
            ->body("Tổng {$batch->total_rows} dòng · Mới: {$batch->inserted_rows} · Cập nhật: {$batch->updated_rows} · Hủy: {$batch->cancelled_rows} · Clawback: {$batch->clawback_rows} · Biến động: {$deltaFmt}")
            ->success()
            ->send();
    }

    private function failApiSyncDryRun(string $message, string $title, string $status): void
    {
        $this->preview = null;
        $this->previewSource = null;
        $this->apiSyncSummary = null;
        $this->stagedApiFilters = null;
        $this->stagedApiDigest = null;
        $this->lastError = $message;
        $this->lastErrorSource = 'api';

        Notification::make()
            ->title($title)
            ->body($message)
            ->status($status)
            ->send();
    }

    private function resetStagedState(): void
    {
        session()->forget('admin.import_snapshot');
        $this->preview = null;
        $this->previewSource = null;
        $this->stagedRelativePath = null;
        $this->stagedOriginalName = null;
        $this->stagedApiDigest = null;
        $this->apiSyncSummary = null;
        $this->stagedApiFilters = null;
        $this->lastError = null;
        $this->lastErrorSource = null;
        $this->resetErrorBag(['syncFrom', 'syncTo']);
        $this->data = [];
        $this->form->fill();
    }

    private function refreshSyncTelemetry(?AppSetting $settings = null): void
    {
        $settings ??= AppSetting::current(fresh: true);
        $this->addLiveTagConfigured = $settings->canAutoSyncShopeeOrders();

        $telemetry = $settings->orderSyncTelemetry();
        $lastSyncIso = $telemetry['last_conversion_sync_at'] ?? $telemetry['last_run_at'];
        $this->lastApiSyncAt = $this->formatVnTimestamp($lastSyncIso);
    }

    /**
     * @return array{
     *   enabled: bool,
     *   can_auto_sync: bool,
     *   status_label: string,
     *   status_tone: string,
     *   interval_label: string,
     *   cron: string,
     *   provider_key: string,
     *   provider_label: string,
     *   lookback_days: int,
     *   reconcile_days: int,
     *   last_run_at: ?string,
     *   last_status: ?string,
     *   last_status_label: string,
     *   last_status_tone: string,
     *   last_source_label: string,
     *   last_error: ?string,
     *   last_error_code: ?string,
     *   last_summary: array<string, mixed>,
     *   recent_runs: list<array{
     *     run_at: string,
     *     status: string,
     *     status_label: string,
     *     status_tone: string,
     *     source_label: string,
     *     range: string,
     *     detail: string
     *   }>,
     *   settings_url: string
     * }
     */
    private function buildAutoSyncTelemetryViewData(AppSetting $settings): array
    {
        $telemetry = $settings->orderSyncTelemetry();
        $enabled = $settings->isShopeeOrderSyncEnabled();
        $canAutoSync = $settings->canAutoSyncShopeeOrders();
        $lastStatus = $telemetry['last_status'];

        $statusLabel = match (true) {
            ! $enabled => 'Đang tạm dừng',
            ! $canAutoSync => 'Chưa cấu hình API',
            default => 'Đang bật tự động',
        };
        $statusTone = match (true) {
            ! $enabled => 'warning',
            ! $canAutoSync => 'neutral',
            default => 'success',
        };

        $lastStatusLabel = match ($lastStatus) {
            'ok' => 'Thành công',
            'empty' => 'Không có đơn mới',
            'error' => 'Gặp lỗi',
            default => 'Chưa chạy',
        };
        $lastStatusTone = match ($lastStatus) {
            'ok' => 'success',
            'empty' => 'info',
            'error' => 'danger',
            default => 'neutral',
        };

        $recentRuns = [];
        foreach (array_slice($telemetry['recent_runs'], 0, 5) as $run) {
            $runStatus = (string) ($run['status'] ?? 'error');
            $summary = is_array($run['summary'] ?? null) ? $run['summary'] : [];
            $from = is_string($summary['from'] ?? null) ? $summary['from'] : '';
            $to = is_string($summary['to'] ?? null) ? $summary['to'] : '';
            $range = ($from !== '' && $to !== '') ? "{$from} → {$to}" : '—';

            if ($runStatus === 'ok') {
                $detail = sprintf(
                    'Tổng %s · Mới %s · Cập nhật %s · Truy thu %s',
                    number_format((int) ($summary['total_rows'] ?? 0)),
                    number_format((int) ($summary['inserted_rows'] ?? 0)),
                    number_format((int) ($summary['updated_rows'] ?? 0)),
                    number_format((int) ($summary['clawback_rows'] ?? 0)),
                );
            } elseif ($runStatus === 'empty') {
                $detail = 'API phản hồi thành công (0 đơn mới)';
            } else {
                $errCode = filled($run['error_code'] ?? null) ? "[{$run['error_code']}] " : '';
                $detail = $errCode.(string) ($run['error'] ?? 'Lỗi không xác định');
            }

            $recentRuns[] = [
                'run_at' => $this->formatVnTimestamp(is_string($run['run_at'] ?? null) ? $run['run_at'] : null) ?? '—',
                'status' => $runStatus,
                'status_label' => match ($runStatus) {
                    'ok' => 'Thành công',
                    'empty' => '0 đơn mới',
                    default => 'Lỗi',
                },
                'status_tone' => match ($runStatus) {
                    'ok' => 'success',
                    'empty' => 'info',
                    default => 'danger',
                },
                'source_label' => $this->formatSyncSourceLabel(is_string($run['source'] ?? null) ? $run['source'] : null),
                'range' => $range,
                'detail' => $detail,
            ];
        }

        return [
            'enabled' => $enabled,
            'can_auto_sync' => $canAutoSync,
            'status_label' => $statusLabel,
            'status_tone' => $statusTone,
            'interval_label' => $settings->shopeeOrderSyncIntervalLabel(),
            'cron' => $settings->shopeeOrderSyncCronExpression(),
            'provider_key' => $settings->effectiveShopeeOrderSyncProvider(),
            'provider_label' => $settings->shopeeOrderSyncProviderLabel(),
            'lookback_days' => $settings->effectiveShopeeOrderSyncLookbackDays(),
            'reconcile_days' => $settings->effectiveShopeeOrderSyncReconcileDays(),
            'last_run_at' => $this->formatVnTimestamp($telemetry['last_run_at'] ?? $telemetry['last_conversion_sync_at']),
            'last_status' => $lastStatus,
            'last_status_label' => $lastStatusLabel,
            'last_status_tone' => $lastStatusTone,
            'last_source_label' => $this->formatSyncSourceLabel($telemetry['last_source']),
            'last_error' => $telemetry['last_error'],
            'last_error_code' => $telemetry['last_error_code'],
            'last_summary' => $telemetry['last_summary'],
            'recent_runs' => $recentRuns,
            'historical_reconcile' => $this->buildHistoricalReconcileViewData($settings),
            'settings_url' => ManageSettings::getUrl(['section' => 'shopee']),
        ];
    }

    /**
     * @return array{status: ?string, status_label: string, last_run_at: ?string, last_completed_at: ?string, last_error: ?string, last_error_code: ?string, processed_batches: int, total_checked: int, total_updated: int, total_delta_vnd: int, anomaly_blocked_count: int}
     */
    private function buildHistoricalReconcileViewData(AppSetting $settings): array
    {
        $state = $settings->historicalReconcileState();
        $status = $state['status'];

        return [
            'status' => $status,
            'status_label' => match ($status) {
                'completed' => 'Hoàn tất',
                'in_progress' => 'Đang tiếp tục',
                'running' => 'Đang chạy',
                'error' => 'Gặp lỗi',
                'dry_run' => 'Đã kiểm tra thử',
                default => 'Chưa chạy',
            },
            'last_run_at' => $this->formatVnTimestamp($state['last_run_at']),
            'last_completed_at' => $this->formatVnTimestamp($state['last_completed_at']),
            'last_error' => $state['last_error'],
            'last_error_code' => $state['last_error_code'],
            'processed_batches' => (int) $state['processed_batches'],
            'total_checked' => (int) $state['total_checked'],
            'total_updated' => (int) $state['total_updated'],
            'total_delta_vnd' => (int) $state['total_delta_vnd'],
            'anomaly_blocked_count' => (int) $state['anomaly_blocked_count'],
        ];
    }

    private function formatVnTimestamp(?string $iso): ?string
    {
        if (! is_string($iso) || trim($iso) === '') {
            return null;
        }

        try {
            return Carbon::parse($iso)->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    private function formatSyncSourceLabel(?string $source): string
    {
        return match ($source) {
            CashbackOrderEvent::SOURCE_LG_WORKER => 'LG Shopee Worker',
            CashbackOrderEvent::SOURCE_ADDLIVETAG_API => 'AddLiveTag API',
            CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API => 'Shopee Open API',
            CashbackOrderEvent::SOURCE_CSV => 'File CSV',
            CashbackOrderEvent::SOURCE_XLSX => 'File XLSX',
            default => filled($source) ? (string) $source : 'Chưa xác định',
        };
    }
}
