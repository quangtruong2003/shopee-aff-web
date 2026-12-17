<?php

namespace App\Filament\Resources\VipPlans\Pages;

use App\Filament\Resources\Pages\AdminListRecords;
use App\Filament\Resources\VipPlans\VipPlanResource;
use Filament\Actions\CreateAction;

class ListVipPlans extends AdminListRecords
{
    protected static string $resource = VipPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
