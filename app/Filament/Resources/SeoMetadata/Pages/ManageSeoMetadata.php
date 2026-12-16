<?php

namespace App\Filament\Resources\SeoMetadata\Pages;

use App\Filament\Resources\Pages\AdminManageRecords;
use App\Filament\Resources\SeoMetadata\SeoMetadataResource;
use Filament\Actions\CreateAction;

class ManageSeoMetadata extends AdminManageRecords
{
    protected static string $resource = SeoMetadataResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
