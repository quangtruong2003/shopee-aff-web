<?php

namespace App\Filament\Resources\WalletTransactions\Pages;

use App\Filament\Resources\Pages\AdminListRecords;
use App\Filament\Resources\WalletTransactions\WalletTransactionResource;

class ListWalletTransactions extends AdminListRecords
{
    protected static string $resource = WalletTransactionResource::class;
}
