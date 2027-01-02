<?php

namespace App\Filament\Resources\LegalDocuments\Pages;

use App\Filament\Resources\LegalDocuments\LegalDocumentResource;
use App\Filament\Resources\Pages\AdminManageRecords;
use Filament\Actions\CreateAction;

class ManageLegalDocuments extends AdminManageRecords
{
    protected static string $resource = LegalDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [LegalDocumentResource::draftCreateAction(CreateAction::make())];
    }
}
