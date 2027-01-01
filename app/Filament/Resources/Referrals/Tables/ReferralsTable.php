<?php

namespace App\Filament\Resources\Referrals\Tables;

use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Support\AdminTable;
use App\Models\Referral;
use App\Models\ReferralCommission;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class ReferralsTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('created_at', 'desc')
            ->searchPlaceholder('Tìm người mời, người được mời, mã giới thiệu...')
            ->columns([
                TextColumn::make('referrer.name')
                    ->extraHeaderAttributes(['class' => 'admin-ledger-identity'])
                    ->extraCellAttributes(['class' => 'admin-ledger-identity'])
                    ->label('Người mời')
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

                TextColumn::make('referredUser.name')
                    ->label('Người được mời')
                    ->formatStateUsing(fn (?string $state, Referral $record): string => AdminTable::memberLabel($record->referredUser, $record->referred_user_id))
                    ->searchable(),

                TextColumn::make('fraud_score')
                    ->label('Điểm rủi ro')
                    ->badge()
                    ->numeric()
                    ->alignEnd()
                    ->color(fn (int $state): string => $state >= 50 ? 'danger' : ($state >= 25 ? 'warning' : 'gray'))
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Trạng thái')
                    ->badge()
                    ->formatStateUsing(fn (string $state, Referral $record): string => $record->statusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        Referral::STATUS_QUALIFIED => 'success',
                        Referral::STATUS_REGISTERED => 'info',
                        Referral::STATUS_FLAGGED => 'warning',
                        Referral::STATUS_REJECTED_FRAUD => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('fraud_status')
                    ->label('Kiểm duyệt rủi ro')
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
                    })
                    ->sortable(),

                TextColumn::make('referral_code_used')
                    ->label('Mã giới thiệu')
                    ->badge()
                    ->color('gray')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->searchable(),

                TextColumn::make('source')
                    ->label('Nguồn')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ReferralResource::sourceLabel($state))
                    ->color(fn (?string $state): string => match (strtolower(trim((string) $state))) {
                        'telegram' => 'info',
                        'google' => 'primary',
                        'manual' => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('qualified_at')
                    ->label('Đủ điều kiện')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Ngày đăng ký')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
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
                ViewAction::make(),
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
