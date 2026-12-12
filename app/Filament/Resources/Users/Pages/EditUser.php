<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Services\ProfileSecurity;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, ...$this->record->only(['bank_account_number', 'bank_account_name'])];
    }

    protected function afterSave(): void
    {
        app(ProfileSecurity::class)->notifyBankChange($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            UserResource::makeAdjustWalletAction(),
        ];
    }
}
