<?php

namespace App\Filament\Resources\VipSubscriptions\Tables;

use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use App\Filament\Support\AdminTable;
use App\Models\VipSubscription;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class VipSubscriptionsTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm thành viên, mã chuyển khoản VietQR, tên gói VIP...')
            ->columns([
                TextColumn::make('user.name')
                    ->label('Thành viên')
                    ->wrap()
                    ->formatStateUsing(fn (?string $state, VipSubscription $record): string => AdminTable::memberLabel($record->user, $record->user_id))
                    ->searchable(),

                TextColumn::make('plan.name')
                    ->label('Gói VIP')
                    ->wrap()
                    ->weight('medium')
                    ->description(fn (VipSubscription $record): ?string => $record->promoCode !== null ? "Mã KM: {$record->promoCode->code}" : null)
                    ->searchable(),

                TextColumn::make('payment_method')
                    ->label('Thanh toán')
                    ->badge()
                    ->formatStateUsing(fn (string $state, VipSubscription $record): string => $record->paymentMethodLabel())
                    ->color(fn (string $state): string => match ($state) {
                        VipSubscription::METHOD_VIETQR => 'warning',
                        VipSubscription::METHOD_WALLET => 'info',
                        VipSubscription::METHOD_ADMIN_GRANT => 'primary',
                        VipSubscription::METHOD_MISSION_REWARD => 'success',
                        default => 'gray',
                    }),

                TextColumn::make('status')
                    ->label('Trạng thái')
                    ->wrap()
                    ->badge()
                    ->icon(fn (string $state): ?Heroicon => $state === VipSubscription::STATUS_PENDING_PAYMENT ? Heroicon::OutlinedClock : null)
                    ->formatStateUsing(fn (string $state, VipSubscription $record): string => $record->statusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        VipSubscription::STATUS_PENDING_PAYMENT => 'warning',
                        VipSubscription::STATUS_ACTIVE => 'success',
                        VipSubscription::STATUS_REJECTED, VipSubscription::STATUS_CANCELLED => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                AdminTable::vndColumn('paid_amount_vnd', 'Thực trả')
                    ->weight('bold')
                    ->color('success')
                    ->description(fn (VipSubscription $record): ?string => (int) $record->discount_vnd > 0
                        ? 'Giảm '.number_format((int) $record->discount_vnd, 0, ',', '.').'đ'
                        : null)
                    ->sortable(),

                TextColumn::make('transfer_code')
                    ->label('Mã CK')
                    ->copyable()
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('cashback_boost_percent_snapshot')
                    ->label('Thưởng %')
                    ->badge()
                    ->color('primary')
                    ->formatStateUsing(fn (int $state): string => "+{$state}%")
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('boost_used_this_month_vnd')
                    ->label('Đã dùng / Trần tháng')
                    ->formatStateUsing(fn (int $state, VipSubscription $record): string => number_format($state, 0, ',', '.').'đ / '.number_format((int) $record->monthly_boost_cap_vnd_snapshot, 0, ',', '.').'đ')
                    ->description(fn (VipSubscription $record): ?string => $record->boost_month_key ? "Kỳ {$record->boost_month_key}" : null)
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('starts_at')
                    ->label('Bắt đầu')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('ends_at')
                    ->label('Hết hạn')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->visibleFrom('lg'),

                TextColumn::make('created_at')
                    ->label('Ngày tạo')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Trạng thái')
                    ->options([
                        VipSubscription::STATUS_PENDING_PAYMENT => 'Chờ xác nhận thanh toán',
                        VipSubscription::STATUS_ACTIVE => 'Đang hoạt động',
                        VipSubscription::STATUS_EXPIRED => 'Đã hết hạn',
                        VipSubscription::STATUS_CANCELLED => 'Đã hủy',
                        VipSubscription::STATUS_REJECTED => 'Từ chối',
                    ]),

                SelectFilter::make('payment_method')
                    ->label('Phương thức thanh toán')
                    ->options([
                        VipSubscription::METHOD_VIETQR => 'Chuyển khoản VietQR',
                        VipSubscription::METHOD_WALLET => 'Số dư ví khả dụng',
                        VipSubscription::METHOD_ADMIN_GRANT => 'Quản trị viên cấp',
                        VipSubscription::METHOD_MISSION_REWARD => 'Thưởng nhiệm vụ',
                    ]),
            ])
            ->recordActions([
                ActionGroup::make([
                    VipSubscriptionResource::makeApproveVietQrAction(),
                    VipSubscriptionResource::makeRejectVietQrAction(),
                    ViewAction::make()->label('Xem hồ sơ'),
                ])->label('Xử lý')->button(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có đơn nâng cấp VIP nào',
            description: 'Các giao dịch mua VIP bằng ví, chuyển khoản VietQR chờ duyệt hoặc quà tặng VIP sẽ hiển thị tại đây.',
            icon: Heroicon::OutlinedSparkles,
        );
    }
}
