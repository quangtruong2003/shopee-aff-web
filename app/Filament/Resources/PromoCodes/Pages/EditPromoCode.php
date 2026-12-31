<?php

namespace App\Filament\Resources\PromoCodes\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Models\User;
use App\Services\AdminAuditLogService;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditPromoCode extends EditRecord
{
    protected static string $resource = PromoCodeResource::class;

    /**
     * @var array<string, mixed>
     */
    private array $previousValues = [];

    public function getTitle(): string
    {
        return 'Sửa mã khuyến mãi: '.$this->getRecord()->code;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = AdminStepUp::confirmFormOperation($data);
        $this->previousValues = $this->record->only(PromoCodeResource::AUDITED_ATTRIBUTES);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var User|null $admin */
        $admin = auth()->user();

        app(AdminAuditLogService::class)->record(
            action: 'promo_code.updated',
            admin: $admin instanceof User ? $admin : null,
            subject: $this->record,
            oldValues: $this->previousValues,
            newValues: $this->record->only(PromoCodeResource::AUDITED_ATTRIBUTES),
            reason: "Cập nhật mã khuyến mãi {$this->record->code}",
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([PromoCodeResource::makeDeleteAction()])
                ->label('Tùy chọn')
                ->icon(Heroicon::OutlinedEllipsisHorizontal)
                ->color('gray')
                ->button(),
        ];
    }
}
