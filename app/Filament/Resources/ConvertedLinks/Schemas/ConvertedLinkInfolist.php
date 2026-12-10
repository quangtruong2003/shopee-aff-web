<?php

namespace App\Filament\Resources\ConvertedLinks\Schemas;

use App\Models\ConvertedLink;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class ConvertedLinkInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('user.name')
                    ->label('Thành viên')
                    ->formatStateUsing(fn (?string $state, ConvertedLink $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : 'Khách vãng lai')
                    ->placeholder('Khách vãng lai'),
                TextEntry::make('source')
                    ->label('Nguồn')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === ConvertedLink::SOURCE_TELEGRAM ? 'Telegram' : 'Web')
                    ->color(fn (?string $state): string => $state === ConvertedLink::SOURCE_TELEGRAM ? 'success' : 'info'),
                TextEntry::make('cashback_rate_snapshot')
                    ->label('Tỷ lệ hoàn đã khóa')
                    ->formatStateUsing(fn (?int $state): string => $state !== null ? "{$state}%" : '—')
                    ->placeholder('—'),
                TextEntry::make('affiliateAccount.name')
                    ->label('Tài khoản Affiliate')
                    ->placeholder('-'),
                TextEntry::make('affiliate_id')
                    ->label('Affiliate ID'),
                TextEntry::make('country')
                    ->label('Quốc gia')
                    ->badge(),
                TextEntry::make('shop_id')
                    ->label('Shop ID'),
                TextEntry::make('item_id')
                    ->label('Item ID'),
                TextEntry::make('raw_input')
                    ->label('Link đầu vào')
                    ->columnSpanFull(),
                TextEntry::make('clean_landing_url')
                    ->label('Link gốc sạch')
                    ->columnSpanFull(),
                TextEntry::make('affiliate_link')
                    ->label('Link an_redir')
                    ->copyable()
                    ->columnSpanFull(),
                TextEntry::make('sub_id')
                    ->label('Sub ID')
                    ->placeholder('-'),
                IconEntry::make('was_short_link')
                    ->label('Link rút gọn')
                    ->boolean(),
                TextEntry::make('ip_address')
                    ->label('Địa chỉ IP')
                    ->placeholder('-'),
                TextEntry::make('created_at')
                    ->label('Tạo lúc')
                    ->dateTime('d/m/Y H:i:s')
                    ->placeholder('-'),
                TextEntry::make('updated_at')
                    ->label('Cập nhật lúc')
                    ->dateTime('d/m/Y H:i:s')
                    ->placeholder('-'),
            ]);
    }
}
