<?php

namespace App\Filament\Resources\PromoCodes\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Models\User;
use App\Services\AdminAuditLogService;
use Filament\Resources\Pages\CreateRecord;

class CreatePromoCode extends CreateRecord
{
    protected static string $resource = PromoCodeResource::class;

    protected static ?string $title = 'Tạo mã khuyến mãi';

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = AdminStepUp::confirmFormOperation($data);
        $data['created_by'] = auth()->id();

        return $data;
    }

    protected function afterCreate(): void
    {
        /** @var User|null $admin */
        $admin = auth()->user();

        app(AdminAuditLogService::class)->record(
            action: 'promo_code.created',
            admin: $admin instanceof User ? $admin : null,
            subject: $this->record,
            oldValues: null,
            newValues: $this->record->only(PromoCodeResource::AUDITED_ATTRIBUTES),
            reason: "Tạo mã khuyến mãi {$this->record->code}",
        );
    }
}
