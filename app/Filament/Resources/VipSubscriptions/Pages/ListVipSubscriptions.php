<?php

namespace App\Filament\Resources\VipSubscriptions\Pages;

use App\Filament\Resources\Pages\AdminListRecords;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;

class ListVipSubscriptions extends AdminListRecords
{
    protected static string $resource = VipSubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            VipSubscriptionResource::makeGrantTrialDaysAction(),
        ];
    }
}
