<?php

namespace App\Filament\Resources\Withdrawals\Pages;

use App\Filament\Resources\Pages\AdminViewRecord;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\Withdrawal;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;

class ViewWithdrawal extends AdminViewRecord
{
    protected static string $resource = WithdrawalResource::class;

    protected function resolveRecord(int|string $key): Model
    {
        $record = parent::resolveRecord($key);

        if ($record instanceof Withdrawal) {
            $record->load([
                'user:id,name,created_at,available_balance,bank_account_hash,referral_frozen,referral_frozen_reason,referral_tier,withdrawal_locked,referred_by_user_id',
                'processor:id,name',
            ]);
        }

        return $record;
    }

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
        return [];
    }

    public function approveAction(): Action
    {
        return WithdrawalResource::makeApproveAction();
    }

    public function rejectAction(): Action
    {
        return WithdrawalResource::makeRejectAction();
    }
}
