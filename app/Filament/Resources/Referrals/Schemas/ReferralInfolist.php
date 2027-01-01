<?php

namespace App\Filament\Resources\Referrals\Schemas;

use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminTable;
use App\Models\Referral;
use App\Models\User;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;

class ReferralInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Thông tin lượt giới thiệu')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('referrer.name')
                            ->label('Người mời')
                            ->formatStateUsing(fn (?string $state, Referral $record): string => AdminTable::memberLabel($record->referrer, $record->referrer_id))
                            ->url(fn (Referral $record): ?string => self::resolveUserUrl($record->referrer))
                            ->color(fn (Referral $record): ?string => self::resolveUserUrl($record->referrer) !== null ? 'primary' : null)
                            ->icon(fn (Referral $record): ?Heroicon => self::resolveUserUrl($record->referrer) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),

                        TextEntry::make('referredUser.name')
                            ->label('Người được mời')
                            ->formatStateUsing(fn (?string $state, Referral $record): string => AdminTable::memberLabel($record->referredUser, $record->referred_user_id))
                            ->url(fn (Referral $record): ?string => self::resolveUserUrl($record->referredUser))
                            ->color(fn (Referral $record): ?string => self::resolveUserUrl($record->referredUser) !== null ? 'primary' : null)
                            ->icon(fn (Referral $record): ?Heroicon => self::resolveUserUrl($record->referredUser) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),

                        TextEntry::make('status')
                            ->label('Trạng thái')
                            ->badge()
                            ->formatStateUsing(fn (string $state, Referral $record): string => $record->statusLabel())
                            ->color(fn (string $state): string => match ($state) {
                                Referral::STATUS_QUALIFIED => 'success',
                                Referral::STATUS_REGISTERED => 'info',
                                Referral::STATUS_FLAGGED => 'warning',
                                Referral::STATUS_REJECTED_FRAUD => 'danger',
                                default => 'gray',
                            }),

                        TextEntry::make('fraud_status')
                            ->label('Trạng thái rủi ro')
                            ->badge()
                            ->formatStateUsing(fn (string $state, Referral $record): string => $record->fraudStatusLabel())
                            ->color(fn (string $state): string => match ($state) {
                                Referral::FRAUD_CLEAN => 'success',
                                Referral::FRAUD_FLAGGED => 'warning',
                                Referral::FRAUD_BLOCKED => 'danger',
                                default => 'gray',
                            }),

                        TextEntry::make('fraud_score')
                            ->label('Điểm rủi ro')
                            ->badge()
                            ->formatStateUsing(fn (int $state): string => "{$state}/100")
                            ->color(fn (int $state): string => $state >= 50 ? 'danger' : ($state >= 25 ? 'warning' : 'gray')),

                        TextEntry::make('referrer.referral_frozen')
                            ->label('Trạng thái người mời')
                            ->badge()
                            ->formatStateUsing(fn (mixed $state): string => (bool) $state ? 'Đang đóng băng' : 'Hoạt động bình thường')
                            ->color(fn (mixed $state): string => (bool) $state ? 'danger' : 'success'),

                        TextEntry::make('risk_flags_display')
                            ->label('Tín hiệu rủi ro phát hiện')
                            ->state(fn (Referral $record): string => ReferralResource::formatRiskFlags($record->risk_flags_json) ?? 'Không phát hiện tín hiệu rủi ro')
                            ->columnSpanFull(),

                        TextEntry::make('referral_code_used')
                            ->label('Mã giới thiệu đã dùng')
                            ->icon(Heroicon::OutlinedDocumentDuplicate)
                            ->iconPosition(IconPosition::After)
                            ->copyable()
                            ->badge()
                            ->color('gray'),

                        TextEntry::make('source')
                            ->label('Nguồn gắn mã')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => ReferralResource::sourceLabel($state))
                            ->color('info'),
                    ]),

                Section::make('Mốc thời gian')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('created_at')
                            ->label('Ngày đăng ký')
                            ->dateTime('d/m/Y H:i:s'),

                        TextEntry::make('qualified_at')
                            ->label('Đủ điều kiện lúc')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('Chưa đạt'),

                        TextEntry::make('activation_bonus_paid_at')
                            ->label('Đã trả thưởng kích hoạt lúc')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('Chưa trả'),

                        TextEntry::make('expires_at')
                            ->label('Hết hạn tính hoa hồng')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('Không giới hạn'),
                    ]),

                Section::make('Kiểm soát gian lận & Kiểm duyệt')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('reviewer.name')
                            ->label('Quản trị viên duyệt')
                            ->placeholder('Chưa kiểm duyệt'),

                        TextEntry::make('reviewed_at')
                            ->label('Thời điểm kiểm duyệt')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('—'),

                        TextEntry::make('review_note')
                            ->label('Ghi chú kiểm duyệt')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->footerActions([
                        ReferralResource::makeApproveFlaggedAction(),
                        ReferralResource::makeRejectFraudAction(),
                        ReferralResource::makeToggleFreezeReferrerAction(),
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
