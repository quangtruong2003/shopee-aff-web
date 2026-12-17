<?php

namespace App\Filament\Resources\ReferralCommissions\Pages;

use App\Filament\Resources\Pages\AdminListRecords;
use App\Filament\Resources\ReferralCommissions\ReferralCommissionResource;

class ListReferralCommissions extends AdminListRecords
{
    protected static string $resource = ReferralCommissionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ReferralCommissionResource::makeReleaseMaturedAction(),
        ];
    }
}
