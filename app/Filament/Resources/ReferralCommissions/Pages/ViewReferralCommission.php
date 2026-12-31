<?php

namespace App\Filament\Resources\ReferralCommissions\Pages;

use App\Filament\Resources\Pages\AdminViewRecord;
use App\Filament\Resources\ReferralCommissions\ReferralCommissionResource;
use Filament\Actions\Action;

class ViewReferralCommission extends AdminViewRecord
{
    protected static string $resource = ReferralCommissionResource::class;

    protected function adminRecordSubheading(): ?string
    {
        $record = $this->getRecord();

        return $record->statusLabel().' · '.$record->sourceTypeLabel();
    }

    public function reverseCommissionAction(): Action
    {
        return ReferralCommissionResource::makeReverseCommissionAction();
    }
}
