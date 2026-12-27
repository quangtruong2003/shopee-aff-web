<?php

namespace App\Filament\Resources\CashbackOrders\Pages;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

class ViewCashbackOrder extends ViewRecord
{
    protected static string $resource = CashbackOrderResource::class;

    protected function resolveRecord(int|string $key): Model
    {
        $record = parent::resolveRecord($key);
        $record->loadMissing([
            'referralCommission.referrer:id,name',
            'events.actor:id,name',
            'events.importBatch:id,filename',
        ]);

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [
            CashbackOrderResource::makeReviewAttributionAction(),
            CashbackOrderResource::makeUnlockOrderAction(),
        ];
    }
}
