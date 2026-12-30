<?php

namespace App\Filament\Resources\Referrals;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Referrals\Pages\ListReferrals;
use App\Filament\Resources\Referrals\Pages\ViewReferral;
use App\Filament\Resources\Referrals\Schemas\ReferralInfolist;
use App\Filament\Resources\Referrals\Tables\ReferralsTable;
use App\Models\AppSetting;
use App\Models\Referral;
use App\Models\User;
use App\Services\AdminNavigationBadgeService;
use App\Services\ReferralService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;
use UnitEnum;

class ReferralResource extends Resource
{
    protected static ?string $model = Referral::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static string|UnitEnum|null $navigationGroup = 'Giới thiệu & VIP';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Lượt giới thiệu';

    protected static ?string $modelLabel = 'Lượt giới thiệu';

    protected static ?string $pluralModelLabel = 'Lượt giới thiệu';

    public static function shouldRegisterNavigation(): bool
    {
        return AppSetting::current()->isReferralEnabled()
            || Referral::query()->exists();
    }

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
        $flaggedCount = method_exists(AdminNavigationBadgeService::class, 'flaggedReferralsCount')
            ? (int) AdminNavigationBadgeService::flaggedReferralsCount()
            : Referral::query()->where('fraud_status', Referral::FRAUD_FLAGGED)->count();

