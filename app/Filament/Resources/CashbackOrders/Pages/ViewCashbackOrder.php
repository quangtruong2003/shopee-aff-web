<?php

namespace App\Filament\Resources\CashbackOrders\Pages;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Models\CashbackOrder;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

class ViewCashbackOrder extends ViewRecord
{
    protected static string $resource = CashbackOrderResource::class;

    /**
     * Any product line can be opened directly (table group row or a quick-search
     * row). The grouped list query only exposes representative ids, so resolve
     * the exact row here; access is still checked by Filament's authorizeView().
     */
    protected function resolveRecord(int|string $key): Model
    {
        /** @var CashbackOrder $record */
        $record = CashbackOrder::query()
            ->with(['user:id,name', 'convertedLink:id,sub_id,affiliate_link', 'importBatch:id,filename'])
            ->findOrFail($key);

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
