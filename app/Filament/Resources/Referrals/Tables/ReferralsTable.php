<?php

namespace App\Filament\Resources\Referrals\Tables;

use App\Filament\Resources\Referrals\ReferralResource;
use App\Filament\Support\AdminTable;
use App\Models\Referral;
use App\Models\ReferralCommission;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ReferralsTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('created_at', 'desc')
            ->searchPlaceholder('Tìm người mời, người được mời, mã giới thiệu...')
            ->columns([
                TextColumn::make('referrer.name')
                    ->label('Người mời')
                    ->wrap()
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
                    ->wrap()
                    ->formatStateUsing(fn (?string $state, Referral $record): string => AdminTable::memberLabel($record->referredUser, $record->referred_user_id))
                    ->searchable(),

                TextColumn::make('referral_code_used')
                    ->label('Mã giới thiệu')
                    ->badge()
                    ->color('gray')
                    ->copyable()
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
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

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
                    ->wrap()
                    ->badge()
                    ->formatStateUsing(fn (string $state, Referral $record): string => $record->fraudStatusLabel())
                    ->description(fn (Referral $record): ?string => ReferralResource::formatRiskFlags($record->risk_flags_json))
                    ->color(fn (string $state): string => match ($state) {
                        Referral::FRAUD_CLEAN => 'success',
                        Referral::FRAUD_FLAGGED => 'warning',
                        Referral::FRAUD_BLOCKED => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('fraud_score')
                    ->label('Điểm rủi ro')
                    ->badge()
                    ->numeric()
                    ->alignEnd()
                    ->color(fn (int $state): string => $state >= 50 ? 'danger' : ($state >= 25 ? 'warning' : 'gray'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('qualified_at')
                    ->label('Đủ điều kiện')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Ngày đăng ký')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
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

                SelectFilter::make('needs_review')
                    ->label('Cần kiểm duyệt')
                    ->options(['1' => 'Đang gắn cờ hoặc chờ kiểm duyệt'])
                    ->query(fn ($query, array $data): mixed => filled($data['value'] ?? null)
                        ? $query->where(fn ($inner) => $inner
                            ->where('fraud_status', Referral::FRAUD_FLAGGED)
                            ->orWhere('status', Referral::STATUS_FLAGGED))
                        : $query),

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
                ActionGroup::make([
                    ReferralResource::makeApproveFlaggedAction(),
                    ReferralResource::makeRejectFraudAction(),
                    ReferralResource::makeToggleFreezeReferrerAction(),
                    ViewAction::make()->label('Xem hồ sơ'),
                ])->label('Xử lý')->button(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có lượt giới thiệu nào',
            description: 'Các tài khoản đăng ký qua liên kết hoặc mã giới thiệu sẽ hiển thị tại đây để theo dõi và kiểm duyệt gian lận.',
            icon: Heroicon::OutlinedUserPlus,
        );
    }
}
