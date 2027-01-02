<?php

namespace App\Filament\Resources\Articles\Tables;

use App\Filament\Resources\Articles\ArticleResource;
use App\Filament\Resources\Articles\Schemas\ArticleForm;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ArticlesTable
{
    private const LAYOUT_OWNER = 'articles';

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminTableLayout::loadingRegion(
            self::columnDefinitions(),
            toolbar: ['long', 'control', 'control'],
            preferencesKey: self::LAYOUT_OWNER,
            afterActions: true,
        );
    }

    /**
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', toggleable?: bool, hiddenByDefault?: true, column: Closure(string, string): Column}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'title' => [
                'label' => 'Tiêu đề',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->searchable()
                    ->wrap(),
            ],
            'category.name' => [
                'label' => 'Danh mục',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('Chưa phân loại')
                    ->badge()
                    ->color('gray'),
            ],
            'status' => [
                'label' => 'Trạng thái',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'draft' => 'Bản nháp',
                        'in_review' => 'Chờ duyệt',
                        'scheduled' => 'Lên lịch',
                        'published' => 'Đã xuất bản',
                        'archived' => 'Lưu trữ',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'published' => 'success',
                        'scheduled' => 'info',
                        'in_review' => 'warning',
                        'archived' => 'danger',
                        default => 'gray',
                    }),
            ],
            'reviewed' => [
                'label' => 'Đã duyệt',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'icon',
                'column' => static fn (string $name, string $label): IconColumn => IconColumn::make($name)
                    ->label($label)
                    ->boolean(),
            ],
            'published_at' => [
                'label' => 'Xuất bản',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ],
            'updated_at' => [
                'label' => 'Cập nhật',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->searchPlaceholder('Tìm theo tiêu đề bài viết...')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                SelectFilter::make('status')
                    ->label('Trạng thái')
                    ->options([
                        'draft' => 'Bản nháp',
                        'in_review' => 'Chờ duyệt',
                        'scheduled' => 'Lên lịch',
                        'published' => 'Đã xuất bản',
                        'archived' => 'Lưu trữ',
                    ]),
                SelectFilter::make('article_category_id')
                    ->label('Danh mục')
                    ->relationship('category', 'name')
                    ->searchable()
                    ->preload(),
                TernaryFilter::make('reviewed')
                    ->label('Kiểm duyệt nội dung'),
            ])
            ->defaultSort('updated_at', 'desc')
            ->recordActions([
                EditAction::make()
                    ->extraAttributes(static fn (): array => ArticleForm::loadingRegion('edit')->navigationAttributes(), merge: true),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            'Chưa có bài viết nào',
            'Tạo bài hướng dẫn mới hoặc tạo bản nháp từ Trung tâm SEO để xuất bản lên website.',
            Heroicon::OutlinedNewspaper,
            [
                Action::make('createArticle')
                    ->label('Tạo bài viết')
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(fn (): string => ArticleResource::getUrl('create'))
                    ->extraAttributes(static fn (): array => ArticleForm::loadingRegion('create')->navigationAttributes(), merge: true)
                    ->visible(fn (): bool => ArticleResource::canCreate()),
            ],
        );
    }
}
