<?php

namespace App\Filament\Resources\VipSubscriptions\Tables;

use App\Filament\Resources\VipSubscriptions\Schemas\VipSubscriptionInfolist;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\VipSubscription;
use Closure;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class VipSubscriptionsTable
{
    private const LAYOUT_OWNER = 'vip-subscriptions';

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminTableLayout::loadingRegion(
            self::columnDefinitions(),
            tabs: ['short', 'long'],
            toolbar: ['long', 'control', 'control'],
            preferencesKey: self::LAYOUT_OWNER,
            tabLabels: ['Tất cả', 'Chờ thanh toán VietQR'],
            afterActions: true,
        );
    }

    /**
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', toggleable?: bool, hiddenByDefault?: true, minRem?: float|int, column: Closure(string, string): Column}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'user.name' => [
                'label' => 'Thành viên',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'minRem' => 9.5,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (?string $state, VipSubscription $record): string => AdminTable::memberLabel($record->user, $record->user_id))
                    ->searchable(),
            ],
            'paid_amount_vnd' => [
                'label' => 'Thực trả',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => AdminTable::vndColumn($name, $label)
                    ->weight('bold')
                    ->color('success')
                    ->description(fn (VipSubscription $record): ?string => (int) $record->discount_vnd > 0
                        ? 'Giảm '.number_format((int) $record->discount_vnd, 0, ',', '.').'đ'
                        : null),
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
                    ->icon(fn (string $state): ?Heroicon => $state === VipSubscription::STATUS_PENDING_PAYMENT ? Heroicon::OutlinedClock : null)
                    ->formatStateUsing(fn (string $state, VipSubscription $record): string => $record->statusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        VipSubscription::STATUS_PENDING_PAYMENT => 'warning',
                        VipSubscription::STATUS_ACTIVE => 'success',
                        VipSubscription::STATUS_REJECTED, VipSubscription::STATUS_CANCELLED => 'danger',
                        default => 'gray',
                    }),
            ],
            'transfer_code' => [
                'label' => 'Mã CK',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'copy',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->placeholder('—')
                    ->searchable(),
            ],
            'payment_method' => [
                'label' => 'Thanh toán',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state, VipSubscription $record): string => $record->paymentMethodLabel())
                    ->color(fn (string $state): string => match ($state) {
                        VipSubscription::METHOD_VIETQR => 'warning',
                        VipSubscription::METHOD_WALLET => 'info',
                        VipSubscription::METHOD_ADMIN_GRANT => 'primary',
                        VipSubscription::METHOD_MISSION_REWARD => 'success',
                        default => 'gray',
                    }),
            ],
            'plan.name' => [
                'label' => 'Gói VIP',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'lines',
                'minRem' => 6.5,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('medium')
                    ->description(fn (VipSubscription $record): ?string => $record->promoCode !== null ? "Mã KM: {$record->promoCode->code}" : null)
                    ->searchable(),
            ],
            'cashback_boost_percent_snapshot' => [
                'label' => 'Thưởng %',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color('primary')
                    ->formatStateUsing(fn (int $state): string => "+{$state}%"),
            ],
            'boost_used_this_month_vnd' => [
                'label' => 'Đã dùng / Trần tháng',
                'width' => 'medium',
                'align' => 'end',
                'sortable' => false,
                'variant' => 'lines',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (int $state, VipSubscription $record): string => number_format($state, 0, ',', '.').'đ / '.number_format((int) $record->monthly_boost_cap_vnd_snapshot, 0, ',', '.').'đ')
                    ->description(fn (VipSubscription $record): ?string => $record->boost_month_key ? "Kỳ {$record->boost_month_key}" : null),
            ],
            'starts_at' => [
                'label' => 'Bắt đầu',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ],
            'ends_at' => [
                'label' => 'Hết hạn',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ],
            'created_at' => [
                'label' => 'Ngày tạo',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm thành viên, mã chuyển khoản VietQR, tên gói VIP...')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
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
                ViewAction::make()
                    ->extraAttributes(static fn (): array => VipSubscriptionInfolist::loadingRegion()->navigationAttributes(), merge: true),
                VipSubscriptionResource::makeApproveVietQrAction(),
                VipSubscriptionResource::makeRejectVietQrAction(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có đơn nâng cấp VIP nào',
            description: 'Các giao dịch mua VIP bằng ví, chuyển khoản VietQR chờ duyệt hoặc quà tặng VIP sẽ hiển thị tại đây.',
            icon: Heroicon::OutlinedSparkles,
        );
    }
}
