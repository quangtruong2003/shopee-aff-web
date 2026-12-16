<?php

namespace App\Filament\Resources\ImportBatches\Pages;

use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Filament\Resources\Pages\AdminListRecords;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;

class ListImportBatches extends AdminListRecords
{
    protected static string $resource = ImportBatchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importNew')
                ->label('Import báo cáo mới')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('primary')
                ->url(ImportShopeeReport::getUrl()),
        ];
    }
}
