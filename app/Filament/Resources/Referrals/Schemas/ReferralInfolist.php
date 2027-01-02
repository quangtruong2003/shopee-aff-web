<?php

namespace App\Filament\Resources\Referrals\Schemas;

use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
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

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Thông tin lượt giới thiệu',
                    description: null,
                    columns: $three,
                    span: $full,
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Người mời',
                            make: static fn (string $label): TextEntry => TextEntry::make('referrer.name')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state, Referral $record): string => AdminTable::memberLabel($record->referrer, $record->referrer_id))
                                ->url(fn (Referral $record): ?string => self::resolveUserUrl($record->referrer))
                                ->color(fn (Referral $record): ?string => self::resolveUserUrl($record->referrer) !== null ? 'primary' : null)
                                ->icon(fn (Referral $record): ?Heroicon => self::resolveUserUrl($record->referrer) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Người được mời',
                            make: static fn (string $label): TextEntry => TextEntry::make('referredUser.name')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state, Referral $record): string => AdminTable::memberLabel($record->referredUser, $record->referred_user_id))
                                ->url(fn (Referral $record): ?string => self::resolveUserUrl($record->referredUser))
                                ->color(fn (Referral $record): ?string => self::resolveUserUrl($record->referredUser) !== null ? 'primary' : null)
                                ->icon(fn (Referral $record): ?Heroicon => self::resolveUserUrl($record->referredUser) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Trạng thái',
                            make: static fn (string $label): TextEntry => TextEntry::make('status')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (string $state, Referral $record): string => $record->statusLabel())
                                ->color(fn (string $state): string => match ($state) {
                                    Referral::STATUS_QUALIFIED => 'success',
                                    Referral::STATUS_REGISTERED => 'info',
                                    Referral::STATUS_FLAGGED => 'warning',
                                    Referral::STATUS_REJECTED_FRAUD => 'danger',
                                    default => 'gray',
                                }),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Trạng thái rủi ro',
                            make: static fn (string $label): TextEntry => TextEntry::make('fraud_status')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (string $state, Referral $record): string => $record->fraudStatusLabel())
                                ->color(fn (string $state): string => match ($state) {
                                    Referral::FRAUD_CLEAN => 'success',
                                    Referral::FRAUD_FLAGGED => 'warning',
                                    Referral::FRAUD_BLOCKED => 'danger',
                                    default => 'gray',
                                }),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Điểm rủi ro',
                            make: static fn (string $label): TextEntry => TextEntry::make('fraud_score')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (int $state): string => "{$state}/100")
                                ->color(fn (int $state): string => $state >= 50 ? 'danger' : ($state >= 25 ? 'warning' : 'gray')),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Trạng thái người mời',
                            make: static fn (string $label): TextEntry => TextEntry::make('referrer.referral_frozen')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (mixed $state): string => (bool) $state ? 'Đang đóng băng' : 'Hoạt động bình thường')
                                ->color(fn (mixed $state): string => (bool) $state ? 'danger' : 'success'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tín hiệu rủi ro phát hiện',
                            span: $full,
                            make: static fn (string $label): TextEntry => TextEntry::make('risk_flags_display')
                                ->label($label)
                                ->state(fn (Referral $record): string => ReferralResource::formatRiskFlags($record->risk_flags_json) ?? 'Không phát hiện tín hiệu rủi ro')
                                ->columnSpanFull(),
                        ),
                        Node::entry(
                            kind: 'copy',
                            label: 'Mã giới thiệu đã dùng',
                            make: static fn (string $label): TextEntry => TextEntry::make('referral_code_used')
                                ->label($label)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->badge()
                                ->color('gray'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Nguồn gắn mã',
                            make: static fn (string $label): TextEntry => TextEntry::make('source')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (?string $state): string => ReferralResource::sourceLabel($state))
                                ->color('info'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Mốc thời gian',
                    description: null,
                    columns: $three,
                    span: $full,
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Ngày đăng ký',
                            make: static fn (string $label): TextEntry => TextEntry::make('created_at')->label($label)->dateTime('d/m/Y H:i:s'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Đủ điều kiện lúc',
                            make: static fn (string $label): TextEntry => TextEntry::make('qualified_at')->label($label)->dateTime('d/m/Y H:i:s')->placeholder('Chưa đạt'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Đã trả thưởng kích hoạt lúc',
                            make: static fn (string $label): TextEntry => TextEntry::make('activation_bonus_paid_at')->label($label)->dateTime('d/m/Y H:i:s')->placeholder('Chưa trả'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Hết hạn tính hoa hồng',
                            make: static fn (string $label): TextEntry => TextEntry::make('expires_at')->label($label)->dateTime('d/m/Y H:i:s')->placeholder('Không giới hạn'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Kiểm soát gian lận & Kiểm duyệt',
                    description: null,
                    columns: $three,
                    span: $full,
                    configureReady: static fn (Section $section): Section => $section->footerActions([
                        ReferralResource::makeApproveFlaggedAction(),
                        ReferralResource::makeRejectFraudAction(),
                        ReferralResource::makeToggleFreezeReferrerAction(),
                    ]),
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Quản trị viên duyệt',
                            make: static fn (string $label): TextEntry => TextEntry::make('reviewer.name')->label($label)->placeholder('Chưa kiểm duyệt'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thời điểm kiểm duyệt',
                            make: static fn (string $label): TextEntry => TextEntry::make('reviewed_at')->label($label)->dateTime('d/m/Y H:i:s')->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Ghi chú kiểm duyệt',
                            span: $full,
                            make: static fn (string $label): TextEntry => TextEntry::make('review_note')->label($label)->placeholder('—')->columnSpanFull(),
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
