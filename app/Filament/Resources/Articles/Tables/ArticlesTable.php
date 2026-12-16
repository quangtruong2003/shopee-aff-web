<?php

namespace App\Filament\Resources\Articles\Tables;

use App\Filament\Resources\Articles\ArticleResource;
use App\Filament\Support\AdminTable;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ArticlesTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->searchPlaceholder('Tìm theo tiêu đề bài viết...')
            ->columns([
                TextColumn::make('title')
                    ->label('Tiêu đề')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('category.name')
                    ->label('Danh mục')
                    ->placeholder('Chưa phân loại')
                    ->badge()
                    ->color('gray')
                    ->toggleable(),
                TextColumn::make('status')
                    ->label('Trạng thái')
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
                    })
                    ->sortable(),
                IconColumn::make('reviewed')
                    ->label('Đã duyệt')
                    ->boolean(),
                TextColumn::make('published_at')
                    ->label('Xuất bản')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label('Cập nhật')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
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
            ->recordActions([EditAction::make()]);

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
                    ->visible(fn (): bool => ArticleResource::canCreate()),
            ],
        );
    }
}
