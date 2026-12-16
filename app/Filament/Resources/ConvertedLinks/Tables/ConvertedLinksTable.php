<?php

namespace App\Filament\Resources\ConvertedLinks\Tables;

use App\Filament\Support\AdminTable;
use App\Models\ConvertedLink;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ConvertedLinksTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('created_at', 'desc')
            ->searchPlaceholder('Tìm mã sản phẩm, tên sản phẩm, thành viên hoặc Sub ID...')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Thời gian')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label('Thành viên')
                    ->formatStateUsing(fn (?string $state, ConvertedLink $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : 'Khách vãng lai')
                    ->placeholder('Khách vãng lai')
                    ->searchable(),
                TextColumn::make('source')
                    ->label('Nguồn')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        ConvertedLink::SOURCE_TELEGRAM => 'Telegram',
                        default => 'Web',
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        ConvertedLink::SOURCE_TELEGRAM => 'success',
                        default => 'info',
                    }),
                TextColumn::make('cashback_rate_snapshot')
                    ->label('Tỷ lệ khóa')
                    ->formatStateUsing(fn (?int $state): string => $state !== null ? "{$state}%" : '—')
                    ->placeholder('—')
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('country')
                    ->label('Quốc gia')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('shop_id')
                    ->label('Mã gian hàng')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('item_id')
                    ->label('Mã sản phẩm')
                    ->searchable(),
                TextColumn::make('product_name')
                    ->label('Sản phẩm')
                    ->limit(36)
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('category_name')
                    ->label('Danh mục')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_xtra')
                    ->label('Shopee Xtra')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sub_id')
                    ->label('Sub ID')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('affiliate_id')
                    ->label('Affiliate ID')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('affiliate_link')
                    ->label('Link Affiliate')
                    ->limit(36)
                    ->copyable()
                    ->copyMessage('Đã sao chép link affiliate'),
                IconColumn::make('was_short_link')
                    ->label('Link rút gọn')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ip_address')
                    ->label('Địa chỉ IP')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('source')
                    ->label('Nguồn đổi link')
                    ->options([
                        ConvertedLink::SOURCE_WEB => 'Web',
                        ConvertedLink::SOURCE_TELEGRAM => 'Telegram',
                    ]),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            'Chưa có lịch sử đổi link nào',
            'Các liên kết Shopee được thành viên chuyển đổi trên Website hoặc Telegram sẽ hiển thị tại đây.',
            Heroicon::OutlinedLink,
        );
    }
}
