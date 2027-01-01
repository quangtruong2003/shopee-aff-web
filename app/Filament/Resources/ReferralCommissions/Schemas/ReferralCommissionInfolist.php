<?php

namespace App\Filament\Resources\ReferralCommissions\Schemas;

use App\Filament\Resources\ReferralCommissions\ReferralCommissionResource;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Resources\Users\UserResource;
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
        return $schema
            ->components([
                Section::make('Chi tiết hoa hồng giới thiệu')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('commission_vnd')
                            ->label('Hoa hồng thực ghi nhận')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                            ->color(fn (ReferralCommission $record): string => $record->status === ReferralCommission::STATUS_REVERSED ? 'danger' : 'success')
                            ->weight('bold'),

                        TextEntry::make('status')
                            ->label('Trạng thái')
                            ->badge()
                            ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->statusLabel())
                            ->color(fn (string $state): string => match ($state) {
                                ReferralCommission::STATUS_PENDING => 'warning',
                                ReferralCommission::STATUS_HOLDING => 'info',
                                ReferralCommission::STATUS_AVAILABLE => 'success',
                                ReferralCommission::STATUS_REVERSED => 'danger',
                                default => 'gray',
                            }),

                        TextEntry::make('referrer.name')
                            ->label('Người nhận hoa hồng')
                            ->formatStateUsing(fn (?string $state, ReferralCommission $record): string => AdminTable::memberLabel($record->referrer, $record->referrer_id))
                            ->url(fn (ReferralCommission $record): ?string => self::resolveUserUrl($record->referrer))
                            ->color(fn (ReferralCommission $record): ?string => self::resolveUserUrl($record->referrer) !== null ? 'primary' : null)
                            ->icon(fn (ReferralCommission $record): ?Heroicon => self::resolveUserUrl($record->referrer) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),

                        TextEntry::make('hold_until')
                            ->label('Hết hạn tạm giữ')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('—'),

                        TextEntry::make('available_at')
                            ->label('Cộng ví khả dụng lúc')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('Chưa mở khóa'),

                        TextEntry::make('referredUser.name')
                            ->label('Bạn được mời')
                            ->formatStateUsing(fn (?string $state, ReferralCommission $record): string => AdminTable::memberLabel($record->referredUser, $record->referred_user_id))
                            ->url(fn (ReferralCommission $record): ?string => self::resolveUserUrl($record->referredUser))
                            ->color(fn (ReferralCommission $record): ?string => self::resolveUserUrl($record->referredUser) !== null ? 'primary' : null)
                            ->icon(fn (ReferralCommission $record): ?Heroicon => self::resolveUserUrl($record->referredUser) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),
                    ]),

                Section::make('Tính toán & Bảo vệ biên lợi nhuận')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('tier_key')
                            ->label('Hạng CTV áp dụng')
                            ->badge()
                            ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->tierLabel())
                            ->color(fn (string $state): string => match ($state) {
                                ReferralCommission::TIER_DIAMOND => 'primary',
                                ReferralCommission::TIER_GOLD => 'warning',
                                ReferralCommission::TIER_SILVER => 'info',
                                default => 'gray',
                            }),

                        TextEntry::make('rate_percent')
                            ->label('Tỷ lệ hoa hồng')
                            ->formatStateUsing(fn (int $state): string => "{$state}%"),

                        TextEntry::make('margin_guardrail_applied')
                            ->label('Bảo vệ biên lợi nhuận')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Đã điều chỉnh hoa hồng' : 'Không bị cắt giảm')
                            ->color(fn (bool $state): string => $state ? 'warning' : 'success'),

                        TextEntry::make('base_amount_vnd')
                            ->label('Giá trị cơ sở')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),

                        TextEntry::make('raw_commission_vnd')
                            ->label('Hoa hồng trước điều chỉnh')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),
                    ]),

                Section::make('Nguồn phát sinh & Đối soát')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 2])
                    ->schema([
                        TextEntry::make('source_type')
                            ->label('Nguồn phát sinh')
                            ->badge()
                            ->formatStateUsing(fn (string $state, ReferralCommission $record): string => $record->sourceTypeLabel())
                            ->color(fn (string $state): string => match ($state) {
                                ReferralCommission::SOURCE_ORDER => 'primary',
                                ReferralCommission::SOURCE_ACTIVATION_BONUS => 'info',
                                ReferralCommission::SOURCE_VIP_CASH => 'warning',
                                default => 'gray',
                            }),

                        TextEntry::make('referral_id')
                            ->label('Lượt giới thiệu #')
                            ->formatStateUsing(fn (?int $state): string => $state !== null ? "#{$state}" : '—')
                            ->url(fn (ReferralCommission $record): ?string => $record->referral !== null && ReferralResource::canView($record->referral)
                                ? ReferralResource::getUrl('view', ['record' => $record->referral_id])
                                : null)
                            ->color(fn (ReferralCommission $record): ?string => $record->referral !== null ? 'primary' : null),

                        TextEntry::make('idempotency_key')
                            ->label('Khóa đối soát')
                            ->icon(Heroicon::OutlinedDocumentDuplicate)
                            ->iconPosition(IconPosition::After)
                            ->copyable()
                            ->badge()
                            ->color('gray'),

                        TextEntry::make('operation_id')
                            ->label('Mã cặp bút toán sổ cái')
                            ->icon(Heroicon::OutlinedDocumentDuplicate)
                            ->iconPosition(IconPosition::After)
                            ->copyable()
                            ->placeholder('—'),
                    ]),

                Section::make('Mốc thời gian & Thu hồi')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('reverser.name')
                            ->label('Người thu hồi')
                            ->placeholder('—'),

                        TextEntry::make('reversed_at')
                            ->label('Thời điểm thu hồi')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('—'),

                        TextEntry::make('reversal_reason')
                            ->label('Lý do thu hồi')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->footerActions([
                        ReferralCommissionResource::makeReverseCommissionAction()
                            // WebKit may activate a pointer target without focusing it.
                            ->extraAttributes(['x-on:click.capture' => '$el.focus({ preventScroll: true })'], merge: true),
                    ]),
            ]);
    }

    private static function resolveUserUrl(?User $user): ?string
    {
        if ($user === null || ! UserResource::canEdit($user)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $user->getKey()]);
    }
}
