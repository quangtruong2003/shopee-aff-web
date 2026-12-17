<?php

namespace App\Filament\Resources\ReferralCommissions\Pages;

use App\Filament\Resources\ReferralCommissions\ReferralCommissionResource;
use Filament\Resources\Pages\ViewRecord;

class ViewReferralCommission extends ViewRecord
{
    protected static string $resource = ReferralCommissionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ReferralCommissionResource::makeReverseCommissionAction(),
        ];
    }
}
