<?php

namespace App\Filament\Resources\AffiliateAccounts\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\AffiliateAccounts\AffiliateAccountResource;
use App\Models\AffiliateAccount;
use App\Models\User;
use App\Services\AdminAuditLogService;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class EditAffiliateAccount extends EditRecord
{
    protected static string $resource = AffiliateAccountResource::class;

    /**
     * @var array<string, mixed>
     */
    private array $previousValues = [];

    private ?int $previousActiveId = null;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var AffiliateAccount $record */
        $record = $this->record;
        $data = AdminStepUp::confirmFormOperation($data);

        $wasActive = (bool) $record->is_active;
        $willBeActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $wasActive;

        if ($wasActive && ! $willBeActive) {
            $hasOtherActive = AffiliateAccount::query()
                ->where('is_active', true)
                ->whereKeyNot($record->getKey())
                ->exists();

            if (! $hasOtherActive) {
                throw ValidationException::withMessages([
                    'data.is_active' => 'Không thể tắt tài khoản Affiliate đang kích hoạt cuối cùng. Hãy kích hoạt một tài khoản Affiliate khác trước khi tắt tài khoản này.',
                ]);
            }
        }

        $this->previousValues = $record->only(AffiliateAccountResource::AUDITED_ATTRIBUTES);
        $this->previousActiveId = $willBeActive
            ? (int) AffiliateAccount::query()->where('is_active', true)->whereKeyNot($record->getKey())->value('id')
            : null;
        $this->previousActiveId = $this->previousActiveId ?: null;

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var AffiliateAccount $record */
        $record = $this->record;
        /** @var User|null $admin */
        $admin = auth('admin')->user() ?? auth()->user();

        app(AdminAuditLogService::class)->record(
            action: 'affiliate_account.updated',
            admin: $admin instanceof User ? $admin : null,
            subject: $record,
            oldValues: $this->previousValues,
            newValues: $record->only(AffiliateAccountResource::AUDITED_ATTRIBUTES),
            reason: 'Cập nhật tài khoản Affiliate',
        );

        if ($record->is_active && $this->previousActiveId !== null && $this->previousActiveId !== (int) $record->getKey()) {
            $previous = AffiliateAccount::query()->find($this->previousActiveId);
            if ($previous instanceof AffiliateAccount && ! $previous->is_active) {
                app(AdminAuditLogService::class)->record(
                    action: 'affiliate_account.deactivated',
                    admin: $admin instanceof User ? $admin : null,
                    subject: $previous,
                    oldValues: ['is_active' => true],
                    newValues: ['is_active' => false],
                    reason: 'Tự động tắt khi kích hoạt tài khoản Affiliate khác',
                );
            }
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([AffiliateAccountResource::makeDeleteAction()])
                ->label('Tùy chọn tài khoản')
                ->icon(Heroicon::OutlinedEllipsisHorizontal)
                ->color('gray')
                ->button(),
        ];
    }
}
