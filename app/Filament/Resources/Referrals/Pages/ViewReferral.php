<?php

namespace App\Filament\Resources\Referrals\Pages;

use App\Filament\Resources\Pages\AdminViewRecord;
use App\Filament\Resources\Referrals\ReferralResource;

class ViewReferral extends AdminViewRecord
{
    protected static string $resource = ReferralResource::class;

    protected function adminRecordSubheading(): ?string
    {
        $record = $this->getRecord();

        return $record->statusLabel().' · '.$record->fraudStatusLabel();
    }

    protected function getHeaderActions(): array
    {
        return [
            ReferralResource::makeApproveFlaggedAction(),
            ReferralResource::makeRejectFraudAction(),
            ReferralResource::makeToggleFreezeReferrerAction(),
        ];
    }
}
