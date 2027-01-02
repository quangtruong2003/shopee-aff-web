<?php

namespace App\Filament\Resources\Missions\Pages;

use App\Filament\Resources\Missions\MissionResource;
use App\Filament\Resources\Missions\Schemas\MissionForm;
use App\Filament\Resources\Pages\AdminListRecords;
use Filament\Actions\CreateAction;

class ListMissions extends AdminListRecords
{
    protected static string $resource = MissionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Tạo mới')
                ->extraAttributes(static fn (): array => ['aria-label' => 'Tạo mới nhiệm vụ'] + MissionForm::loadingRegion('create')->navigationAttributes(), merge: true),
        ];
    }
}
