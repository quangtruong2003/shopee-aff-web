<?php

namespace App\Filament\Resources\VipPlans\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\VipPlans\VipPlanResource;
use App\Models\User;
use App\Services\AdminAuditLogService;
use App\Services\VipService;
use Filament\Resources\Pages\CreateRecord;

class CreateVipPlan extends CreateRecord
{
    protected static string $resource = VipPlanResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return AdminStepUp::confirmFormOperation($data);
    }

    protected function afterCreate(): void
    {
        app(VipService::class)->clearPlansCache();

        /** @var User|null $admin */
        $admin = auth()->user();

        app(AdminAuditLogService::class)->record(
            action: 'vip_plan.created',
            admin: $admin instanceof User ? $admin : null,
            subject: $this->record,
            oldValues: null,
            newValues: $this->record->only(VipPlanResource::AUDITED_ATTRIBUTES),
            reason: "Tạo gói VIP {$this->record->name} ({$this->record->slug})",
        );
    }
}
