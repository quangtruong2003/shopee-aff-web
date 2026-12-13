<?php

namespace App\Filament\Resources\Withdrawals;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Withdrawals\Pages\ListWithdrawals;
use App\Filament\Resources\Withdrawals\Pages\ViewWithdrawal;
use App\Filament\Resources\Withdrawals\Schemas\WithdrawalInfolist;
use App\Filament\Resources\Withdrawals\Tables\WithdrawalsTable;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\WalletService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Throwable;
use UnitEnum;

class WithdrawalResource extends Resource
{
    protected static ?string $model = Withdrawal::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Tài chính';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Lệnh rút tiền';

    protected static ?string $modelLabel = 'Lệnh rút tiền';

    protected static ?string $pluralModelLabel = 'Lệnh rút tiền';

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
        $pendingCount = Withdrawal::query()
            ->where('status', Withdrawal::STATUS_PENDING)
            ->count();

        return $pendingCount > 0 ? (string) $pendingCount : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function infolist(Schema $schema): Schema
    {
        return WithdrawalInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return WithdrawalsTable::configure($table);
    }

    public static function makeVietQrApproveAction(): Action
    {
        return Action::make('vietqrApprove')
            ->label('VietQR & Duyệt')
            ->icon(Heroicon::OutlinedQrCode)
            ->color('success')
            ->visible(fn (Withdrawal $record): bool => $record->status === Withdrawal::STATUS_PENDING)
            ->modalHeading(fn (Withdrawal $record): string => "VietQR & Duyệt lệnh {$record->transfer_code}")
            ->modalDescription(fn (): ?string => AdminStepUp::graceNotice())
            ->modalWidth('3xl')
            ->modalContent(fn (Withdrawal $record): View => view('filament.partials.vietqr-preview', ['record' => $record]))
            ->modalSubmitActionLabel('Đã chuyển khoản')
            ->schema([
                AdminStepUp::passwordField(graceEligible: true),
                Textarea::make('admin_note')
                    ->label('Ghi chú chuyển khoản (không bắt buộc)')
                    ->placeholder('Ví dụ: Đã chuyển VCB mã giao dịch FT2612...')
                    ->maxLength(500),
            ])
            ->action(function (Withdrawal $record, array $data): void {
                self::handleApprove($record, $data['admin_note'] ?? null);
            });
    }

    public static function makeApproveAction(): Action
    {
        return Action::make('approve')
            ->label('Đã chuyển khoản')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Withdrawal $record): bool => $record->status === Withdrawal::STATUS_PENDING)
            ->modalHeading(fn (Withdrawal $record): string => "Xác nhận đã chuyển khoản — {$record->transfer_code}")
            ->modalDescription(fn (Withdrawal $record): string => 'Xác nhận bạn đã chuyển '.number_format((int) $record->net_amount_vnd, 0, ',', '.')."đ tới {$record->bankName()} — {$record->bank_account_number} ({$record->bank_account_name}). Hệ thống sẽ gửi thông báo Telegram tới thành viên nếu đã liên kết.".(AdminStepUp::graceNotice() ? ' '.AdminStepUp::graceNotice() : ''))
            ->modalSubmitActionLabel('Xác nhận đã chuyển khoản')
            ->schema([
                AdminStepUp::passwordField(graceEligible: true),
                Textarea::make('admin_note')
                    ->label('Ghi chú chuyển khoản (không bắt buộc)')
                    ->placeholder('Ví dụ: Đã chuyển VCB thành công')
                    ->maxLength(500),
            ])
            ->action(function (Withdrawal $record, array $data): void {
                self::handleApprove($record, $data['admin_note'] ?? null);
            });
    }

    public static function makeRejectAction(): Action
    {
        return Action::make('reject')
            ->label('Từ chối & Hoàn tiền')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Withdrawal $record): bool => $record->status === Withdrawal::STATUS_PENDING)
            ->modalHeading(fn (Withdrawal $record): string => "Từ chối lệnh rút {$record->transfer_code}")
            ->modalDescription(fn (Withdrawal $record): string => 'Hệ thống sẽ tự động hoàn lại '.number_format((int) $record->amount_vnd, 0, ',', '.').'đ về ví Khả dụng của thành viên và ghi nhận vào sổ cái bất biến.'.(AdminStepUp::graceNotice() ? ' '.AdminStepUp::graceNotice() : ''))
            ->modalSubmitActionLabel('Xác nhận từ chối & Hoàn tiền')
            ->schema([
                AdminStepUp::passwordField(graceEligible: true),
                Textarea::make('reason')
                    ->label('Lý do từ chối (bắt buộc)')
                    ->placeholder('Ví dụ: Sai tên chủ tài khoản ngân hàng, vui lòng cập nhật lại và gửi yêu cầu mới.')
                    ->required()
                    ->minLength(3)
                    ->maxLength(500),
            ])
            ->action(function (Withdrawal $record, array $data): void {
                /** @var User $admin */
                $admin = auth()->user();

                // Record only when the password was actually validated in this
                // request — see handleApprove() for the full rationale.
                if (! AdminStepUp::hasFreshProof($admin)) {
                    AdminStepUp::recordProof($admin);
                }

                try {
                    app(WalletService::class)->rejectWithdrawal($record, $admin, (string) $data['reason']);
                    $record->refresh();

                    Notification::make()
                        ->title("Đã từ chối lệnh {$record->transfer_code}")
                        ->body('Đã hoàn '.number_format((int) $record->amount_vnd, 0, ',', '.').'đ về ví Khả dụng của thành viên.')
                        ->success()
                        ->send();
                } catch (DomainException $e) {
                    Notification::make()
                        ->title('Không thể từ chối lệnh rút')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể từ chối lệnh rút. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();
                }
            });
    }

    private static function handleApprove(Withdrawal $record, ?string $adminNote): void
    {
        /** @var User $admin */
        $admin = auth()->user();

        // Record only when the password was actually validated in this
        // request: on the password path no fresh proof exists (absent or
        // stale-cleared during validation); on the grace-skip path a fresh
        // proof exists and must NOT be refreshed (fixed 10-min window).
        if (! AdminStepUp::hasFreshProof($admin)) {
            AdminStepUp::recordProof($admin);
        }

        try {
            app(WalletService::class)->approveWithdrawal($record, $admin, $adminNote);
            $record->refresh();

            Notification::make()
                ->title("Đã duyệt chuyển khoản — {$record->transfer_code}")
                ->body('Lệnh rút '.number_format((int) $record->net_amount_vnd, 0, ',', '.').'đ đã được đánh dấu hoàn tất.')
                ->success()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title('Không thể duyệt lệnh rút')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } catch (Throwable $e) {
            report($e);

            Notification::make()
                ->title('Không thể duyệt lệnh rút. Vui lòng thử lại sau.')
                ->danger()
                ->send();
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWithdrawals::route('/'),
            'view' => ViewWithdrawal::route('/{record}'),
        ];
    }
}
