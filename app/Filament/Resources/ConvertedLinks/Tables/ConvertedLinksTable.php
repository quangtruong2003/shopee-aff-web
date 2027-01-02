<?php

namespace App\Filament\Resources\ConvertedLinks\Tables;

use App\Exceptions\ShopeeLinkException;
use App\Filament\Resources\ConvertedLinks\Schemas\ConvertedLinkInfolist;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\ConvertedLink;
use App\Services\ManualShortlinkService;
use App\Services\ShopeeAffiliateService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\RateLimiter;

class ConvertedLinksTable
{
    private const LAYOUT_OWNER = 'converted-links';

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
            'affiliate_link' => [
                'label' => 'Link Affiliate',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'copy',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->limit(36)
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->copyableState(fn (ConvertedLink $record): ?string => $record->affiliate_link)
                    ->disabledClick()
                    ->copyMessage('Đã sao chép link affiliate'),
            ],
            'short_link_type' => [
                'label' => 'Loại link ngắn',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->getStateUsing(static function (ConvertedLink $record): string {
                        if ($record->hasExternalShortLink()) {
                            return 'Chính thức s.shopee.vn';
                        }

                        if ($record->shortUrl() !== null) {
                            return 'Nội bộ /go';
                        }

                        return 'Link an_redir';
                    })
                    ->color(static function (ConvertedLink $record): string {
                        if ($record->hasExternalShortLink()) {
                            return 'success';
                        }

                        if ($record->shortUrl() !== null) {
                            return 'info';
                        }

                        return 'gray';
                    })
                    ->icon(static function (ConvertedLink $record): Heroicon {
                        if ($record->hasExternalShortLink()) {
                            return Heroicon::OutlinedCheckBadge;
                        }

                        return Heroicon::OutlinedLink;
                    })
                    ->description(static fn (ConvertedLink $record): ?string => $record->short_code ? '/go/'.$record->short_code : null),
            ],
            'shortlink_provider' => [
                'label' => 'Phương thức',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->getStateUsing(static fn (ConvertedLink $record): string => $record->shortlinkProviderLabel())
                    ->color(static fn (ConvertedLink $record): string => $record->shortlinkProviderColor()),
            ],
            'product_name' => [
                'label' => 'Sản phẩm',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->limit(36)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'item_id' => [
                'label' => 'Mã sản phẩm',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->searchable(),
            ],
            'user.name' => [
                'label' => 'Thành viên',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (?string $state, ConvertedLink $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : 'Khách vãng lai')
                    ->placeholder('Khách vãng lai')
                    ->searchable(),
            ],
            'created_at' => [
                'label' => 'Thời gian',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
            'source' => [
                'label' => 'Nguồn',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        ConvertedLink::SOURCE_TELEGRAM => 'Telegram',
                        default => 'Web',
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        ConvertedLink::SOURCE_TELEGRAM => 'success',
                        default => 'info',
                    }),
            ],
            'cashback_rate_snapshot' => [
                'label' => 'Tỷ lệ khóa',
                'width' => 'short',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (?int $state): string => $state !== null ? "{$state}%" : '—')
                    ->placeholder('—'),
            ],
            'country' => [
                'label' => 'Quốc gia',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->searchable(),
            ],
            'shop_id' => [
                'label' => 'Mã gian hàng',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->searchable(),
            ],
            'category_name' => [
                'label' => 'Danh mục',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('—'),
            ],
            'is_xtra' => [
                'label' => 'Shopee Xtra',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'icon',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): IconColumn => IconColumn::make($name)
                    ->label($label)
                    ->boolean(),
            ],
            'sub_id' => [
                'label' => 'Sub ID',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'affiliate_id' => [
                'label' => 'Affiliate ID',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->searchable(),
            ],
            'was_short_link' => [
                'label' => 'Link rút gọn',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'icon',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): IconColumn => IconColumn::make($name)
                    ->label($label)
                    ->boolean(),
            ],
            'ip_address' => [
                'label' => 'Địa chỉ IP',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('created_at', 'desc')
            ->extraRecordLinkAttributes(static fn (): array => ConvertedLinkInfolist::loadingRegion()->navigationAttributes(), merge: true)
            ->searchPlaceholder('Tìm link…')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                SelectFilter::make('source')
                    ->label('Nguồn đổi link')
                    ->options([
                        ConvertedLink::SOURCE_WEB => 'Web',
                        ConvertedLink::SOURCE_TELEGRAM => 'Telegram',
                    ]),
                SelectFilter::make('shortlink_provider')
                    ->label('Phương thức tạo link')
                    ->options(ConvertedLink::shortlinkProviderOptions()),
            ])
            ->recordActions([
                self::makeAssignOfficialShortLinkAction(),
                ViewAction::make()
                    ->label('Chi tiết link')
                    ->extraAttributes(static fn (): array => ConvertedLinkInfolist::loadingRegion()->navigationAttributes(), merge: true),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            'Chưa có lịch sử đổi link nào',
            'Các liên kết Shopee được thành viên chuyển đổi trên Website hoặc Telegram sẽ hiển thị tại đây.',
            Heroicon::OutlinedLink,
        );
    }

    private static function makeAssignOfficialShortLinkAction(): Action
    {
        return Action::make('assignOfficialShortLink')
            ->label('Gán link s.shopee.vn')
            ->icon(Heroicon::OutlinedLink)
            ->color('primary')
            ->visible(static fn (ConvertedLink $record): bool => (bool) auth('admin')->user()?->is_admin
                && strtolower(trim((string) $record->country)) === 'vn'
                && ! $record->hasExternalShortLink())
            ->modalHeading(static fn (ConvertedLink $record): string => "Gán link s.shopee.vn cho bản ghi #{$record->id}")
            ->modalDescription('Sao chép chính xác thông số bên dưới vào trang Shopee Affiliate Custom Link trên Chrome chính chủ, sau đó dán link https://s.shopee.vn/... vừa tạo để hệ thống xác minh và cập nhật.')
            ->modalWidth('2xl')
            ->modalSubmitActionLabel('Xác minh & Lưu')
            ->fillForm(static function (ConvertedLink $record): array {
                try {
                    $prepared = app(ManualShortlinkService::class)->prepareForRecord($record);
                    $cleanUrl = $prepared['clean_landing_url'];
                    $affiliateId = $prepared['affiliate_id'];
                    $subIds = $prepared['sub_ids'];
                } catch (ShopeeLinkException) {
                    $parsedSubs = ShopeeAffiliateService::parseSubIds($record->sub_id);
                    $cleanUrl = (string) $record->clean_landing_url;
                    $affiliateId = (string) $record->affiliate_id;
                    $subIds = [
                        (string) ($parsedSubs['sub1'] ?? ''),
                        (string) ($parsedSubs['sub2'] ?? ''),
                        (string) ($parsedSubs['sub3'] ?? ''),
                        (string) ($parsedSubs['sub4'] ?? ''),
                        (string) ($parsedSubs['sub5'] ?? ''),
                    ];
                }

                return [
                    'preview_clean_landing_url' => $cleanUrl,
                    'preview_affiliate_id' => $affiliateId,
                    'preview_sub_1' => $subIds[0] ?? '',
                    'preview_sub_2' => $subIds[1] ?? '',
                    'preview_sub_3' => $subIds[2] ?? '',
                    'preview_sub_4' => $subIds[3] ?? '',
                    'preview_sub_5' => $subIds[4] ?? '',
                    'pasted_short_link' => '',
                ];
            })
            ->schema(static function (ConvertedLink $record): array {
                $parsedSubs = ShopeeAffiliateService::parseSubIds($record->sub_id);

                $subFields = [];
                foreach (range(1, 5) as $slot) {
                    $val = (string) ($parsedSubs['sub'.$slot] ?? '');
                    $subFields[] = TextInput::make('preview_sub_'.$slot)
                        ->label("Sub ID {$slot}")
                        ->placeholder('(để trống)')
                        ->readOnly()
                        ->dehydrated(false)
                        ->copyable(
                            condition: $val !== '',
                            copyMessage: "Đã sao chép Sub ID {$slot}",
                        );
                }

                return [
                    Section::make('Thông số đã khóa của bản ghi gốc')
                        ->description('Giữ nguyên các ô Sub ID trống ở giữa để đảm bảo đúng 5 vị trí tracking trên Shopee.')
                        ->schema([
                            TextEntry::make('custom_link_portal')
                                ->label('Trang tạo link chính chủ trên Shopee')
                                ->state('Mở Shopee Affiliate Custom Link (Chrome chính chủ)')
                                ->url(ManualShortlinkService::CUSTOM_LINK_URL, shouldOpenInNewTab: true)
                                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                                ->color('primary'),
                            TextInput::make('preview_clean_landing_url')
                                ->label('Link sản phẩm sạch')
                                ->readOnly()
                                ->dehydrated(false)
                                ->copyable(copyMessage: 'Đã sao chép link sản phẩm sạch'),
                            TextInput::make('preview_affiliate_id')
                                ->label('Affiliate ID đang khóa')
                                ->readOnly()
                                ->dehydrated(false)
                                ->copyable(copyMessage: 'Đã sao chép Affiliate ID'),
                            Grid::make(['default' => 1, 'sm' => 5])
                                ->schema($subFields),
                        ]),
                    TextInput::make('pasted_short_link')
                        ->label('Link ngắn chính thức s.shopee.vn')
                        ->placeholder('https://s.shopee.vn/...')
                        ->required()
                        ->maxLength(500)
                        ->helperText('Hệ thống sẽ kiểm tra chuyển hướng thực tế (Affiliate ID, 5 vị trí Sub ID và đích sản phẩm) trước khi lưu. Link /go hiện tại sẽ giữ nguyên mã và chuyển hướng sang link mới.'),
                ];
            })
            ->action(static function (ConvertedLink $record, array $data, Action $action): void {
                abort_unless((bool) auth('admin')->user()?->is_admin, 403);

                $rateLimitKey = 'shopee.manual_shortlink.assign:'.((string) (auth('admin')->id() ?? 'guest'));
                if (RateLimiter::tooManyAttempts($rateLimitKey, 20)) {
                    $seconds = RateLimiter::availableIn($rateLimitKey);
                    Notification::make()
                        ->title('Quá nhiều lần xác minh')
                        ->body("Vui lòng thử lại sau {$seconds} giây.")
                        ->warning()
                        ->send();

                    $action->halt();
                }

                RateLimiter::hit($rateLimitKey, 60);

                $result = app(ManualShortlinkService::class)->assignToRecord(
                    $record,
                    (string) ($data['pasted_short_link'] ?? ''),
                );

                if (! $result['ok']) {
                    Notification::make()
                        ->title('Xác minh link thất bại')
                        ->body((string) ($result['message'] ?? 'Không xác minh được link rút gọn chính thức của Shopee.'))
                        ->danger()
                        ->send();

                    $action->halt();
                }

                $shortLink = (string) $result['short_link'];
                $internalShortUrl = $result['internal_short_url'];
                $body = $internalShortUrl
                    ? "Link chính thức: {$shortLink} · Link /go: {$internalShortUrl}"
                    : "Link chính thức: {$shortLink}";

                Notification::make()
                    ->title('Đã xác minh và gắn link s.shopee.vn')
                    ->body($body)
                    ->success()
                    ->send();
            });
    }
}
