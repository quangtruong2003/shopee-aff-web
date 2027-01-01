<?php

namespace App\Filament\Resources\VipSubscriptions\Schemas;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use App\Filament\Support\AdminTable;
use App\Models\User;
use App\Models\VipSubscription;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;

class VipSubscriptionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Thông tin đơn đăng ký VIP')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('paid_amount_vnd')
                            ->label('Tiền thanh toán')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                            ->color('success')
                            ->weight('bold'),

                        TextEntry::make('status')
                            ->label('Trạng thái')
                            ->badge()
                            ->formatStateUsing(fn (string $state, VipSubscription $record): string => $record->statusLabel())
                            ->color(fn (string $state): string => match ($state) {
                                VipSubscription::STATUS_PENDING_PAYMENT => 'warning',
                                VipSubscription::STATUS_ACTIVE => 'success',
                                VipSubscription::STATUS_REJECTED, VipSubscription::STATUS_CANCELLED => 'danger',
                                default => 'gray',
                            }),

                        TextEntry::make('payment_method')
                            ->label('Thanh toán qua')
                            ->badge()
                            ->formatStateUsing(fn (string $state, VipSubscription $record): string => $record->paymentMethodLabel())
                            ->color(fn (string $state): string => match ($state) {
                                VipSubscription::METHOD_VIETQR => 'warning',
                                VipSubscription::METHOD_WALLET => 'info',
                                VipSubscription::METHOD_ADMIN_GRANT => 'primary',
                                VipSubscription::METHOD_MISSION_REWARD => 'success',
                                default => 'gray',
                            }),

                        TextEntry::make('transfer_code')
                            ->label('Mã VietQR')
                            ->icon(Heroicon::OutlinedDocumentDuplicate)
                            ->iconPosition(IconPosition::After)
                            ->copyable()
                            ->placeholder('—'),

                        TextEntry::make('user.name')
                            ->label('Thành viên')
                            ->formatStateUsing(fn (?string $state, VipSubscription $record): string => AdminTable::memberLabel($record->user, $record->user_id))
                            ->url(fn (VipSubscription $record): ?string => self::resolveUserUrl($record->user))
                            ->color(fn (VipSubscription $record): ?string => self::resolveUserUrl($record->user) !== null ? 'primary' : null)
                            ->icon(fn (VipSubscription $record): ?Heroicon => self::resolveUserUrl($record->user) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),

                        TextEntry::make('plan.name')
                            ->label('Gói VIP')
                            ->weight('bold')
                            ->placeholder('—'),

                        TextEntry::make('price_vnd')
                            ->label('Giá gốc gói')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),

                        TextEntry::make('discount_vnd')
                            ->label('Tổng giảm giá')
                            ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),

                        TextEntry::make('promoCode.code')
                            ->label('Mã ưu đãi')
                            ->badge()
                            ->color('info')
                            ->placeholder('Không dùng'),
                    ])
                    ->key('vip-payment-evidence')
                    ->footerActions([
                        VipSubscriptionResource::makeApproveVietQrAction()
                            // WebKit may activate a pointer target without focusing it.
                            ->extraAttributes(['x-on:click.capture' => '$el.focus({ preventScroll: true })'], merge: true),
                        VipSubscriptionResource::makeRejectVietQrAction(),
                    ]),

                Section::make('Quyền lợi đã chốt & Hiệu lực')
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('cashback_boost_percent_snapshot')
                            ->label('Thưởng hoàn tiền')
                            ->badge()
                            ->color('primary')
                            ->formatStateUsing(fn (int $state): string => "+{$state}%"),

                        TextEntry::make('monthly_boost_usage')
                            ->label('Đã dùng / Hạn mức')
                            ->state(fn (VipSubscription $record): string => number_format((int) $record->boost_used_this_month_vnd, 0, ',', '.').'đ / '.number_format((int) $record->monthly_boost_cap_vnd_snapshot, 0, ',', '.').'đ'),

                        TextEntry::make('boost_month_key')
                            ->label('Kỳ tháng hiện tại')
                            ->placeholder('—'),

                        TextEntry::make('starts_at')
                            ->label('Hiệu lực từ')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('Chờ kích hoạt'),

                        TextEntry::make('ends_at')
                            ->label('Hết hạn lúc')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('Chờ kích hoạt'),

                        TextEntry::make('approver.name')
                            ->label('Người duyệt')
                            ->placeholder('Tự động / Chưa duyệt'),

                        TextEntry::make('approved_at')
                            ->label('Duyệt lúc')
                            ->dateTime('d/m/Y H:i:s')
                            ->placeholder('—'),

                        TextEntry::make('admin_note')
                            ->label('Ghi chú quản trị')
                            ->placeholder('—')
                            ->columnSpanFull(),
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
