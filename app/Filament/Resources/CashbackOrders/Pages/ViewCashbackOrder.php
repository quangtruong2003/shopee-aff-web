<?php

namespace App\Filament\Resources\CashbackOrders\Pages;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\Pages\AdminViewRecord;
use Illuminate\Database\Eloquent\Model;

class ViewCashbackOrder extends AdminViewRecord
{
    protected static string $resource = CashbackOrderResource::class;

    protected function adminRecordIdentifier(): string
    {
        $record = $this->getRecord();

        return filled($record->order_id) ? (string) $record->order_id : '#'.$record->getKey();
    }

    protected function adminRecordSubheading(): ?string
    {
        $record = $this->getRecord();

        return 'Shopee: '.$record->shopeeStatusLabel().' · Hoàn: '.$record->buyerPayoutLabel();
    }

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
