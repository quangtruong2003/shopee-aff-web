<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Models\User;
use App\Services\ShopeeReportImportService;
use BackedEnum;
use DomainException;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;
use Throwable;
use UnitEnum;

class ImportShopeeReport extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Vận hành hoàn tiền';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Import báo cáo Shopee';

    protected static ?string $title = 'Import báo cáo Shopee (CSV / XLSX)';

    protected static ?string $slug = 'import-shopee-report';

    protected string $view = 'filament.pages.import-shopee-report';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * @var array<string, mixed>|null
     */
    public ?array $preview = null;

    public ?string $stagedRelativePath = null;

    public ?string $stagedOriginalName = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $lastBatchSummary = null;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Bước 1: Tải lên báo cáo hoa hồng Shopee')
                    ->description('Chấp nhận file .csv hoặc .xlsx xuất từ affiliate.shopee.vn (Tiếng Việt & Tiếng Anh). Hệ thống sẽ luôn chạy đối soát thử (Dry-run) trước khi ghi dữ liệu.')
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

        $state = $this->form->getState();
        $rawPath = $state['report_file'] ?? null;
        $relativePath = is_array($rawPath) ? (string) reset($rawPath) : (string) $rawPath;

        if ($relativePath === '' || ! Storage::disk('local')->exists($relativePath)) {
            $this->preview = null;

            Notification::make()
                ->title('Không tìm thấy tệp tải lên')
                ->body('Vui lòng chọn lại tệp báo cáo .csv hoặc .xlsx.')
                ->danger()
                ->send();

            return;
        }

        // Delete any previously staged file if a different one was uploaded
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

            Notification::make()
                ->title('Không thể đọc báo cáo')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } catch (Throwable $e) {
            $this->preview = null;

            Notification::make()
                ->title('Lỗi phân tích tệp báo cáo')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function canCommit(): bool
    {
        if ($this->preview === null || $this->stagedRelativePath === null) {
            return false;
        }

        if (! Storage::disk('local')->exists($this->stagedRelativePath)) {
            return false;
        }

        if ((int) ($this->preview['total_rows'] ?? 0) <= 0) {
            return false;
        }

        return empty($this->preview['errors'] ?? []);
    }

    public function commitImport(): void
    {
        if (! $this->canCommit()) {
            Notification::make()
                ->title('Không thể xác nhận ghi vào hệ thống')
                ->body('Vui lòng chạy "Xem trước đối soát (Dry-run)" sạch không lỗi trước khi ghi.')
                ->warning()
                ->send();

            return;
        }

        $relativePath = (string) $this->stagedRelativePath;
        $originalName = $this->stagedOriginalName ?? basename($relativePath);
        $absolutePath = Storage::disk('local')->path($relativePath);

        try {
            /** @var User|null $admin */
            $admin = auth()->user();

            /** @var ShopeeReportImportService $importService */
            $importService = app(ShopeeReportImportService::class);
            $batch = $importService->commit($absolutePath, $admin, $originalName);

            Storage::disk('local')->delete($relativePath);
            $this->resetStagedState();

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
                ->title("Đã ghi báo cáo thành công — Đợt #{$batch->id}")
                ->body("Tổng {$batch->total_rows} dòng · Mới: {$batch->inserted_rows} · Cập nhật: {$batch->updated_rows} · Hủy: {$batch->cancelled_rows} · Clawback: {$batch->clawback_rows} · Biến động: {$deltaFmt}")
                ->success()
                ->send();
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

    private function resetStagedState(): void
    {
        $this->preview = null;
        $this->stagedRelativePath = null;
        $this->stagedOriginalName = null;
        $this->data = [];
        $this->form->fill();
    }
}
