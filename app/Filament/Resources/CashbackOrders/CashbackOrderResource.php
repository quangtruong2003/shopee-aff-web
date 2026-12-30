<?php

namespace App\Filament\Resources\CashbackOrders;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\CashbackOrders\Pages\ListCashbackOrders;
use App\Filament\Resources\CashbackOrders\Pages\ViewCashbackOrder;
use App\Filament\Resources\CashbackOrders\Schemas\CashbackOrderInfolist;
use App\Filament\Resources\CashbackOrders\Tables\CashbackOrdersTable;
use App\Filament\Support\AdminTable;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Services\AdminNavigationBadgeService;
use App\Services\OrderUnlockEligibilityService;
use App\Services\ShopeeReportImportService;
use App\Services\WalletService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnitEnum;

class CashbackOrderResource extends Resource
{
    protected static ?string $model = CashbackOrder::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|UnitEnum|null $navigationGroup = 'Đơn hàng & Hoàn tiền';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Đơn hoàn tiền';

    protected static ?string $modelLabel = 'Đơn hoàn tiền';

    protected static ?string $pluralModelLabel = 'Đơn hoàn tiền';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $readyCount = AdminNavigationBadgeService::readyCashbackOrdersCount();

        return $readyCount > 0 ? "{$readyCount} nhóm" : null;
    }

    public static function getNavigationBadgeTooltip(): string
    {
        $readyCount = AdminNavigationBadgeService::readyCashbackOrdersCount();

        return $readyCount > 0
            ? "{$readyCount} nhóm đơn (theo chủ sở hữu + mã đơn) chờ xác nhận hoa hồng"
            : 'Không có nhóm đơn chờ xác nhận hoa hồng';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'info';
    }

    /**
     * @return Builder<CashbackOrder>
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with([
            'user:id,name',
            'convertedLink:id,sub_id,affiliate_link',
            'importBatch:id,filename',
        ]);

        $groupKey = CashbackOrder::ownerOrderGroupKeySql();
        $representativeIds = CashbackOrder::query()
            ->selectRaw('MAX(id)')
            ->groupByRaw($groupKey.', order_id');

        $query->select('cashback_orders.*')->whereIn('cashback_orders.id', $representativeIds);

        foreach (self::groupAggregateExpressions() as $alias => $expression) {
            $query->selectSub(function ($sub) use ($expression): void {
                $sub->from('cashback_orders as sibling')
                    ->selectRaw($expression)
                    ->whereColumn('sibling.order_id', 'cashback_orders.order_id')
                    ->where(function ($owner): void {
                        $owner->where(function ($attributed): void {
                            $attributed->whereNotNull('sibling.user_id')
                                ->whereColumn('sibling.user_id', 'cashback_orders.user_id');
                        })->orWhere(function ($unattributed): void {
                            $unattributed->whereNull('sibling.user_id')
                                ->whereColumn('sibling.id', 'cashback_orders.id');
                        });
                    });
            }, $alias);
        }

        return $query;
    }

    /**
     * @return array<string, string>
     */
    public static function groupAggregateExpressions(): array
    {
        return [
            'group_item_count' => 'COUNT(*)',
            'group_image_url' => 'MAX(item_image_url)',
            'group_cashback_total' => 'COALESCE(SUM(cashback_amount_vnd), 0)',
            'group_unlocked_total' => 'COALESCE(SUM(unlocked_amount_vnd), 0)',
            'group_remaining_total' => "COALESCE(SUM(CASE WHEN payout_status IN ('pending','ready','unlocked') AND cashback_amount_vnd > unlocked_amount_vnd THEN cashback_amount_vnd - unlocked_amount_vnd ELSE 0 END), 0)",
            'group_gross_total' => 'SUM(gross_commission_vnd)',
            'group_shopee_total' => 'SUM(shopee_commission_vnd)',
            'group_xtra_total' => 'SUM(xtra_commission_vnd)',
            'group_mcn_total' => 'COALESCE(SUM(mcn_fee_vnd), 0)',
            'group_net_total' => 'COALESCE(SUM(net_commission_vnd), 0)',
            'group_boost_total' => 'COALESCE(SUM(boost_amount_vnd), 0)',
            'group_payout_min' => 'MIN(payout_status)',
            'group_payout_max' => 'MAX(payout_status)',
            'group_shopee_min' => 'MIN(shopee_status)',
            'group_shopee_max' => 'MAX(shopee_status)',
            'group_review_count' => 'SUM(CASE WHEN attribution_review = 1 AND user_id IS NULL THEN 1 ELSE 0 END)',
            'group_clawback_count' => 'SUM(CASE WHEN has_clawback = 1 THEN 1 ELSE 0 END)',
        ];
    }

    /**
     * @return Collection<int, CashbackOrder>
     */
    public static function groupItems(CashbackOrder $record): Collection
    {
        return CashbackOrder::query()
            ->where('order_id', $record->order_id)
            ->when(
                $record->user_id !== null,
                fn (Builder $query): Builder => $query->where('user_id', $record->user_id),
                fn (Builder $query): Builder => $query->whereNull('user_id')->whereKey($record->getKey()),
            )
            ->orderBy('id')
            ->get();
    }

    public static function infolist(Schema $schema): Schema
    {
        return CashbackOrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CashbackOrdersTable::configure($table);
    }

    public static function makeUnlockOrderAction(): Action
    {
        return Action::make('unlockOrder')
            ->label('Mở khóa phần đủ điều kiện')
            ->icon(Heroicon::OutlinedLockOpen)
            ->color('success')
            ->visible(fn (CashbackOrder $record): bool => self::eligibleUnlockItems($record)->isNotEmpty())
            ->requiresConfirmation()
            ->modalHeading('Mở khóa tiền hoàn đủ điều kiện')
            ->modalDescription(function (CashbackOrder $record): string {
                $items = self::eligibleUnlockItems($record);
                $remaining = (int) $items->sum(fn (CashbackOrder $item): int => (int) app(OrderUnlockEligibilityService::class)->evaluate($item)['remaining_vnd']);
                $amtFmt = AdminTable::money($remaining);
                $member = $record->user ? "{$record->user->name} (u{$record->user_id})" : 'Chưa xác định thành viên';
                $names = $items
                    ->map(fn (CashbackOrder $item): string => trim((string) $item->item_name) ?: 'SP #'.$item->item_id)
                    ->take(3)
                    ->implode(', ');
                $more = $items->count() > 3 ? ' (+'.($items->count() - 3).' sản phẩm khác)' : '';
                $description = "Chỉ áp dụng {$items->count()} sản phẩm đủ điều kiện trong nhóm đơn #{$record->order_id} ({$names}{$more}). "
                    .'Chuyển '.$amtFmt." sang ví Khả dụng cho {$member}; các dòng chưa đủ điều kiện không bị tác động.";

                return $description.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : '');
            })
            ->modalSubmitActionLabel('Xác nhận mở khóa')
            ->schema([AdminStepUp::operationalPasswordField()])
            ->action(function (CashbackOrder $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                try {
                    $items = self::eligibleUnlockItems($record);
                    $eligibility = app(OrderUnlockEligibilityService::class);
                    $expectedAmount = (int) $items->sum(fn (CashbackOrder $item): int => (int) $eligibility->evaluate($item)['remaining_vnd']);
                    $unlockedCount = 0;
                    $walletService = app(WalletService::class);
                    foreach ($items as $item) {
                        if ($walletService->unlockOrder($item, $admin)) {
                            $unlockedCount++;
                        }
                    }
                    $amtFmt = number_format($expectedAmount, 0, ',', '.').'đ';

                    if ($unlockedCount > 0) {
                        Notification::make()
                            ->title("Đã mở khóa {$unlockedCount} sản phẩm ({$amtFmt})")
                            ->body("Đơn #{$record->order_id} đã được chuyển phần đủ điều kiện sang ví Khả dụng.")
                            ->success()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('Không có sản phẩm nào đủ điều kiện mở khóa')
                            ->body("Đơn #{$record->order_id} chưa có hoa hồng được xác nhận hoặc đã được xử lý trước đó.")
                            ->warning()
                            ->send();
                    }
                } catch (DomainException|ValidationException $e) {
                    Notification::make()
                        ->title($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể mở khóa đơn. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    /**
     * @return Collection<int, CashbackOrder>
     */
    public static function eligibleUnlockItems(CashbackOrder $record): Collection
    {
        $eligibility = app(OrderUnlockEligibilityService::class);

        return self::groupItems($record)
            ->filter(fn (CashbackOrder $item): bool => $eligibility->evaluate($item)['eligible'])
            ->values();
    }

    public static function makeReviewAttributionAction(): Action
    {
        return Action::make('reviewAttribution')
            ->label('Xác minh người nhận hoàn tiền')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('warning')
            ->visible(fn (CashbackOrder $record): bool => $record->attribution_review && $record->user_id === null)
            ->modalHeading(fn (CashbackOrder $record): string => 'Xác minh người nhận — đơn #'.$record->order_id)
            ->modalDescription(function (CashbackOrder $record): string {
                $items = self::groupItems($record);
                $names = $items
                    ->map(fn (CashbackOrder $item): string => trim((string) $item->item_name) ?: 'SP #'.$item->item_id)
                    ->take(3)
                    ->implode(', ');
                $more = $items->count() > 3 ? ' (+'.($items->count() - 3).' sản phẩm khác)' : '';
                $owner = $record->user ? "{$record->user->name} (u{$record->user_id})" : 'chưa gắn thành viên';
                $amount = AdminTable::money((int) $items->sum('cashback_amount_vnd'));
                $description = "Đơn #{$record->order_id} · chủ hiện tại: {$owner} · {$items->count()} sản phẩm: {$names}{$more} · tiền hoàn {$amount}. "
                    .'Nhập đúng ID thành viên đã xác minh và ghi rõ bằng chứng; chỉ sau khi xác nhận hệ thống mới gán người nhận.';

                return $description.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : '');
            })
            ->schema([
                AdminStepUp::operationalPasswordField(),
                TextInput::make('member_id')->label('ID thành viên đã xác minh')->integer()->required()->exists('users', 'id'),
                Textarea::make('reason')->label('Bằng chứng / lý do đối soát')->required()->minLength(10)->maxLength(500),
            ])
            ->requiresConfirmation()
            ->action(function (CashbackOrder $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                try {
                    app(ShopeeReportImportService::class)->approveAttributionReview($record, User::findOrFail($data['member_id']), $admin, $data['reason']);
                    Notification::make()->title('Đã đối soát, tiền được ghi vào ví chờ duyệt')->success()->send();
                } catch (DomainException|ValidationException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()->title('Không thể đối soát người nhận. Vui lòng thử lại sau.')->danger()->send();

                    $action->halt();
                }
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCashbackOrders::route('/'),
            'view' => ViewCashbackOrder::route('/{record}'),
        ];
    }
}
