<?php

namespace App\Filament\Resources\ReferralCommissions;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\ReferralCommissions\Pages\ListReferralCommissions;
use App\Filament\Resources\ReferralCommissions\Pages\ViewReferralCommission;
use App\Filament\Resources\ReferralCommissions\Schemas\ReferralCommissionInfolist;
use App\Filament\Resources\ReferralCommissions\Tables\ReferralCommissionsTable;
use App\Models\AppSetting;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Services\AdminAuditLogService;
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

class ReferralCommissionResource extends Resource
{
    protected static ?string $model = ReferralCommission::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static string|UnitEnum|null $navigationGroup = 'Giới thiệu & VIP';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Hoa hồng giới thiệu';

    protected static ?string $modelLabel = 'Hoa hồng giới thiệu';

    protected static ?string $pluralModelLabel = 'Hoa hồng giới thiệu';

    public static function shouldRegisterNavigation(): bool
    {
        return AppSetting::current()->isReferralEnabled()
            || ReferralCommission::query()->exists();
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
        $holdingCount = method_exists(AdminNavigationBadgeService::class, 'holdingReferralCommissionsCount')
            ? (int) AdminNavigationBadgeService::holdingReferralCommissionsCount()
            : ReferralCommission::query()->where('status', ReferralCommission::STATUS_HOLDING)->count();

        return $holdingCount > 0 ? "{$holdingCount} khoản" : null;
    }

    public static function getNavigationBadgeTooltip(): string
    {
        $holdingCount = method_exists(AdminNavigationBadgeService::class, 'holdingReferralCommissionsCount')
            ? (int) AdminNavigationBadgeService::holdingReferralCommissionsCount()
            : ReferralCommission::query()->where('status', ReferralCommission::STATUS_HOLDING)->count();

        return $holdingCount > 0 ? "{$holdingCount} khoản hoa hồng giới thiệu đang tạm giữ" : 'Không có khoản hoa hồng giới thiệu tạm giữ';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'info';
    }

    /**
     * @return Builder<ReferralCommission>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'referrer:id,name,referral_tier,referral_frozen',
            'referredUser:id,name',
            'reverser:id,name',
            'referral:id,referral_code_used,status,fraud_status',
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ReferralCommissionInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ReferralCommissionsTable::configure($table);
    }

    public static function makeReverseCommissionAction(): Action
    {
        return Action::make('reverseCommission')
            ->label('Thu hồi hoa hồng')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn (ReferralCommission $record): bool => $record->status !== ReferralCommission::STATUS_REVERSED)
            ->modalHeading(fn (ReferralCommission $record): string => "Thu hồi hoa hồng giới thiệu #{$record->id}")
            ->modalDescription(fn (ReferralCommission $record): string => 'Thu hồi '.number_format((int) $record->commission_vnd, 0, ',', '.').'đ từ ví người mời và ghi nhận bút toán đảo chiều vào sổ cái bất biến (có thể tạo số dư âm nếu đã rút).'.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
            ->modalSubmitActionLabel('Xác nhận thu hồi')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Textarea::make('reason')
                    ->label('Lý do thu hồi hoa hồng (bắt buộc)')
                    ->placeholder('Ví dụ: Gian lận đơn ảo hoặc hoàn hàng sau đối soát Shopee')
                    ->required()
                    ->minLength(3)
                    ->maxLength(500),
            ])
            ->action(function (ReferralCommission $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                try {
                    app(ReferralService::class)->reverseCommissionByAdmin(
                        $record,
                        $admin,
                        (string) $data['reason'],
                    );
                    $record->refresh();
                    AdminNavigationBadgeService::flush();

                    Notification::make()
                        ->title("Đã thu hồi hoa hồng #{$record->id}")
                        ->body('Đã ghi sổ cái đảo chiều '.number_format((int) $record->commission_vnd, 0, ',', '.').'đ và lưu nhật ký kiểm toán.')
                        ->success()
                        ->send();
                } catch (PDOException $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể thu hồi hoa hồng. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (DomainException|RuntimeException|InvalidArgumentException|ValidationException $e) {
                    Notification::make()
                        ->title('Không thể thu hồi hoa hồng')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể thu hồi hoa hồng. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    public static function makeReleaseMaturedAction(): Action
    {
        return Action::make('releaseMatured')
            ->label('Mở khóa hoa hồng đến hạn')
            ->icon(Heroicon::OutlinedLockOpen)
            ->color('success')
            ->modalHeading('Mở khóa hoa hồng giới thiệu đến hạn')
            ->modalDescription(fn (): string => 'Hệ thống sẽ kiểm tra lại điều kiện chống gian lận, trạng thái đóng băng và nguồn đơn hợp lệ, sau đó chuyển toàn bộ khoản hoa hồng tạm giữ đã đến hạn sang ví Khả dụng.'.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
            ->modalSubmitActionLabel('Chạy mở khóa ngay')
            ->schema([
                AdminStepUp::operationalPasswordField(),
            ])
            ->action(function (array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                try {
                    $releasedCount = app(ReferralService::class)->releaseMaturedCommissions();
                    AdminNavigationBadgeService::flush();

                    app(AdminAuditLogService::class)->record(
                        action: 'referral.matured_released',
                        admin: $admin,
                        subject: null,
                        oldValues: null,
                        newValues: ['released_count' => $releasedCount],
                        reason: 'Quản trị viên kích hoạt mở khóa hoa hồng giới thiệu đến hạn',
                    );

                    if ($releasedCount > 0) {
                        Notification::make()
                            ->title("Đã mở khóa {$releasedCount} khoản hoa hồng đến hạn")
                            ->body('Tiền hoa hồng đã được chuyển sang ví Khả dụng của người giới thiệu.')
                            ->success()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('Không có khoản hoa hồng nào đủ điều kiện mở khóa')
                            ->body('Các khoản đang tạm giữ chưa đến hạn hoặc đang chờ kiểm duyệt rủi ro.')
                            ->info()
                            ->send();
                    }
                } catch (PDOException $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể chạy mở khóa hoa hồng. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (DomainException|RuntimeException|InvalidArgumentException|ValidationException $e) {
                    Notification::make()
                        ->title('Không thể chạy mở khóa hoa hồng')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể chạy mở khóa hoa hồng. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReferralCommissions::route('/'),
            'view' => ViewReferralCommission::route('/{record}'),
        ];
    }
}
