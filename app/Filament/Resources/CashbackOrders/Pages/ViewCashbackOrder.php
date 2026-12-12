<?php

namespace App\Filament\Resources\CashbackOrders\Pages;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use Filament\Resources\Pages\ViewRecord;

class ViewCashbackOrder extends ViewRecord
{
    protected static string $resource = CashbackOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CashbackOrderResource::makeReviewAttributionAction(),
            CashbackOrderResource::makeUnlockOrderAction(),
        ];
    }
}
