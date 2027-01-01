<?php

namespace App\Filament\Resources\FlashCampaigns\Pages;

use App\Filament\Resources\FlashCampaigns\FlashCampaignResource;
use App\Filament\Resources\Pages\AdminListRecords;
use Filament\Actions\CreateAction;

class ListFlashCampaigns extends AdminListRecords
{
    protected static string $resource = FlashCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Tạo mới')
                ->extraAttributes(['aria-label' => 'Tạo mới chiến dịch Giờ vàng'], merge: true),
        ];
    }
}
