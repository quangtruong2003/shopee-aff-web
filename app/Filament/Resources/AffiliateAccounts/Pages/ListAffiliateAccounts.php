<?php

namespace App\Filament\Resources\AffiliateAccounts\Pages;

use App\Filament\Resources\AffiliateAccounts\AffiliateAccountResource;
use App\Filament\Resources\Pages\AdminListRecords;
use Filament\Actions\CreateAction;

class ListAffiliateAccounts extends AdminListRecords
{
    protected static string $resource = AffiliateAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
