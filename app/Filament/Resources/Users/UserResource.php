<?php

namespace App\Filament\Resources\Users;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTableLayout;
use App\Filament\Support\MoneyInput;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;
use UnitEnum;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Tài chính & Thành viên';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Thành viên';

    protected static ?string $modelLabel = 'Thành viên';

    protected static ?string $pluralModelLabel = 'Thành viên';

    public static function canCreate(): bool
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

    public static function form(Schema $schema): Schema
    {
        return UserForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return UsersTable::configure($table);
    }

    public static function makeAdjustWalletAction(): Action
    {
        return Action::make('adjustWallet')
            ->label('Điều chỉnh ví')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('warning')
            ->modalHeading(fn (User $record): string => "Điều chỉnh ví — {$record->name} (u{$record->id})")
            ->modalDescription(fn (User $record): string => 'Số dư hiện tại — Chờ duyệt: '.number_format((int) $record->pending_balance, 0, ',', '.').'đ · Khả dụng: '.number_format((int) $record->available_balance, 0, ',', '.').'đ. Mọi thao tác đều được ghi vào sổ cái bất biến.'.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
            ->modalSubmitActionLabel('Xác nhận điều chỉnh')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Select::make('bucket')
                    ->label('Loại ví cần điều chỉnh')
                    ->options([
                        WalletTransaction::BUCKET_AVAILABLE => 'Ví Khả dụng',
                        WalletTransaction::BUCKET_PENDING => 'Ví Chờ duyệt',
                    ])
                    ->default(WalletTransaction::BUCKET_AVAILABLE)
                    ->required(),

                MoneyInput::make('amount_vnd')
                    ->label('Số tiền điều chỉnh (VNĐ)')
                    ->helperText('Nhập số dương (+) để cộng tiền, số âm (-) để trừ tiền. Ví dụ: 50000 hoặc -20000.')
                    ->numeric()
                    ->integer()
                    ->minValue(-WalletService::MAX_LEDGER_AMOUNT_VND)
                    ->maxValue(WalletService::MAX_LEDGER_AMOUNT_VND)
                    ->notIn([0])
                    ->required(),

                Textarea::make('note')
                    ->label('Lý do điều chỉnh (bắt buộc)')
                    ->placeholder('Ví dụ: Bù đơn bị thiếu #261210ABC theo yêu cầu CSKH')
                    ->required()
                    ->minLength(3)
                    ->maxLength(500),
            ])
            ->action(function (User $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                try {
                    $tx = app(WalletService::class)->adjustBalance(
                        $record,
                        (string) $data['bucket'],
                        (int) $data['amount_vnd'],
                        (string) $data['note'],
                        $admin,
                    );

                    $sign = $tx->amount_vnd > 0 ? '+' : '';
                    $amtFmt = $sign.number_format($tx->amount_vnd, 0, ',', '.').'đ';
                    $afterFmt = number_format($tx->balance_after, 0, ',', '.').'đ';
                    $bucketLabel = $tx->balance_bucket === WalletTransaction::BUCKET_PENDING ? 'Ví Chờ duyệt' : 'Ví Khả dụng';

                    Notification::make()
                        ->title('Đã điều chỉnh số dư thành công')
                        ->body("{$record->name} (u{$record->id}): {$bucketLabel} {$amtFmt} → Số dư mới: {$afterFmt} (Sổ cái #{$tx->id}).")
                        ->success()
                        ->send();
                } catch (DomainException|InvalidArgumentException|ValidationException $e) {
                    Notification::make()
                        ->title('Không thể điều chỉnh ví')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể điều chỉnh ví. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(
            parent::getNavigationItems(),
            static fn (): AdminLoadingRegion => UsersTable::loadingRegion(),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
