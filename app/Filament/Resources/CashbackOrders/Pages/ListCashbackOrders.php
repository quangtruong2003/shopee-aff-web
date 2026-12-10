<?php

namespace App\Filament\Resources\CashbackOrders\Pages;

use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListCashbackOrders extends ListRecords
{
    protected static string $resource = CashbackOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importReport')
                ->label('Import báo cáo Shopee')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('primary')
                ->url(ImportShopeeReport::getUrl()),
        ];
    }
}
