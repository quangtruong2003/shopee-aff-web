<?php

namespace App\Filament\Resources\ConvertedLinks\Tables;

use App\Exceptions\ShopeeLinkException;
use App\Filament\Support\AdminTable;
use App\Models\ConvertedLink;
use App\Services\ManualShortlinkService;
use App\Services\ShopeeAffiliateService;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\RateLimiter;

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
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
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
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('product_name')
                    ->label('Sản phẩm')
                    ->limit(40)
                    ->placeholder('—')
                    ->description(fn (ConvertedLink $record): string => trim('SP #'.$record->item_id.($record->category_name ? ' · '.$record->category_name : '')))
                    ->searchable(),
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
                TextColumn::make('shortlink_provider')
                    ->label('Phương thức')
                    ->badge()
                    ->getStateUsing(static fn (ConvertedLink $record): string => $record->shortlinkProviderLabel())
                    ->color(static fn (ConvertedLink $record): string => $record->shortlinkProviderColor())
                    ->description(static fn (ConvertedLink $record): string => $record->hasExternalShortLink()
                        ? 'Chính thức s.shopee.vn'
                        : ($record->shortUrl() !== null ? 'Nội bộ /go' : 'Link an_redir')),
                TextColumn::make('short_link_type')
                    ->label('Loại link ngắn')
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
                    ->description(static fn (ConvertedLink $record): ?string => $record->short_code ? '/go/'.$record->short_code : null)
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
                SelectFilter::make('shortlink_provider')
                    ->label('Phương thức tạo link')
                    ->options(ConvertedLink::shortlinkProviderOptions()),
            ])
            ->recordActions([
                self::makeAssignOfficialShortLinkAction(),
                ViewAction::make(),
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
