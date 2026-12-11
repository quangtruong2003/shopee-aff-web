<?php

namespace App\Filament\Resources\Articles\Tables;

use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ArticlesTable
{
    public static function configure(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->label('Tiêu đề')->searchable()->wrap(),
            TextColumn::make('status')->label('Trạng thái')->badge()->sortable(),
            IconColumn::make('reviewed')->label('Đã duyệt')->boolean(),
            TextColumn::make('published_at')->label('Xuất bản')->dateTime()->sortable(),
            TextColumn::make('updated_at')->label('Cập nhật')->dateTime()->sortable(),
        ])->defaultSort('updated_at', 'desc')->recordActions([EditAction::make()]);
    }
}
