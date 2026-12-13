<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Models\AppSetting;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\ShopeeReportImportService;
use BackedEnum;
use DomainException;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Throwable;
use UnitEnum;

class ImportShopeeReport extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Hoàn tiền & Đơn hàng';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Import & Đồng bộ đơn';

    protected static ?string $title = 'Import & Đồng bộ đơn Shopee';

    protected static ?string $slug = 'import-shopee-report';

    protected string $view = 'filament.pages.import-shopee-report';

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

    /**
     * @var array<string, mixed>|null
     */
    public ?array $lastBatchSummary = null;

    public string $syncFrom = '';

    public string $syncTo = '';

    public string $syncStatus = 'all';

    public string $syncSubId = '';

    public string $syncOrderId = '';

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

    public string $commitConfirmationPassword = '';

    public function mount(): void
    {
        $this->form->fill();

        $settings = AppSetting::current(fresh: true);
        $this->addLiveTagConfigured = $settings->effectiveShopeeDataApiKey() !== '';
        $this->lastApiSyncAt = $settings->addlivetag_last_conversion_sync_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s');
        $this->syncFrom = now('Asia/Ho_Chi_Minh')->subDays(7)->format('Y-m-d');
        $this->syncTo = now('Asia/Ho_Chi_Minh')->format('Y-m-d');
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
                            ->helperText('Tệp được lưu tạm trên ổ đĩa riêng tư và tự động xóa ngay sau khi xác nhận ghi vào hệ thống.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function runDryRun(): void
    {
        $this->lastBatchSummary = null;
        $this->apiSyncSummary = null;
        $this->stagedApiFilters = null;

        $state = $this->form->getState();
        $rawPath = $state['report_file'] ?? null;
        $relativePath = is_array($rawPath) ? (string) reset($rawPath) : (string) $rawPath;

        if ($relativePath === '' || ! Storage::disk('local')->exists($relativePath)) {
            $this->preview = null;
            $this->previewSource = null;

            Notification::make()
                ->title('Không tìm thấy tệp tải lên')
                ->body('Vui lòng chọn lại tệp báo cáo .csv hoặc .xlsx.')
                ->danger()
                ->send();

            return;
        }

        if ($this->stagedRelativePath !== null && $this->stagedRelativePath !== $relativePath) {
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
            $this->preview = null;
            $this->previewSource = null;

            Notification::make()
                ->title('Không thể đọc báo cáo')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } catch (Throwable $e) {
            $this->preview = null;
            $this->previewSource = null;

            Notification::make()
                ->title('Lỗi phân tích tệp báo cáo')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function runApiSyncDryRun(): void
    {
        $this->lastBatchSummary = null;

        if (AppSetting::current(fresh: true)->effectiveShopeeDataApiKey() === '') {
            Notification::make()
                ->title('Chưa cấu hình AddLiveTag API Key chính')
                ->body('Hãy dán API Key tại Cài đặt hệ thống trước khi đồng bộ đơn hàng.')
                ->warning()
                ->send();

            return;
        }

        $filters = $this->buildApiSyncFilters();
        $result = app(AddLiveTagConversionSyncService::class)->dryRun($filters);

        if (! $result['ok'] || ! is_array($result['preview'])) {
            $this->preview = null;
            $this->previewSource = null;
            $this->apiSyncSummary = null;
            $this->stagedApiFilters = null;

            Notification::make()
                ->title('Không thể đồng bộ đơn từ AddLiveTag')
                ->body($result['error'] ?? 'Lỗi không xác định khi gọi Conversion API.')
                ->danger()
                ->send();

            return;
        }

        if ($this->stagedRelativePath !== null && Storage::disk('local')->exists($this->stagedRelativePath)) {
            Storage::disk('local')->delete($this->stagedRelativePath);
        }

        $this->stagedRelativePath = null;
        $this->stagedOriginalName = null;
        $this->preview = $result['preview'];
        $this->previewSource = 'api';
        $this->stagedApiFilters = $filters;
        $this->apiSyncSummary = [
            ...$result['summary'],
            'fetched_pages' => $result['fetched_pages'],
            'total_available' => $result['total_available'],
            'truncated' => $result['truncated'],
        ];

        $p = $result['preview'];
        Notification::make()
            ->title('Xem trước đồng bộ AddLiveTag hoàn tất')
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

        return $this->stagedRelativePath !== null && Storage::disk('local')->exists($this->stagedRelativePath);
    }

    public function commitImport(): void
    {
        if (! Hash::check($this->commitConfirmationPassword, auth()->user()?->getAuthPassword() ?? '')) {
            Notification::make()
                ->title('Cần xác thực lại mật khẩu quản trị')
                ->body('Nhập mật khẩu quản trị hiện tại trước khi ghi dữ liệu vào hệ thống.')
                ->warning()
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

        /** @var User|null $admin */
        $admin = auth()->user();

        if ($this->previewSource === 'api') {
            $filters = $this->stagedApiFilters ?? $this->buildApiSyncFilters();
            $res = app(AddLiveTagConversionSyncService::class)->commit($filters, $admin);

            if (! $res['ok'] || $res['batch'] === null) {
                Notification::make()
                    ->title('Ghi đồng bộ đơn từ AddLiveTag thất bại')
                    ->body($res['error'] ?? 'Lỗi không xác định.')
                    ->danger()
                    ->send();

                return;
            }

            $batch = $res['batch'];
            $this->lastApiSyncAt = AppSetting::current(fresh: true)->addlivetag_last_conversion_sync_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s');
            $this->resetStagedState();
            $this->recordLastBatchSummary($batch);

            return;
        }

        $relativePath = (string) $this->stagedRelativePath;
        $originalName = $this->stagedOriginalName ?? basename($relativePath);
        $absolutePath = Storage::disk('local')->path($relativePath);

        try {
            /** @var ShopeeReportImportService $importService */
            $importService = app(ShopeeReportImportService::class);
            $batch = $importService->commit($absolutePath, $admin, $originalName);

            Storage::disk('local')->delete($relativePath);
            $this->resetStagedState();
            $this->recordLastBatchSummary($batch);
        } catch (Throwable $e) {
            Notification::make()
                ->title('Lỗi khi ghi báo cáo vào hệ thống')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function resetPreview(): void
    {
        if ($this->stagedRelativePath !== null && Storage::disk('local')->exists($this->stagedRelativePath)) {
            Storage::disk('local')->delete($this->stagedRelativePath);
        }

        $this->resetStagedState();
    }

    /**
     * @return array<string, string>
     */
    private function buildApiSyncFilters(): array
    {
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($this->syncFrom))
            ? trim($this->syncFrom)
            : now('Asia/Ho_Chi_Minh')->subDays(7)->format('Y-m-d');
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($this->syncTo))
            ? trim($this->syncTo)
            : now('Asia/Ho_Chi_Minh')->format('Y-m-d');

        $filters = [
            'from' => $from,
            'to' => $to,
        ];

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

    private function resetStagedState(): void
    {
        $this->preview = null;
        $this->previewSource = null;
        $this->stagedRelativePath = null;
        $this->stagedOriginalName = null;
        $this->apiSyncSummary = null;
        $this->stagedApiFilters = null;
        $this->data = [];
        $this->form->fill();
    }
}
