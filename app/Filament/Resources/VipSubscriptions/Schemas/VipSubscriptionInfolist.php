<?php

namespace App\Filament\Resources\VipSubscriptions\Schemas;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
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
                    heading: 'Thông tin đơn đăng ký VIP',
                    description: null,
                    columns: $three,
                    span: $full,
                    configureReady: static fn (Section $section): Section => $section
                        ->key('vip-payment-evidence')
                        ->footerActions([
                            VipSubscriptionResource::makeApproveVietQrAction()
                                ->extraAttributes(['x-on:click.capture' => '$el.focus({ preventScroll: true })'], merge: true),
                            VipSubscriptionResource::makeRejectVietQrAction(),
                        ]),
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Tiền thanh toán',
                            make: static fn (string $label): TextEntry => TextEntry::make('paid_amount_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                                ->color('success')
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Trạng thái',
                            make: static fn (string $label): TextEntry => TextEntry::make('status')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (string $state, VipSubscription $record): string => $record->statusLabel())
                                ->color(fn (string $state): string => match ($state) {
                                    VipSubscription::STATUS_PENDING_PAYMENT => 'warning',
                                    VipSubscription::STATUS_ACTIVE => 'success',
                                    VipSubscription::STATUS_REJECTED, VipSubscription::STATUS_CANCELLED => 'danger',
                                    default => 'gray',
                                }),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Thanh toán qua',
                            make: static fn (string $label): TextEntry => TextEntry::make('payment_method')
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
                        ),
                        Node::entry(
                            kind: 'copy',
                            label: 'Mã VietQR',
                            make: static fn (string $label): TextEntry => TextEntry::make('transfer_code')
                                ->label($label)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thành viên',
                            make: static fn (string $label): TextEntry => TextEntry::make('user.name')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state, VipSubscription $record): string => AdminTable::memberLabel($record->user, $record->user_id))
                                ->url(fn (VipSubscription $record): ?string => self::resolveUserUrl($record->user))
                                ->color(fn (VipSubscription $record): ?string => self::resolveUserUrl($record->user) !== null ? 'primary' : null)
                                ->icon(fn (VipSubscription $record): ?Heroicon => self::resolveUserUrl($record->user) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Gói VIP',
                            make: static fn (string $label): TextEntry => TextEntry::make('plan.name')
                                ->label($label)
                                ->weight('bold')
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Giá gốc gói',
                            make: static fn (string $label): TextEntry => TextEntry::make('price_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tổng giảm giá',
                            make: static fn (string $label): TextEntry => TextEntry::make('discount_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Mã ưu đãi',
                            make: static fn (string $label): TextEntry => TextEntry::make('promoCode.code')
                                ->label($label)
                                ->badge()
                                ->color('info')
                                ->placeholder('Không dùng'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Quyền lợi đã chốt & Hiệu lực',
                    description: null,
                    columns: $three,
                    span: $full,
                    children: [
                        Node::entry(
                            kind: 'badge',
                            label: 'Thưởng hoàn tiền',
                            make: static fn (string $label): TextEntry => TextEntry::make('cashback_boost_percent_snapshot')
                                ->label($label)
                                ->badge()
                                ->color('primary')
                                ->formatStateUsing(fn (int $state): string => "+{$state}%"),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Đã dùng / Hạn mức',
                            make: static fn (string $label): TextEntry => TextEntry::make('monthly_boost_usage')
                                ->label($label)
                                ->state(fn (VipSubscription $record): string => number_format((int) $record->boost_used_this_month_vnd, 0, ',', '.').'đ / '.number_format((int) $record->monthly_boost_cap_vnd_snapshot, 0, ',', '.').'đ'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Kỳ tháng hiện tại',
                            make: static fn (string $label): TextEntry => TextEntry::make('boost_month_key')->label($label)->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Hiệu lực từ',
                            make: static fn (string $label): TextEntry => TextEntry::make('starts_at')->label($label)->dateTime('d/m/Y H:i:s')->placeholder('Chờ kích hoạt'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Hết hạn lúc',
                            make: static fn (string $label): TextEntry => TextEntry::make('ends_at')->label($label)->dateTime('d/m/Y H:i:s')->placeholder('Chờ kích hoạt'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Người duyệt',
                            make: static fn (string $label): TextEntry => TextEntry::make('approver.name')->label($label)->placeholder('Tự động / Chưa duyệt'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Duyệt lúc',
                            make: static fn (string $label): TextEntry => TextEntry::make('approved_at')->label($label)->dateTime('d/m/Y H:i:s')->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Ghi chú quản trị',
                            span: $full,
                            make: static fn (string $label): TextEntry => TextEntry::make('admin_note')->label($label)->placeholder('—')->columnSpanFull(),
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
