<?php

namespace App\Filament\Resources\CashbackOrders;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\CashbackOrders\Pages\ListCashbackOrders;
use App\Filament\Resources\CashbackOrders\Pages\ViewCashbackOrder;
use App\Filament\Resources\CashbackOrders\Schemas\CashbackOrderInfolist;
use App\Filament\Resources\CashbackOrders\Tables\CashbackOrdersTable;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Services\AdminNavigationBadgeService;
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

        return $readyCount > 0 ? (string) $readyCount : null;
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
        return parent::getEloquentQuery()->with([
            'user:id,name',
            'convertedLink:id,sub_id,affiliate_link',
            'importBatch:id,filename',
        ]);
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
            ->label('Chốt kỳ & Mở khóa tiền')
            ->icon(Heroicon::OutlinedLockOpen)
            ->color('success')
            ->visible(fn (CashbackOrder $record): bool => $record->payout_status === CashbackOrder::PAYOUT_READY && $record->user_id !== null)
            ->requiresConfirmation()
            ->modalHeading('Chốt kỳ & Mở khóa tiền hoàn')
            ->modalDescription(function (CashbackOrder $record): string {
                $remaining = max(0, (int) $record->cashback_amount_vnd - (int) $record->unlocked_amount_vnd);
                $amtFmt = number_format($remaining, 0, ',', '.').'đ';
                $member = $record->user ? "{$record->user->name} (u{$record->user_id})" : "u{$record->user_id}";
                $description = "Chuyển {$amtFmt} của đơn #{$record->order_id} từ ví Chờ duyệt sang ví Khả dụng cho {$member}?";

                return $description.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : '');
            })
            ->modalSubmitActionLabel('Xác nhận mở khóa')
            ->schema([AdminStepUp::operationalPasswordField()])
            ->action(function (CashbackOrder $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                try {
                    $unlocked = app(WalletService::class)->unlockOrder($record, $admin);

                    if ($unlocked) {
                        Notification::make()
                            ->title('Đã mở khóa tiền hoàn thành công')
                            ->body("Đơn #{$record->order_id} đã được chuyển sang ví Khả dụng.")
                            ->success()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('Đơn không đủ điều kiện mở khóa')
                            ->body("Đơn #{$record->order_id} đã được xử lý trước đó hoặc không ở trạng thái Chờ chốt kỳ.")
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

    public static function makeReviewAttributionAction(): Action
    {
        return Action::make('reviewAttribution')
            ->label('Xác minh người nhận hoàn tiền')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('warning')
            ->visible(fn (CashbackOrder $record): bool => $record->attribution_review && $record->user_id === null)
            ->schema([
                AdminStepUp::operationalPasswordField(),
                TextInput::make('member_id')->label('ID thành viên đã xác minh')->integer()->required()->exists('users', 'id'),
                Textarea::make('reason')->label('Bằng chứng / lý do đối soát')->required()->minLength(10)->maxLength(500),
            ])
            ->modalDescription(fn (): ?string => AdminStepUp::operationalGraceNotice())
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
