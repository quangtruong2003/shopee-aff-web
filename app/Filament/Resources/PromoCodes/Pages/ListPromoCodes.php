<?php

namespace App\Filament\Resources\PromoCodes\Pages;

use App\Filament\Resources\Pages\AdminListRecords;
use App\Filament\Resources\PromoCodes\PromoCodeResource;
use Filament\Actions\CreateAction;

class ListPromoCodes extends AdminListRecords
{
    protected static string $resource = PromoCodeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Tạo mã')
                ->extraAttributes(['aria-label' => 'Tạo mã khuyến mãi'], merge: true),
        ];
    }
}
