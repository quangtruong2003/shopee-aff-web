<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Services\ProfileSecurity;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    public static function maskBankAccountNumber(?string $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));
        if ($trimmed === '') {
            return null;
        }

        $len = strlen($trimmed);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return str_repeat('*', $len - 4).substr($trimmed, -4);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var User $record */
        $record = $this->record;

        return [
            ...$data,
            'bank_account_number' => self::maskBankAccountNumber($record->bank_account_number),
            'bank_account_name' => $record->bank_account_name,
            'custom_cashback_rate' => $record->custom_cashback_rate,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $record */
        if ($record->merged_into_user_id !== null) {
            Notification::make()
                ->title('Tài khoản đã hợp nhất không thể chỉnh sửa.')
                ->body("Tài khoản này đã được hợp nhất vào u{$record->merged_into_user_id} và chỉ được phép xem.")
                ->danger()
                ->send();

            $this->halt();
        }

        // Privilege/money fields are not mass-fillable on User; commit them
        // atomically alongside standard profile attributes in a single save.
        $privileged = collect(['is_admin', 'custom_cashback_rate', 'withdrawal_locked'])
            ->mapWithKeys(fn (string $key): array => [$key => $data[$key] ?? null])
            ->all();

        $fillable = array_diff_key($data, $privileged);

        $originalEmail = strtolower(trim((string) ($record->getOriginal('email') ?? '')));
        $newEmail = array_key_exists('email', $fillable)
            ? strtolower(trim((string) ($fillable['email'] ?? '')))
            : $originalEmail;
        $emailChanged = $newEmail !== $originalEmail;

        DB::transaction(function () use ($record, $fillable, $privileged, $emailChanged): void {
            $record->fill($fillable);
            $record->forceFill($privileged);
            if ($emailChanged) {
                $record->email_verified_at = null;
            }
            $record->save();
        });

        $adminId = Filament::auth()->id() ?? auth('admin')->id() ?? auth()->id();
        Log::notice('admin.user.updated', [
            'admin_id' => $adminId,
            'user_id' => $record->getKey(),
            'email_reset' => $emailChanged,
        ]);

        return $record;
    }

    protected function afterSave(): void
    {
        app(ProfileSecurity::class)->notifyBankChange($this->record);
    }

    protected function getSaveFormAction(): Action
    {
        $isMerged = $this->record instanceof User && $this->record->merged_into_user_id !== null;

        return parent::getSaveFormAction()
            ->disabled($isMerged)
            ->submit(null)
            ->requiresConfirmation()
            ->modalHeading('Lưu thay đổi thành viên?')
            ->modalDescription('Kiểm tra thông tin và quyền truy cập trước khi xác nhận.')
            ->modalSubmitActionLabel('Lưu thay đổi')
            ->action(fn () => $this->save());
    }

    protected function getHeaderActions(): array
    {
        if ($this->record instanceof User && $this->record->merged_into_user_id !== null) {
            return [];
        }

        return [
            UserResource::makeAdjustWalletAction(),
        ];
    }
}
