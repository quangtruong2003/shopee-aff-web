<?php

namespace App\Filament\Resources\SeoRedirects\Pages;

use App\Filament\Resources\Pages\AdminManageRecords;
use App\Filament\Resources\SeoRedirects\SeoRedirectResource;
use Filament\Actions\CreateAction;

class ManageSeoRedirects extends AdminManageRecords
{
    protected static string $resource = SeoRedirectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
