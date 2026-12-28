<?php

namespace App\Filament\Resources\FlashCampaigns\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\FlashCampaigns\FlashCampaignResource;
use App\Models\User;
use App\Services\AdminAuditLogService;
use App\Services\PromoFlashService;
use Filament\Resources\Pages\EditRecord;

class EditFlashCampaign extends EditRecord
{
    protected static string $resource = FlashCampaignResource::class;

    /**
     * @var array<string, mixed>
     */
    private array $previousValues = [];

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = AdminStepUp::confirmFormOperation($data);
        $this->previousValues = $this->record->only(FlashCampaignResource::AUDITED_ATTRIBUTES);

        return $data;
    }

    protected function afterSave(): void
    {
        app(PromoFlashService::class)->clearFlashCache();

        /** @var User|null $admin */
        $admin = auth()->user();

        app(AdminAuditLogService::class)->record(
            action: 'flash_campaign.updated',
            admin: $admin instanceof User ? $admin : null,
            subject: $this->record,
            oldValues: $this->previousValues,
            newValues: $this->record->only(FlashCampaignResource::AUDITED_ATTRIBUTES),
            reason: "Cập nhật chiến dịch Flash Boost {$this->record->title} ({$this->record->slug})",
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            FlashCampaignResource::makeDeleteAction(),
        ];
    }
}
