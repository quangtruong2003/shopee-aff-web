<?php

namespace App\Filament\Resources\Referrals\Pages;

use App\Filament\Resources\Pages\AdminViewRecord;
use App\Filament\Resources\Referrals\ReferralResource;
use Filament\Actions\Action;

class ViewReferral extends AdminViewRecord
{
    protected static string $resource = ReferralResource::class;

    protected function adminRecordSubheading(): ?string
    {
        $record = $this->getRecord();

        return $record->statusLabel().' · '.$record->fraudStatusLabel();
    }

    public function approveFlaggedAction(): Action
    {
        return ReferralResource::makeApproveFlaggedAction();
    }

    public function rejectFraudAction(): Action
    {
        return ReferralResource::makeRejectFraudAction();
    }

    public function toggleFreezeReferrerAction(): Action
    {
        return ReferralResource::makeToggleFreezeReferrerAction();
    }
}
