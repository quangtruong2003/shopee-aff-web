<?php

namespace App\Filament\Resources\ReferralCommissions\Schemas;

use App\Filament\Resources\ReferralCommissions\ReferralCommissionResource;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Filament\Support\AdminTable;
use App\Models\ReferralCommission;
use App\Models\User;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;

class ReferralCommissionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return self::layout()->apply($schema);
    }

    public static function loadingRegion(): AdminLoadingRegion
    {
        return self::layout()->loadingRegion('detail');
    }

    private static function layout(): AdminResourceLayout
    {
        $full = Tracks::fixed('full');
        $three = Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 3]);
        $two = Tracks::fixed(['default' => 1, 'sm' => 2]);

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Chi tiết hoa hồng giới thiệu',
                    description: null,
                    columns: $three,
                    span: $full,
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Hoa hồng thực ghi nhận',
                            make: static fn (string $label): TextEntry => TextEntry::make('commission_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                                ->color(fn (ReferralCommission $record): string => $record->status === ReferralCommission::STATUS_REVERSED ? 'danger' : 'success')
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Trạng thái',
                            make: static fn (string $label): TextEntry => TextEntry::make('status')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->statusLabel())
                                ->color(fn (string $state): string => match ($state) {
                                    ReferralCommission::STATUS_PENDING => 'warning',
                                    ReferralCommission::STATUS_HOLDING => 'info',
                                    ReferralCommission::STATUS_AVAILABLE => 'success',
                                    ReferralCommission::STATUS_REVERSED => 'danger',
                                    default => 'gray',
                                }),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Người nhận hoa hồng',
                            make: static fn (string $label): TextEntry => TextEntry::make('referrer.name')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state, ReferralCommission $record): string => AdminTable::memberLabel($record->referrer, $record->referrer_id))
                                ->url(fn (ReferralCommission $record): ?string => self::resolveUserUrl($record->referrer))
                                ->color(fn (ReferralCommission $record): ?string => self::resolveUserUrl($record->referrer) !== null ? 'primary' : null)
                                ->icon(fn (ReferralCommission $record): ?Heroicon => self::resolveUserUrl($record->referrer) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Hết hạn tạm giữ',
                            make: static fn (string $label): TextEntry => TextEntry::make('hold_until')->label($label)->dateTime('d/m/Y H:i:s')->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Cộng ví khả dụng lúc',
                            make: static fn (string $label): TextEntry => TextEntry::make('available_at')->label($label)->dateTime('d/m/Y H:i:s')->placeholder('Chưa mở khóa'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Bạn được mời',
                            make: static fn (string $label): TextEntry => TextEntry::make('referredUser.name')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state, ReferralCommission $record): string => AdminTable::memberLabel($record->referredUser, $record->referred_user_id))
                                ->url(fn (ReferralCommission $record): ?string => self::resolveUserUrl($record->referredUser))
                                ->color(fn (ReferralCommission $record): ?string => self::resolveUserUrl($record->referredUser) !== null ? 'primary' : null)
                                ->icon(fn (ReferralCommission $record): ?Heroicon => self::resolveUserUrl($record->referredUser) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Tính toán & Bảo vệ biên lợi nhuận',
                    description: null,
                    columns: $three,
                    span: $full,
                    children: [
                        Node::entry(
                            kind: 'badge',
                            label: 'Hạng CTV áp dụng',
                            make: static fn (string $label): TextEntry => TextEntry::make('tier_key')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->tierLabel())
                                ->color(fn (string $state): string => match ($state) {
                                    ReferralCommission::TIER_DIAMOND => 'primary',
                                    ReferralCommission::TIER_GOLD => 'warning',
                                    ReferralCommission::TIER_SILVER => 'info',
                                    default => 'gray',
                                }),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tỷ lệ hoa hồng',
                            make: static fn (string $label): TextEntry => TextEntry::make('rate_percent')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => "{$state}%"),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Bảo vệ biên lợi nhuận',
                            make: static fn (string $label): TextEntry => TextEntry::make('margin_guardrail_applied')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (bool $state): string => $state ? 'Đã điều chỉnh hoa hồng' : 'Không bị cắt giảm')
                                ->color(fn (bool $state): string => $state ? 'warning' : 'success'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Giá trị cơ sở',
                            make: static fn (string $label): TextEntry => TextEntry::make('base_amount_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Hoa hồng trước điều chỉnh',
                            make: static fn (string $label): TextEntry => TextEntry::make('raw_commission_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Nguồn phát sinh & Đối soát',
                    description: null,
                    columns: $two,
                    span: $full,
                    children: [
                        Node::entry(
                            kind: 'badge',
                            label: 'Nguồn phát sinh',
                            make: static fn (string $label): TextEntry => TextEntry::make('source_type')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->sourceTypeLabel())
                                ->color(fn (string $state): string => match ($state) {
                                    ReferralCommission::SOURCE_ORDER => 'primary',
                                    ReferralCommission::SOURCE_ACTIVATION_BONUS => 'info',
                                    ReferralCommission::SOURCE_VIP_CASH => 'warning',
                                    default => 'gray',
                                }),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Lượt giới thiệu #',
                            make: static fn (string $label): TextEntry => TextEntry::make('referral_id')
                                ->label($label)
                                ->formatStateUsing(fn (?int $state): string => $state !== null ? "#{$state}" : '—')
                                ->url(fn (ReferralCommission $record): ?string => $record->referral !== null && ReferralResource::canView($record->referral)
                                    ? ReferralResource::getUrl('view', ['record' => $record->referral_id])
                                    : null)
                                ->color(fn (ReferralCommission $record): ?string => $record->referral !== null ? 'primary' : null),
                        ),
                        Node::entry(
                            kind: 'copy',
                            label: 'Khóa đối soát',
                            make: static fn (string $label): TextEntry => TextEntry::make('idempotency_key')
                                ->label($label)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->badge()
                                ->color('gray'),
                        ),
                        Node::entry(
                            kind: 'copy',
                            label: 'Mã cặp bút toán sổ cái',
                            make: static fn (string $label): TextEntry => TextEntry::make('operation_id')
                                ->label($label)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->placeholder('—'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Mốc thời gian & Thu hồi',
                    description: null,
                    columns: $three,
                    span: $full,
                    configureReady: static fn (Section $section): Section => $section->footerActions([
                        ReferralCommissionResource::makeReverseCommissionAction()
                            ->extraAttributes(['x-on:click.capture' => '$el.focus({ preventScroll: true })'], merge: true),
                    ]),
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Người thu hồi',
                            make: static fn (string $label): TextEntry => TextEntry::make('reverser.name')->label($label)->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thời điểm thu hồi',
                            make: static fn (string $label): TextEntry => TextEntry::make('reversed_at')->label($label)->dateTime('d/m/Y H:i:s')->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Lý do thu hồi',
                            span: $full,
                            make: static fn (string $label): TextEntry => TextEntry::make('reversal_reason')->label($label)->placeholder('—')->columnSpanFull(),
                        ),
                    ],
                ),
            ],
        );
    }

    private static function resolveUserUrl(?User $user): ?string
    {
        if ($user === null || ! UserResource::canEdit($user)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $user->getKey()]);
    }
}
