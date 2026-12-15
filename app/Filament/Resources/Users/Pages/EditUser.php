<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Services\ProfileSecurity;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, ...$this->record->only(['bank_account_number', 'bank_account_name', 'custom_cashback_rate'])];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        // Privilege/money fields are not mass-fillable on User; commit them
        // atomically alongside standard profile attributes in a single save.
        $privileged = collect(['is_admin', 'custom_cashback_rate', 'withdrawal_locked'])
            ->mapWithKeys(fn (string $key): array => [$key => $data[$key] ?? null])
            ->all();

        $fillable = array_diff_key($data, $privileged);

        DB::transaction(function () use ($record, $fillable, $privileged): void {
            $record->fill($fillable);
            $record->forceFill($privileged);
            $record->save();
        });

        Log::notice('admin.user.updated', ['admin_id' => auth()->id(), 'user_id' => $record->getKey()]);

        return $record;
    }

    protected function afterSave(): void
    {
        app(ProfileSecurity::class)->notifyBankChange($this->record);
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->submit(null)
            ->requiresConfirmation()
            ->modalHeading('Lưu thay đổi thành viên?')
            ->modalDescription('Kiểm tra thông tin và quyền truy cập trước khi xác nhận.')
            ->modalSubmitActionLabel('Lưu thay đổi')
            ->action(fn () => $this->save());
    }

    protected function getHeaderActions(): array
    {
        return [
            UserResource::makeAdjustWalletAction(),
        ];
    }
}
