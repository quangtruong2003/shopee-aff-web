<?php

namespace App\Filament\Resources\Articles\Pages;

use App\Filament\Resources\Articles\ArticleResource;
use App\Filament\Resources\Articles\Schemas\ArticleForm;
use App\Filament\Resources\Pages\AdminListRecords;
use Filament\Actions\CreateAction;

class ListArticles extends AdminListRecords
{
    protected static string $resource = ArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->extraAttributes(static fn (): array => ArticleForm::loadingRegion('create')->navigationAttributes(), merge: true),
        ];
    }
}
