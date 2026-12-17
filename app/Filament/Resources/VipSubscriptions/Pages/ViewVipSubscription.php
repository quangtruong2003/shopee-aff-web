<?php

namespace App\Filament\Resources\VipSubscriptions\Pages;

use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use Filament\Resources\Pages\ViewRecord;

class ViewVipSubscription extends ViewRecord
{
    protected static string $resource = VipSubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            VipSubscriptionResource::makeApproveVietQrAction(),
            VipSubscriptionResource::makeRejectVietQrAction(),
        ];
    }
}
