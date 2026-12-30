<?php

namespace App\Filament\Resources\Withdrawals;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Withdrawals\Pages\ListWithdrawals;
use App\Filament\Resources\Withdrawals\Pages\ViewWithdrawal;
use App\Filament\Resources\Withdrawals\Schemas\WithdrawalInfolist;
use App\Filament\Resources\Withdrawals\Tables\WithdrawalsTable;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\AdminAuditLogService;
use App\Services\AdminNavigationBadgeService;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnitEnum;

class WithdrawalResource extends Resource
{
    protected static ?string $model = Withdrawal::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Tài chính & Thành viên';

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
        $pendingCount = AdminNavigationBadgeService::pendingWithdrawalsCount();

        return $pendingCount > 0 ? "{$pendingCount} lệnh" : null;
    }

    public static function getNavigationBadgeTooltip(): string
    {
        $pendingCount = AdminNavigationBadgeService::pendingWithdrawalsCount();

        return $pendingCount > 0 ? "{$pendingCount} lệnh rút đang chờ duyệt" : 'Không có lệnh rút chờ duyệt';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * @return Builder<Withdrawal>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'user:id,name,created_at,available_balance,bank_account_hash,referral_frozen,referral_frozen_reason,referral_tier,withdrawal_locked,referred_by_user_id',
            'processor:id,name',
        ]);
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
            ->label('Đánh dấu đã chuyển')
            ->icon(Heroicon::OutlinedQrCode)
            ->color('success')
            ->visible(fn (Withdrawal $record): bool => $record->status === Withdrawal::STATUS_PENDING)
            ->modalHeading(fn (Withdrawal $record): string => "Đánh dấu đã chuyển — {$record->transfer_code}")
            ->modalDescription(fn (Withdrawal $record): string => self::approveDescription($record))
            ->modalWidth('3xl')
            ->modalContent(fn (Withdrawal $record): View => view('filament.partials.vietqr-preview', ['record' => $record]))
            ->modalSubmitActionLabel('Xác nhận đã chuyển')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Textarea::make('admin_note')
                    ->label('Ghi chú chuyển khoản (không bắt buộc)')
                    ->placeholder('Ví dụ: Đã chuyển VCB mã giao dịch FT2612...')
                    ->maxLength(500),
            ])
            ->action(function (Withdrawal $record, array $data, Action $action): void {
                self::handleApprove($record, $data['admin_note'] ?? null, $data['confirmation_password'] ?? null, $action);
            });
    }

    public static function makeApproveAction(): Action
    {
        return Action::make('approve')
            ->label('Đánh dấu đã chuyển')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Withdrawal $record): bool => $record->status === Withdrawal::STATUS_PENDING)
            ->modalHeading(fn (Withdrawal $record): string => "Đánh dấu đã chuyển — {$record->transfer_code}")
            ->modalDescription(fn (Withdrawal $record): string => self::approveDescription($record))
            ->modalWidth('3xl')
            ->modalContent(fn (Withdrawal $record): View => view('filament.partials.vietqr-preview', ['record' => $record]))
            ->modalSubmitActionLabel('Xác nhận đã chuyển')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Textarea::make('admin_note')
                    ->label('Ghi chú chuyển khoản (không bắt buộc)')
                    ->placeholder('Ví dụ: Đã chuyển VCB thành công')
                    ->maxLength(500),
            ])
            ->action(function (Withdrawal $record, array $data, Action $action): void {
                self::handleApprove($record, $data['admin_note'] ?? null, $data['confirmation_password'] ?? null, $action);
            });
    }

    private static function approveDescription(Withdrawal $record): string
    {
        $notice = AdminStepUp::operationalGraceNotice();

        return 'Xác nhận bạn đã thực hiện chuyển khoản bên ngoài ngân hàng tới '
            .$record->bankName().' — '.$record->bank_account_number.' ('.$record->bank_account_name.'). '
            .'Thao tác này chỉ ghi nhận lệnh đã chuyển với số thực chuyển '
            .number_format((int) $record->net_amount_vnd, 0, ',', '.').'đ; hệ thống không tự chuyển tiền. '
            .'Hồ sơ sẽ chuyển sang trạng thái Đã chuyển khoản và gửi thông báo Telegram tới thành viên nếu đã liên kết.'
            .($notice ? ' '.$notice : '');
    }

    public static function makeRejectAction(): Action
    {
        return Action::make('reject')
            ->label('Từ chối & Hoàn tiền')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Withdrawal $record): bool => $record->status === Withdrawal::STATUS_PENDING)
            ->modalHeading(fn (Withdrawal $record): string => "Từ chối lệnh rút {$record->transfer_code}")
            ->modalDescription(fn (Withdrawal $record): string => 'Hệ thống sẽ chuyển lệnh sang trạng thái Đã từ chối, tự động hoàn lại '.number_format((int) $record->amount_vnd, 0, ',', '.').'đ về ví Khả dụng của thành viên, ghi nhận vào sổ cái bất biến và gửi thông báo Telegram nếu thành viên đã liên kết.'.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
            ->modalSubmitActionLabel('Xác nhận từ chối & hoàn ví')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Textarea::make('reason')
                    ->label('Lý do từ chối (bắt buộc)')
                    ->placeholder('Ví dụ: Sai tên chủ tài khoản ngân hàng, vui lòng cập nhật lại và gửi yêu cầu mới.')
                    ->required()
                    ->minLength(3)
                    ->maxLength(500),
            ])
            ->action(function (Withdrawal $record, array $data, Action $action): void {
                /** @var User|null $admin */
                $admin = auth('admin')->user() ?? auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                $record->refresh();
                if ($record->status !== Withdrawal::STATUS_PENDING) {
                    Notification::make()
                        ->title('Lệnh rút đã được xử lý trước đó')
                        ->body('Trạng thái hiện tại: '.$record->statusLabel().'. Tải lại danh sách để xem dữ liệu mới nhất.')
                        ->warning()
                        ->send();

                    $action->halt();

                    return;
                }

                $previousStatus = $record->status;

                try {
                    app(WalletService::class)->rejectWithdrawal($record, $admin, (string) $data['reason']);
                    $record->refresh();

                    if ($record->status === Withdrawal::STATUS_REJECTED) {
                        app(AdminAuditLogService::class)->record(
                            action: 'withdrawal.rejected',
                            admin: $admin,
                            subject: $record,
                            oldValues: ['status' => $previousStatus],
                            newValues: [
                                'status' => $record->status,
                                'user_id' => $record->user_id,
                                'transfer_code' => $record->transfer_code,
                                'amount_vnd' => (int) $record->amount_vnd,
                                'processed_by' => $record->processed_by,
                                'processed_at' => $record->processed_at?->toIso8601String(),
                            ],
                            reason: filled($data['reason'] ?? null) ? trim((string) $data['reason']) : null,
                        );
                    }

                    Notification::make()
                        ->title("Đã từ chối lệnh {$record->transfer_code}")
                        ->body('Đã hoàn '.number_format((int) $record->amount_vnd, 0, ',', '.').'đ về ví Khả dụng của thành viên.')
                        ->success()
                        ->send();
                } catch (DomainException|ValidationException $e) {
                    $record->refresh();
                    Notification::make()
                        ->title('Không thể từ chối lệnh rút')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể từ chối lệnh rút. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    private static function handleApprove(Withdrawal $record, ?string $adminNote, ?string $password, Action $action): void
    {
        /** @var User|null $admin */
        $admin = auth('admin')->user() ?? auth()->user();
        abort_unless($admin instanceof User && $admin->is_admin, 403);

        AdminStepUp::confirmOperation($admin, $password);

        $record->refresh();
        if ($record->status !== Withdrawal::STATUS_PENDING) {
            Notification::make()
                ->title('Lệnh rút đã được xử lý trước đó')
                ->body('Trạng thái hiện tại: '.$record->statusLabel().'. Tải lại danh sách để xem dữ liệu mới nhất.')
                ->warning()
                ->send();

            $action->halt();

            return;
        }

        $previousStatus = $record->status;

        try {
            app(WalletService::class)->approveWithdrawal($record, $admin, $adminNote);
            $record->refresh();

            if ($record->status === Withdrawal::STATUS_PAID) {
                app(AdminAuditLogService::class)->record(
                    action: 'withdrawal.approved',
                    admin: $admin,
                    subject: $record,
                    oldValues: ['status' => $previousStatus],
                    newValues: [
                        'status' => $record->status,
                        'user_id' => $record->user_id,
                        'transfer_code' => $record->transfer_code,
                        'amount_vnd' => (int) $record->amount_vnd,
                        'fee_vnd' => (int) $record->fee_vnd,
                        'net_amount_vnd' => (int) $record->net_amount_vnd,
                        'processed_by' => $record->processed_by,
                        'processed_at' => $record->processed_at?->toIso8601String(),
                    ],
                    reason: filled($adminNote) ? trim($adminNote) : null,
                );
            }

            Notification::make()
                ->title("Đã duyệt chuyển khoản — {$record->transfer_code}")
                ->body('Lệnh rút '.number_format((int) $record->net_amount_vnd, 0, ',', '.').'đ đã được đánh dấu hoàn tất.')
                ->success()
                ->send();
        } catch (DomainException|ValidationException $e) {
            $record->refresh();
            Notification::make()
                ->title('Không thể duyệt lệnh rút')
                ->body($e->getMessage())
                ->danger()
                ->send();

            $action->halt();
        } catch (Throwable $e) {
            $record->refresh();
            report($e);

            Notification::make()
                ->title('Không thể duyệt lệnh rút. Vui lòng thử lại sau.')
                ->danger()
                ->send();

            $action->halt();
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
