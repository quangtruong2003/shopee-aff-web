<?php

namespace App\Filament\Resources\VipSubscriptions\Pages;

use App\Filament\Resources\Pages\AdminViewRecord;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;

class ViewVipSubscription extends AdminViewRecord
{
    protected static string $resource = VipSubscriptionResource::class;

    protected function adminRecordIdentifier(): string
    {
        $record = $this->getRecord();

        return filled($record->transfer_code) ? (string) $record->transfer_code : '#'.$record->getKey();
    }

    protected function adminRecordSubheading(): ?string
    {
        $record = $this->getRecord();

        return $record->statusLabel().' · '.$record->paymentMethodLabel();
    }

    protected function getHeaderActions(): array
    {
        return [
            VipSubscriptionResource::makeApproveVietQrAction(),
            VipSubscriptionResource::makeRejectVietQrAction(),
        ];
    }
}
