<?php

namespace App\Filament\Resources\ArticleCategories\Pages;

use App\Filament\Resources\ArticleCategories\ArticleCategoryResource;
use App\Filament\Resources\Pages\AdminManageRecords;
use Filament\Actions\CreateAction;

class ManageArticleCategories extends AdminManageRecords
{
    protected static string $resource = ArticleCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Tạo danh mục')
                ->extraAttributes(['x-on:click.capture' => 'if ($event.detail > 0) $el.focus({ preventScroll: true })'], merge: true)
                ->extraModalWindowAttributes(['class' => 'admin-category-action-modal'], merge: true),
        ];
    }
}
