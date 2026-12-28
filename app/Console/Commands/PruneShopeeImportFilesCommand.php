<?php

namespace App\Console\Commands;

use App\Services\AddLiveTagConversionSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PruneShopeeImportFilesCommand extends Command
{
    public const SIGNATURE = 'shopee:prune-imports';

    protected $signature = self::SIGNATURE;

    protected $description = 'Xóa các tệp báo cáo Shopee tải lên quá hạn lưu tạm trên ổ đĩa riêng tư';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $cutoff = now()->subHours(AddLiveTagConversionSyncService::IMPORT_RETENTION_HOURS)->getTimestamp();
        $deleted = 0;

        foreach ($disk->files('shopee-imports') as $file) {
            try {
                if ($disk->lastModified($file) < $cutoff) {
                    $disk->delete($file);
                    $deleted++;
                }
            } catch (Throwable $e) {
                $this->warn("Không thể kiểm tra/xóa tệp {$file}: {$e->getMessage()}");
            }
        }

        $this->info("Đã xóa {$deleted} tệp báo cáo Shopee quá hạn.");

        return self::SUCCESS;
    }
}
