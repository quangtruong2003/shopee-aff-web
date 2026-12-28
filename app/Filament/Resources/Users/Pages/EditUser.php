<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\UserResource;
use App\Models\AppSetting;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Services\AdminAuditLogService;
use App\Services\AdminNavigationBadgeService;
use App\Services\ProfileSecurity;
use App\Services\ReferralFraudService;
use App\Services\ReferralService;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [
            ...$data,
            ...$this->record->only(['bank_account_number', 'bank_account_name', 'custom_cashback_rate']),
            'referral_tier' => (string) ($this->record->referral_tier ?: ReferralCommission::TIER_BRONZE),
            'referral_frozen' => (bool) $this->record->referral_frozen,
            'referral_moderation_reason' => '',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $record */
        $oldTier = (string) ($record->referral_tier ?: ReferralCommission::TIER_BRONZE);
        $oldFrozen = (bool) $record->referral_frozen;

        $oldAudited = [
            'is_admin' => (bool) $record->is_admin,
            'custom_cashback_rate' => $record->custom_cashback_rate !== null ? (int) $record->custom_cashback_rate : null,
            'withdrawal_locked' => (bool) $record->withdrawal_locked,
            'bank_code' => filled($record->bank_code) ? (string) $record->bank_code : null,
            'bank_account_number' => self::safeDecryptedAttribute($record, 'bank_account_number'),
            'bank_account_name' => self::safeDecryptedAttribute($record, 'bank_account_name'),
        ];

        $newTier = strtolower(trim((string) ($data['referral_tier'] ?? $oldTier)));
        $newFrozen = (bool) ($data['referral_frozen'] ?? $oldFrozen);
        $moderationReason = trim((string) ($data['referral_moderation_reason'] ?? ''));
        $wasAdmin = (bool) $record->is_admin;
        $willBeAdmin = array_key_exists('is_admin', $data) ? (bool) $data['is_admin'] : $wasAdmin;
        $confirmationPassword = array_key_exists('confirmation_password', $data)
            ? (string) ($data['confirmation_password'] ?? '')
            : null;

        /** @var User|null $admin */
        $admin = auth('admin')->user() ?? auth()->user();
        abort_unless($admin instanceof User && $admin->is_admin, 403);

        if ($wasAdmin !== $willBeAdmin) {
            AdminStepUp::confirmOperation($admin, $confirmationPassword);
        }

        // Privilege/money/referral fields are not mass-fillable on User; commit them
        // atomically alongside standard profile attributes and audited service calls.
        $privileged = [];

        if (array_key_exists('is_admin', $data)) {
            $privileged['is_admin'] = $willBeAdmin;
        }

        if (array_key_exists('withdrawal_locked', $data)) {
            $privileged['withdrawal_locked'] = (bool) $data['withdrawal_locked'];
        }

        if (array_key_exists('custom_cashback_rate', $data)) {
            $rawCustomRate = $data['custom_cashback_rate'];
            $normalizedCustomRate = ($rawCustomRate === '' || $rawCustomRate === null) ? null : (int) $rawCustomRate;

            if ($normalizedCustomRate !== null) {
                $settings = AppSetting::current();
                $minMargin = $settings->effectiveMinPlatformMarginPercent();
                $maxAllowedRate = UserForm::maxAllowedCustomCashbackRate($settings);

                if ($normalizedCustomRate < 0 || $normalizedCustomRate > $maxAllowedRate) {
                    throw ValidationException::withMessages([
                        'data.custom_cashback_rate' => "Tỷ lệ hoàn tiền riêng VIP không được vượt quá {$maxAllowedRate}% (biên lợi nhuận nền tảng tối thiểu là {$minMargin}%).",
                    ]);
                }
            }

            $privileged['custom_cashback_rate'] = $normalizedCustomRate;
        }

        $fillable = array_diff_key($data, [
            'is_admin' => true,
            'custom_cashback_rate' => true,
            'withdrawal_locked' => true,
            'referral_tier' => true,
            'referral_frozen' => true,
            'referral_moderation_reason' => true,
            'confirmation_password' => true,
        ]);

        $bankCollisionDetected = false;

        DB::transaction(function () use (
            $record,
            $fillable,
            $privileged,
            $oldAudited,
            $oldTier,
            $newTier,
            $oldFrozen,
            $newFrozen,
            $moderationReason,
            $admin,
            $wasAdmin,
            $willBeAdmin,
            &$bankCollisionDetected,
        ): void {
            if ($wasAdmin && ! $willBeAdmin) {
                // Lock every active admin row in a stable order so concurrent demotions serialize.
                $otherAdminExists = User::query()
                    ->where('is_admin', true)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id')
                    ->contains(static fn (mixed $id): bool => (int) $id !== (int) $record->getKey());

                if (! $otherAdminExists) {
                    throw ValidationException::withMessages([
                        'data.is_admin' => 'Không thể hạ quyền quản trị viên cuối cùng. Hãy cấp quyền cho một tài khoản khác trước.',
                    ]);
                }
            }

            $record->fill($fillable);
            $record->forceFill($privileged);
            $record->save();

            $newAudited = [
                'is_admin' => (bool) $record->is_admin,
                'custom_cashback_rate' => $record->custom_cashback_rate !== null ? (int) $record->custom_cashback_rate : null,
                'withdrawal_locked' => (bool) $record->withdrawal_locked,
                'bank_code' => filled($record->bank_code) ? (string) $record->bank_code : null,
                'bank_account_number' => self::safeDecryptedAttribute($record, 'bank_account_number'),
                'bank_account_name' => self::safeDecryptedAttribute($record, 'bank_account_name'),
            ];

            $changedOld = [];
            $changedNew = [];

            foreach ($oldAudited as $key => $oldValue) {
                if ($oldValue !== $newAudited[$key]) {
                    $changedOld[$key] = $oldValue;
                    $changedNew[$key] = $newAudited[$key];
                }
            }

            $bankChanged = array_key_exists('bank_code', $changedNew)
                || array_key_exists('bank_account_number', $changedNew)
                || array_key_exists('bank_account_name', $changedNew);

            if ($changedNew !== []) {
                app(AdminAuditLogService::class)->record(
                    action: 'user.updated',
                    admin: $admin instanceof User ? $admin : null,
                    subject: $record,
                    oldValues: $changedOld,
                    newValues: $changedNew,
                    reason: $moderationReason !== ''
                        ? $moderationReason
                        : 'Quản trị viên cập nhật thông tin nhạy cảm / phân quyền thành viên',
                );
            }

            if ($bankChanged) {
                $bankCollisionDetected = app(ReferralFraudService::class)->checkBankCollisionForUser($record);
            }

            if ($admin instanceof User && $admin->is_admin) {
                $referralService = app(ReferralService::class);

                if ($newTier !== $oldTier) {
                    $tierReason = $moderationReason !== ''
                        ? $moderationReason
                        : 'Quản trị viên cập nhật hạng cộng tác viên trên hồ sơ thành viên';

                    $referralService->overrideUserTier($record, $newTier, $admin, $tierReason);
                }

                if ($newFrozen !== $oldFrozen) {
                    $freezeReason = $moderationReason !== ''
                        ? $moderationReason
                        : ($newFrozen
                            ? 'Quản trị viên đóng băng hoa hồng giới thiệu trên hồ sơ thành viên'
                            : 'Quản trị viên mở băng hoa hồng giới thiệu trên hồ sơ thành viên');

                    $referralService->setReferrerFrozen($record, $newFrozen, $admin, $freezeReason);
                }
            }
        });

        if ($bankCollisionDetected) {
            AdminNavigationBadgeService::flush();
        }

        $record->refresh();

        Log::notice('admin.user.updated', ['admin_id' => $admin?->getKey() ?? auth()->id(), 'user_id' => $record->getKey()]);

        return $record;
    }

    private static function safeDecryptedAttribute(User $record, string $attribute): ?string
    {
        try {
            $value = $record->getAttribute($attribute);

            return is_string($value) && trim($value) !== '' ? $value : null;
        } catch (DecryptException) {
            return null;
        }
    }

    protected function afterSave(): void
    {
        app(ProfileSecurity::class)->notifyBankChange($this->record);

        if (is_array($this->data)) {
            $this->data['referral_moderation_reason'] = '';
            $this->data['confirmation_password'] = null;
        }
    }

    public function requestSave(): void
    {
        $this->authorizeAccess();
        $this->form->validate();
        $this->mountAction('confirmSaveUser');
    }

    public function confirmSaveUserAction(): Action
    {
        return Action::make('confirmSaveUser')
            ->requiresConfirmation()
            ->modalHeading('Lưu thay đổi thành viên?')
            ->modalDescription('Kiểm tra thông tin và quyền truy cập trước khi xác nhận.')
            ->modalSubmitActionLabel('Lưu thay đổi')
            ->action(fn () => $this->save());
    }

    protected function getSubmitFormLivewireMethodName(): string
    {
        return 'requestSave';
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->submit(null)
            ->action('requestSave');
    }

    protected function getHeaderActions(): array
    {
        return [
            UserResource::makeAdjustWalletAction(),
        ];
    }
}
