<?php

namespace App\Filament\Resources\WalletTransactions\Pages;

use App\Filament\Resources\Pages\AdminViewRecord;
use App\Filament\Resources\WalletTransactions\WalletTransactionResource;

class ViewWalletTransaction extends AdminViewRecord
{
    protected static string $resource = WalletTransactionResource::class;

    protected function adminRecordSubheading(): ?string
    {
        $record = $this->getRecord();

        return $record->typeLabel().' · '.number_format((int) $record->amount_vnd, 0, ',', '.')."\u{00A0}₫";
    }
}
