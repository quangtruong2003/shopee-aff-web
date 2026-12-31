<?php

namespace App\Filament\Resources\FlashCampaigns\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\FlashCampaigns\FlashCampaignResource;
use App\Models\User;
use App\Services\AdminAuditLogService;
use App\Services\PromoFlashService;
use Filament\Resources\Pages\CreateRecord;

class CreateFlashCampaign extends CreateRecord
{
    protected static string $resource = FlashCampaignResource::class;

    protected static ?string $title = 'Tạo chiến dịch Flash Boost';

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = AdminStepUp::confirmFormOperation($data);
        $data['created_by'] = auth()->id();

        return $data;
    }

    protected function afterCreate(): void
    {
        app(PromoFlashService::class)->clearFlashCache();

        /** @var User|null $admin */
        $admin = auth()->user();

        app(AdminAuditLogService::class)->record(
            action: 'flash_campaign.created',
            admin: $admin instanceof User ? $admin : null,
            subject: $this->record,
            oldValues: null,
            newValues: $this->record->only(FlashCampaignResource::AUDITED_ATTRIBUTES),
            reason: "Tạo chiến dịch Flash Boost {$this->record->title} ({$this->record->slug})",
        );
    }
}
