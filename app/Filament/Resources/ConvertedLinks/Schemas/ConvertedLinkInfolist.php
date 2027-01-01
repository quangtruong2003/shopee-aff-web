<?php

namespace App\Filament\Resources\ConvertedLinks\Schemas;

use App\Filament\Resources\Users\UserResource;
use App\Models\ConvertedLink;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;

class ConvertedLinkInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Tổng quan')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        Grid::make(['default' => 1, 'lg' => 2])
                            ->columnSpanFull()
                            ->schema([
                                TextEntry::make('short_code')
                                    ->label('Link rút gọn nội bộ (/go)')
                                    ->formatStateUsing(fn (?string $state, ConvertedLink $record): ?string => $record->shortUrl())
                                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                                    ->iconPosition(IconPosition::After)
                                    ->copyable()
                                    ->placeholder('—'),
                                TextEntry::make('affiliate_link')
                                    ->label('Link Affiliate hoàn tiền')
                                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                                    ->iconPosition(IconPosition::After)
                                    ->copyable()
                                    ->placeholder('—'),
                            ]),
                        TextEntry::make('user.name')
                            ->label('Thành viên')
                            ->formatStateUsing(fn (?string $state, ConvertedLink $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : 'Khách vãng lai')
                            ->url(fn (ConvertedLink $record): ?string => self::resolveUserUrl($record))
                            ->color(fn (ConvertedLink $record): ?string => self::resolveUserUrl($record) !== null ? 'primary' : null)
                            ->icon(fn (ConvertedLink $record): ?Heroicon => self::resolveUserUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                            ->placeholder('Khách vãng lai'),
                        TextEntry::make('source')
                            ->label('Nguồn')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => $state === ConvertedLink::SOURCE_TELEGRAM ? 'Telegram' : 'Web')
                            ->color(fn (?string $state): string => $state === ConvertedLink::SOURCE_TELEGRAM ? 'success' : 'info'),
                        TextEntry::make('shortlink_provider')
                            ->label('Phương thức tạo link')
                            ->badge()
                            ->getStateUsing(static fn (ConvertedLink $record): string => $record->shortlinkProviderLabel())
                            ->color(static fn (ConvertedLink $record): string => $record->shortlinkProviderColor()),
                        TextEntry::make('cashback_rate_snapshot')
                            ->label('Tỷ lệ hoàn đã khóa')
                            ->formatStateUsing(fn (?int $state): string => $state !== null ? "{$state}%" : '—')
                            ->placeholder('—'),
                        TextEntry::make('affiliateAccount.name')
                            ->label('Tài khoản Affiliate')
                            ->placeholder('—'),
                        IconEntry::make('was_short_link')
                            ->label('Đầu vào là link rút gọn')
                            ->boolean(),
                        TextEntry::make('created_at')
                            ->label('Tạo lúc')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('—'),
                        TextEntry::make('updated_at')
                            ->label('Cập nhật lúc')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('—'),
                    ]),

                Section::make('Thông số Shopee')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('country')
                            ->label('Quốc gia')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => filled($state) ? strtoupper($state) : '—'),
                        TextEntry::make('shop_id')
                            ->label('Mã gian hàng (Shop ID)')
                            ->placeholder('—'),
                        TextEntry::make('item_id')
                            ->label('Mã sản phẩm (Item ID)')
                            ->placeholder('—'),
                        TextEntry::make('affiliate_id')
                            ->label('Shopee Affiliate ID')
                            ->placeholder('—'),
                        TextEntry::make('sub_id')
                            ->label('Nhãn Sub ID')
                            ->placeholder('—'),
                        TextEntry::make('ip_address')
                            ->label('Địa chỉ IP')
                            ->placeholder('—'),
                    ]),

                Section::make('Đường dẫn')
                    ->columns(1)
                    ->schema([
                        TextEntry::make('raw_input')
                            ->label('Link đầu vào')
                            ->icon(Heroicon::OutlinedDocumentDuplicate)
                            ->iconPosition(IconPosition::After)
                            ->copyable()
                            ->placeholder('—'),
                        TextEntry::make('clean_landing_url')
                            ->label('Link sản phẩm gốc đã làm sạch')
                            ->icon(Heroicon::OutlinedDocumentDuplicate)
                            ->iconPosition(IconPosition::After)
                            ->copyable()
                            ->placeholder('—'),
                    ]),
            ]);
    }

    private static function resolveUserUrl(ConvertedLink $record): ?string
    {
        if ($record->user === null || ! UserResource::canEdit($record->user)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $record->user_id]);
    }
}
