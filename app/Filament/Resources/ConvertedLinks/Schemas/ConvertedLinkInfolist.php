<?php

namespace App\Filament\Resources\ConvertedLinks\Schemas;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Models\ConvertedLink;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;

class ConvertedLinkInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return self::layout()->apply($schema);
    }

    /** Attach only to the already authorized native ViewAction href. */
    public static function loadingRegion(): AdminLoadingRegion
    {
        return self::layout()->loadingRegion('detail');
    }

    private static function layout(): AdminResourceLayout
    {
        $full = Tracks::fixed('full');
        $three = Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 3]);

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Tổng quan',
                    description: null,
                    columns: $three,
                    span: $full,
                    children: [
                        Node::grid(
                            columns: Tracks::fixed(['default' => 1, 'lg' => 2]),
                            span: $full,
                            children: [
                                Node::entry(
                                    kind: 'copy',
                                    label: 'Link rút gọn nội bộ (/go)',
                                    make: static fn (string $label): TextEntry => TextEntry::make('short_code')->label($label)
                                        ->formatStateUsing(fn (?string $state, ConvertedLink $record): ?string => $record->shortUrl())
                                        ->icon(Heroicon::OutlinedDocumentDuplicate)
                                        ->iconPosition(IconPosition::After)
                                        ->copyable()
                                        ->placeholder('—'),
                                ),
                                Node::entry(
                                    kind: 'copy',
                                    label: 'Link Affiliate hoàn tiền',
                                    make: static fn (string $label): TextEntry => TextEntry::make('affiliate_link')->label($label)
                                        ->icon(Heroicon::OutlinedDocumentDuplicate)
                                        ->iconPosition(IconPosition::After)
                                        ->copyable()
                                        ->placeholder('—'),
                                ),
                            ],
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thành viên',
                            make: static fn (string $label): TextEntry => TextEntry::make('user.name')->label($label)
                                ->formatStateUsing(fn (?string $state, ConvertedLink $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : 'Khách vãng lai')
                                ->url(fn (ConvertedLink $record): ?string => self::resolveUserUrl($record))
                                ->color(fn (ConvertedLink $record): ?string => self::resolveUserUrl($record) !== null ? 'primary' : null)
                                ->icon(fn (ConvertedLink $record): ?Heroicon => self::resolveUserUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                                ->placeholder('Khách vãng lai'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Nguồn',
                            make: static fn (string $label): TextEntry => TextEntry::make('source')->label($label)
                                ->badge()
                                ->formatStateUsing(fn (?string $state): string => $state === ConvertedLink::SOURCE_TELEGRAM ? 'Telegram' : 'Web')
                                ->color(fn (?string $state): string => $state === ConvertedLink::SOURCE_TELEGRAM ? 'success' : 'info'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Phương thức tạo link',
                            make: static fn (string $label): TextEntry => TextEntry::make('shortlink_provider')->label($label)
                                ->badge()
                                ->getStateUsing(static fn (ConvertedLink $record): string => $record->shortlinkProviderLabel())
                                ->color(static fn (ConvertedLink $record): string => $record->shortlinkProviderColor()),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tỷ lệ hoàn đã khóa',
                            make: static fn (string $label): TextEntry => TextEntry::make('cashback_rate_snapshot')->label($label)
                                ->formatStateUsing(fn (?int $state): string => $state !== null ? "{$state}%" : '—')
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tài khoản Affiliate',
                            make: static fn (string $label): TextEntry => TextEntry::make('affiliateAccount.name')->label($label)
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'icon',
                            label: 'Đầu vào là link rút gọn',
                            make: static fn (string $label): IconEntry => IconEntry::make('was_short_link')->label($label)->boolean(),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tạo lúc',
                            make: static fn (string $label): TextEntry => TextEntry::make('created_at')->label($label)
                                ->dateTime('d/m/Y H:i:s')
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Cập nhật lúc',
                            make: static fn (string $label): TextEntry => TextEntry::make('updated_at')->label($label)
                                ->dateTime('d/m/Y H:i:s')
                                ->placeholder('—'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Thông số Shopee',
                    description: null,
                    columns: $three,
                    children: [
                        Node::entry(
                            kind: 'badge',
                            label: 'Quốc gia',
                            make: static fn (string $label): TextEntry => TextEntry::make('country')->label($label)
                                ->badge()
                                ->formatStateUsing(fn (?string $state): string => filled($state) ? strtoupper($state) : '—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Mã gian hàng (Shop ID)',
                            make: static fn (string $label): TextEntry => TextEntry::make('shop_id')->label($label)->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Mã sản phẩm (Item ID)',
                            make: static fn (string $label): TextEntry => TextEntry::make('item_id')->label($label)->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Shopee Affiliate ID',
                            make: static fn (string $label): TextEntry => TextEntry::make('affiliate_id')->label($label)->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Nhãn Sub ID',
                            make: static fn (string $label): TextEntry => TextEntry::make('sub_id')->label($label)->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Địa chỉ IP',
                            make: static fn (string $label): TextEntry => TextEntry::make('ip_address')->label($label)->placeholder('—'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Đường dẫn',
                    description: null,
                    columns: Tracks::fixed(1),
                    children: [
                        Node::entry(
                            kind: 'copy',
                            label: 'Link đầu vào',
                            make: static fn (string $label): TextEntry => TextEntry::make('raw_input')->label($label)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'copy',
                            label: 'Link sản phẩm gốc đã làm sạch',
                            make: static fn (string $label): TextEntry => TextEntry::make('clean_landing_url')->label($label)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->placeholder('—'),
                        ),
                    ],
                ),
            ],
        );
    }

    private static function resolveUserUrl(ConvertedLink $record): ?string
    {
        if ($record->user === null || ! UserResource::canEdit($record->user)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $record->user_id]);
    }
}
