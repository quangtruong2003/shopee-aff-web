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

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Privilege/money fields are not mass-fillable on User; Filament's default
        // save uses fill(). Route them through forceFill() here instead.
        $privileged = collect(['is_admin', 'custom_cashback_rate', 'withdrawal_locked'])
            ->mapWithKeys(fn (string $key): array => [$key => $data[$key] ?? null])
            ->all();
        $this->record->forceFill($privileged);
        $this->record->save();

        return array_diff_key($data, $privileged);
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
