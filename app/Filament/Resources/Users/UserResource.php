<?php

namespace App\Filament\Resources\Users;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Throwable;
use UnitEnum;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Thành viên';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Người dùng';

    protected static ?string $modelLabel = 'Người dùng';

    protected static ?string $pluralModelLabel = 'Người dùng';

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
            ->modalDescription(fn (User $record): string => 'Số dư hiện tại — Chờ duyệt: '.number_format((int) $record->pending_balance, 0, ',', '.').'đ · Khả dụng: '.number_format((int) $record->available_balance, 0, ',', '.').'đ. Mọi thao tác đều được ghi vào sổ cái bất biến.'.(AdminStepUp::graceNotice() ? ' '.AdminStepUp::graceNotice() : ''))
            ->modalSubmitActionLabel('Xác nhận điều chỉnh')
            ->schema([
                AdminStepUp::passwordField(graceEligible: true),
                Select::make('bucket')
                    ->label('Loại ví cần điều chỉnh')
                    ->options([
                        WalletTransaction::BUCKET_AVAILABLE => 'Ví Khả dụng (available)',
                        WalletTransaction::BUCKET_PENDING => 'Ví Chờ duyệt (pending)',
                    ])
                    ->default(WalletTransaction::BUCKET_AVAILABLE)
                    ->required(),

                TextInput::make('amount_vnd')
                    ->label('Số tiền điều chỉnh (VNĐ)')
                    ->helperText('Nhập số dương (+) để cộng tiền, số âm (-) để trừ tiền. Ví dụ: 50000 hoặc -20000.')
                    ->numeric()
                    ->integer()
                    ->notIn([0])
                    ->required(),

                Textarea::make('note')
                    ->label('Lý do điều chỉnh (bắt buộc)')
                    ->placeholder('Ví dụ: Bù đơn bị thiếu #261210ABC theo yêu cầu CSKH')
                    ->required()
                    ->minLength(3)
                    ->maxLength(500),
            ])
            ->action(function (User $record, array $data): void {
                /** @var User $admin */
                $admin = auth()->user();

                // Record only when the password was actually validated in this
                // request: on the grace-skip path a fresh proof exists and
                // must NOT be refreshed (fixed 10-min window, no sliding).
                if (! AdminStepUp::hasFreshProof($admin)) {
                    AdminStepUp::recordProof($admin);
                }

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
                } catch (DomainException|InvalidArgumentException $e) {
                    Notification::make()
                        ->title('Không thể điều chỉnh ví')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể điều chỉnh ví. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();
                }
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
