<?php

namespace App\Filament\Resources\AffiliateAccounts\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class AffiliateAccountsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('is_active', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label('Tên tài khoản')
                    ->weight('medium')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('affiliate_id')
                    ->label('Shopee Affiliate ID')
                    ->copyable()
                    ->searchable(),
                TextColumn::make('default_sub1')
                    ->label('Sub1 mặc định')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('default_sub2')
                    ->label('Sub2 mặc định')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('default_sub3')
                    ->label('Sub3 mặc định')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),
                IconColumn::make('is_active')
                    ->label('Đang kích hoạt')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Ngày tạo')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Cập nhật lúc')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->emptyStateHeading('Chưa có tài khoản Affiliate nào')
            ->emptyStateDescription('Tạo tài khoản Shopee Affiliate và bật kích hoạt để hệ thống tạo đường dẫn hoàn tiền cho thành viên.')
            ->emptyStateIcon(Heroicon::OutlinedKey)
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
