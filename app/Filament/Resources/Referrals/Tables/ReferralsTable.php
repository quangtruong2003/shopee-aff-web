<?php

namespace App\Filament\Resources\Referrals\Tables;

use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Resources\Referrals\Schemas\ReferralInfolist;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\Referral;
use App\Models\ReferralCommission;
use Closure;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class ReferralsTable
{
    private const LAYOUT_OWNER = 'referrals';

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminTableLayout::loadingRegion(
            self::columnDefinitions(),
            tabs: ['short', 'long', 'medium', 'medium'],
            toolbar: ['long', 'control', 'control'],
            preferencesKey: self::LAYOUT_OWNER,
            tabLabels: ['Tất cả', 'Nghi ngờ gian lận', 'Chờ kiểm duyệt', 'Bị đánh dấu'],
            afterActions: true,
        );
    }

    /**
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', toggleable?: bool, hiddenByDefault?: true, minRem?: float|int, column: Closure(string, string): Column}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'referrer.name' => [
                'label' => 'Người mời',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'lines',
                'minRem' => 10.2,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->extraHeaderAttributes(['class' => 'admin-ledger-identity'])
                    ->extraCellAttributes(['class' => 'admin-ledger-identity'])
                    ->label($label)
                    ->formatStateUsing(fn (?string $state, Referral $record): string => AdminTable::memberLabel($record->referrer, $record->referrer_id))
                    ->description(function (Referral $record): ?string {
                        $referrer = $record->referrer;
                        if ($referrer === null) {
                            return null;
                        }

                        $parts = ['Hạng '.ReferralCommission::tierLabelFor((string) ($referrer->referral_tier ?: ReferralCommission::TIER_BRONZE))];
                        if ($referrer->isReferralFrozen()) {
                            $parts[] = 'ĐANG ĐÓNG BĂNG';
                        }

                        return implode(' · ', $parts);
                    })
                    ->searchable(),
            ],
            'referredUser.name' => [
                'label' => 'Người được mời',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'minRem' => 8.6,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (?string $state, Referral $record): string => AdminTable::memberLabel($record->referredUser, $record->referred_user_id))
                    ->searchable(),
            ],
            'fraud_score' => [
                'label' => 'Điểm rủi ro',
                'width' => 'short',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->numeric()
                    ->color(fn (int $state): string => $state >= 50 ? 'danger' : ($state >= 25 ? 'warning' : 'gray')),
            ],
            'status' => [
                'label' => 'Trạng thái',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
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
            ],
            'fraud_status' => [
                'label' => 'Kiểm duyệt rủi ro',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state, Referral $record): string => $record->fraudStatusLabel())
                    ->disabledClick()
                    ->description(function (Referral $record): ?HtmlString {
                        $signals = ReferralResource::formatRiskFlags($record->risk_flags_json);
                        if ($signals === null) {
                            return null;
                        }

                        return new HtmlString(
                            '<details class="admin-risk-disclosure" data-risk-disclosure>'
                            .'<summary class="admin-risk-disclosure__summary">Tín hiệu rủi ro</summary>'
                            .'<div>'.e($signals).'</div></details>'
                        );
                    })
                    ->color(fn (string $state): string => match ($state) {
                        Referral::FRAUD_CLEAN => 'success',
                        Referral::FRAUD_FLAGGED => 'warning',
                        Referral::FRAUD_BLOCKED => 'danger',
                        default => 'gray',
                    }),
            ],
            'referral_code_used' => [
                'label' => 'Mã giới thiệu',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'copy',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color('gray')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->searchable(),
            ],
            'source' => [
                'label' => 'Nguồn',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ReferralResource::sourceLabel($state))
                    ->color(fn (?string $state): string => match (strtolower(trim((string) $state))) {
                        'telegram' => 'info',
                        'google' => 'primary',
                        'manual' => 'warning',
                        default => 'gray',
                    }),
            ],
            'qualified_at' => [
                'label' => 'Đủ điều kiện',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ],
            'created_at' => [
                'label' => 'Ngày đăng ký',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('created_at', 'desc')
            ->searchPlaceholder('Tìm người mời, người được mời, mã giới thiệu...')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                SelectFilter::make('status')
                    ->label('Trạng thái')
                    ->options([
                        Referral::STATUS_REGISTERED => 'Đã đăng ký',
                        Referral::STATUS_QUALIFIED => 'Đủ điều kiện',
                        Referral::STATUS_FLAGGED => 'Chờ kiểm duyệt',
                        Referral::STATUS_REJECTED_FRAUD => 'Từ chối (gian lận)',
                    ]),
                SelectFilter::make('fraud_status')
                    ->label('Kiểm duyệt gian lận')
                    ->options([
                        Referral::FRAUD_CLEAN => 'Hợp lệ',
                        Referral::FRAUD_FLAGGED => 'Nghi ngờ',
                        Referral::FRAUD_BLOCKED => 'Đã chặn',
                    ]),
                SelectFilter::make('source')
                    ->label('Nguồn gắn mã')
                    ->options([
                        'web' => 'Web',
                        'google' => 'Google',
                        'telegram' => 'Telegram',
                        'manual' => 'Nhập mã thủ công',
                    ]),
            ])
            ->recordActions([
                ViewAction::make()
                    ->extraAttributes(static fn (): array => ReferralInfolist::loadingRegion()->navigationAttributes(), merge: true),
                ActionGroup::make([
                    ReferralResource::makeApproveFlaggedAction(),
                    ReferralResource::makeRejectFraudAction(),
                    ReferralResource::makeToggleFreezeReferrerAction(),
                ])
                    ->label('Kiểm duyệt')
                    ->icon(Heroicon::OutlinedEllipsisHorizontal)
                    ->color('gray')
                    ->extraAttributes(['x-on:click.capture' => 'if ($event.detail > 0) $el.focus({ preventScroll: true })'], merge: true)
                    ->button(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có lượt giới thiệu nào',
            description: 'Các tài khoản đăng ký qua liên kết hoặc mã giới thiệu sẽ hiển thị tại đây để theo dõi và kiểm duyệt gian lận.',
            icon: Heroicon::OutlinedUserPlus,
        );
    }
}