        return $flaggedCount > 0 ? "{$flaggedCount} hồ sơ" : null;
    }

    public static function getNavigationBadgeTooltip(): string
    {
        $flaggedCount = method_exists(AdminNavigationBadgeService::class, 'flaggedReferralsCount')
            ? (int) AdminNavigationBadgeService::flaggedReferralsCount()
            : Referral::query()->where('fraud_status', Referral::FRAUD_FLAGGED)->count();

        return $flaggedCount > 0 ? "{$flaggedCount} hồ sơ giới thiệu cần kiểm duyệt" : 'Không có hồ sơ giới thiệu cần kiểm duyệt';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    /**
     * @return Builder<Referral>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'referrer:id,name,referral_code,referral_tier,referral_frozen,referral_frozen_reason',
            'referredUser:id,name,email,created_at',
            'reviewer:id,name',
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ReferralInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ReferralsTable::configure($table);
    }

    public static function sourceLabel(?string $source): string
    {
        return match (strtolower(trim((string) $source))) {
            'web' => 'Web',
            'google' => 'Google',
            'telegram' => 'Telegram',
            'manual' => 'Nhập mã thủ công',
            default => filled($source) ? (string) $source : '—',
        };
    }

    /**
     * @param  array<int, string>|null  $flags
     */
    public static function formatRiskFlags(?array $flags): ?string
    {
        if (! is_array($flags) || $flags === []) {
            return null;
        }

        $labels = [];
        foreach ($flags as $flag) {
            if (! is_string($flag) || trim($flag) === '') {
                continue;
            }

            $labels[] = match ($flag) {
                'self_referral' => 'Tự giới thiệu',
                'same_canonical_email' => 'Trùng email chuẩn hóa',
                'same_google_id' => 'Trùng tài khoản Google',
                'same_telegram_id' => 'Trùng tài khoản Telegram',
                'circular_referral_loop' => 'Vòng lặp giới thiệu chéo',
                'referrer_frozen' => 'Người mời đang đóng băng',
                'referrer_withdrawal_locked' => 'Người mời bị khóa rút tiền',
                'same_signup_ip' => 'Trùng IP đăng ký',
                'ip_velocity_exceeded' => 'Vượt ngưỡng IP 24h',
                'same_signup_device' => 'Trùng thiết bị đăng ký',
                'device_reused_24h' => 'Thiết bị lặp lại trong 24h',
                'same_bank_account' => 'Trùng tài khoản ngân hàng',
                default => $flag,
            };
        }

        return $labels !== [] ? implode(' · ', $labels) : null;
    }

    public static function makeApproveFlaggedAction(): Action
    {
        return Action::make('approveFlagged')
            ->label('Duyệt hợp lệ')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Referral $record): bool => $record->fraud_status === Referral::FRAUD_FLAGGED || $record->status === Referral::STATUS_FLAGGED)
            ->modalHeading(fn (Referral $record): string => "Duyệt hợp lệ lượt giới thiệu #{$record->id}")
            ->modalDescription(fn (): string => 'Gỡ cờ cảnh báo gian lận để lượt giới thiệu này được ghi nhận và tính hoa hồng bình thường.'.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
            ->modalSubmitActionLabel('Xác nhận duyệt hợp lệ')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Textarea::make('note')
                    ->label('Ghi chú kiểm duyệt (không bắt buộc)')
                    ->placeholder('Ví dụ: Đã đối chiếu thiết bị và đơn hàng thực tế hợp lệ')
                    ->maxLength(500),
            ])
            ->action(function (Referral $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                try {
                    app(ReferralService::class)->approveFlaggedReferral(
                        $record,
                        $admin,
                        filled($data['note'] ?? null) ? (string) $data['note'] : null,
                    );
                    $record->refresh();
                    AdminNavigationBadgeService::flush();

                    Notification::make()
                        ->title("Đã duyệt hợp lệ lượt giới thiệu #{$record->id}")
                        ->body('Trạng thái kiểm duyệt đã được chuyển sang Hợp lệ và ghi nhận nhật ký hệ thống.')
                        ->success()
                        ->send();
                } catch (PDOException $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể duyệt lượt giới thiệu. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (DomainException|RuntimeException|InvalidArgumentException|ValidationException $e) {
                    Notification::make()
                        ->title('Không thể duyệt lượt giới thiệu')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể duyệt lượt giới thiệu. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    public static function makeRejectFraudAction(): Action
    {
        return Action::make('rejectFraud')
            ->label('Từ chối gian lận')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Referral $record): bool => $record->status !== Referral::STATUS_REJECTED_FRAUD)
            ->modalHeading(fn (Referral $record): string => "Từ chối gian lận lượt giới thiệu #{$record->id}")
            ->modalDescription(fn (): string => 'Hệ thống sẽ đánh dấu gian lận và tự động thu hồi toàn bộ hoa hồng giới thiệu chưa bị thu hồi gắn với lượt giới thiệu này.'.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
            ->modalSubmitActionLabel('Xác nhận từ chối gian lận')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Textarea::make('reason')
                    ->label('Lý do từ chối gian lận (bắt buộc)')
                    ->placeholder('Ví dụ: Trùng tài khoản ngân hàng và thiết bị đăng ký hàng loạt')
                    ->required()
                    ->minLength(3)
                    ->maxLength(500),
            ])
            ->action(function (Referral $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                try {
                    app(ReferralService::class)->rejectFraudReferral(
                        $record,
                        $admin,
                        (string) $data['reason'],
                    );
                    $record->refresh();
                    AdminNavigationBadgeService::flush();

                    Notification::make()
                        ->title("Đã từ chối gian lận lượt giới thiệu #{$record->id}")
                        ->body('Toàn bộ hoa hồng liên quan đã được thu hồi và ghi nhật ký kiểm toán.')
                        ->success()
                        ->send();
                } catch (PDOException $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể từ chối lượt giới thiệu. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (DomainException|RuntimeException|InvalidArgumentException|ValidationException $e) {
                    Notification::make()
                        ->title('Không thể từ chối lượt giới thiệu')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể từ chối lượt giới thiệu. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    public static function makeToggleFreezeReferrerAction(): Action
    {
        return Action::make('toggleFreezeReferrer')
            ->label(fn (Referral $record): string => $record->referrer?->isReferralFrozen() ? 'Mở băng người mời' : 'Đóng băng người mời')
            ->icon(fn (Referral $record): Heroicon => $record->referrer?->isReferralFrozen() ? Heroicon::OutlinedLockOpen : Heroicon::OutlinedLockClosed)
            ->color(fn (Referral $record): string => $record->referrer?->isReferralFrozen() ? 'success' : 'warning')
            ->visible(fn (Referral $record): bool => $record->referrer !== null)
            ->modalHeading(fn (Referral $record): string => ($record->referrer?->isReferralFrozen() ? 'Mở băng người mời' : 'Đóng băng người mời').' — '.($record->referrer?->name ?? "#{$record->referrer_id}"))
            ->modalDescription(fn (Referral $record): string => ($record->referrer?->isReferralFrozen()
                ? 'Khôi phục quyền nhận và mở khóa hoa hồng giới thiệu cho người mời này.'
                : 'Tạm khóa ghi nhận và mở khóa hoa hồng giới thiệu đến hạn của người mời để kiểm tra gian lận (không khóa quyền rút tiền hoàn đơn Shopee hợp lệ).')
                .(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
            ->modalSubmitActionLabel(fn (Referral $record): string => $record->referrer?->isReferralFrozen() ? 'Xác nhận mở băng' : 'Xác nhận đóng băng')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Textarea::make('reason')
                    ->label('Lý do đóng băng / mở băng (bắt buộc)')
                    ->placeholder('Ví dụ: Nghi vấn tự giới thiệu nhiều tài khoản trùng STK ngân hàng')
                    ->required()
                    ->minLength(3)
                    ->maxLength(255),
            ])
            ->action(function (Referral $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                $referrer = $record->referrer ?? User::query()->find($record->referrer_id);
                if (! $referrer instanceof User) {
                    Notification::make()
                        ->title('Không tìm thấy tài khoản người mời.')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                $targetFrozen = ! $referrer->isReferralFrozen();

                try {
                    app(ReferralService::class)->setReferrerFrozen(
                        $referrer,
                        $targetFrozen,
                        $admin,
                        (string) $data['reason'],
                    );
                    $record->unsetRelation('referrer');
                    $record->load('referrer:id,name,referral_code,referral_tier,referral_frozen,referral_frozen_reason');

                    Notification::make()
                        ->title($targetFrozen ? "Đã đóng băng người mời {$referrer->name}" : "Đã mở băng người mời {$referrer->name}")
                        ->body('Trạng thái đóng băng đã được cập nhật và lưu vào nhật ký quản trị.')
                        ->success()
                        ->send();
                } catch (PDOException $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể cập nhật trạng thái đóng băng. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (DomainException|RuntimeException|InvalidArgumentException|ValidationException $e) {
                    Notification::make()
                        ->title('Không thể cập nhật trạng thái đóng băng')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể cập nhật trạng thái đóng băng. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReferrals::route('/'),
            'view' => ViewReferral::route('/{record}'),
        ];
    }
}
