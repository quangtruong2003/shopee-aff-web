<?php

namespace App\Filament\Resources\Withdrawals\Pages;

use App\Filament\Resources\Pages\AdminViewRecord;
use App\Filament\Resources\Withdrawals\WithdrawalResource;

class ViewWithdrawal extends AdminViewRecord
{
    protected static string $resource = WithdrawalResource::class;

    protected function adminRecordIdentifier(): string
    {
        $record = $this->getRecord();

        return filled($record->transfer_code) ? (string) $record->transfer_code : '#'.$record->getKey();
    }

    protected function adminRecordSubheading(): ?string
    {
        $record = $this->getRecord();

        return $record->statusLabel().' · '.number_format((int) $record->amount_vnd, 0, ',', '.').' ₫';
    }

    protected function getHeaderActions(): array
    {
        return [
            WithdrawalResource::makeApproveAction(),
            WithdrawalResource::makeRejectAction(),
        ];
    }
}
