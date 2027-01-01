<?php

namespace App\Filament\Resources\VipPlans\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\VipPlans\VipPlanResource;
use App\Models\User;
use App\Services\AdminAuditLogService;
use App\Services\VipService;
use Filament\Resources\Pages\EditRecord;

class EditVipPlan extends EditRecord
{
    protected static string $resource = VipPlanResource::class;

    /**
     * @var array<string, mixed>
     */
    private array $previousValues = [];

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = AdminStepUp::confirmFormOperation($data);
        $this->previousValues = $this->record->only(VipPlanResource::AUDITED_ATTRIBUTES);

        return $data;
    }

    protected function afterSave(): void
    {
        app(VipService::class)->clearPlansCache();

        /** @var User|null $admin */
        $admin = auth()->user();

        app(AdminAuditLogService::class)->record(
            action: 'vip_plan.updated',
            admin: $admin instanceof User ? $admin : null,
            subject: $this->record,
            oldValues: $this->previousValues,
            newValues: $this->record->only(VipPlanResource::AUDITED_ATTRIBUTES),
            reason: "Cập nhật gói VIP {$this->record->name} ({$this->record->slug})",
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            VipPlanResource::makeDeleteAction()->outlined(),
        ];
    }
}
