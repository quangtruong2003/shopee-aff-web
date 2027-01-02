<?php

namespace App\Filament\Resources\VipSubscriptions;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\VipSubscriptions\Pages\ListVipSubscriptions;
use App\Filament\Resources\VipSubscriptions\Pages\ViewVipSubscription;
use App\Filament\Resources\VipSubscriptions\Schemas\VipSubscriptionInfolist;
use App\Filament\Resources\VipSubscriptions\Tables\VipSubscriptionsTable;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTableLayout;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\VipSubscription;
use App\Services\AdminNavigationBadgeService;
use App\Services\VipService;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;
use UnitEnum;

class VipSubscriptionResource extends Resource
{
    protected static ?string $model = VipSubscription::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Giới thiệu & VIP';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Đơn & Gói VIP';

    protected static ?string $modelLabel = 'Đơn VIP';

    protected static ?string $pluralModelLabel = 'Đơn & Gói VIP';

    public static function shouldRegisterNavigation(): bool
    {
        return AppSetting::current()->isVipEnabled()
            || VipSubscription::query()->exists();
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
        $pendingCount = method_exists(AdminNavigationBadgeService::class, 'pendingVipSubscriptionsCount')
            ? (int) AdminNavigationBadgeService::pendingVipSubscriptionsCount()
            : VipSubscription::query()->where('status', VipSubscription::STATUS_PENDING_PAYMENT)->count();

        return $pendingCount > 0 ? (string) $pendingCount : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * @return Builder<VipSubscription>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'user:id,name,email',
            'plan:id,name,slug,duration_days',
            'promoCode:id,code',
            'approver:id,name',
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return VipSubscriptionInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return VipSubscriptionsTable::configure($table);
    }

    private static function isPendingVietQr(VipSubscription $record): bool
    {
        return $record->status === VipSubscription::STATUS_PENDING_PAYMENT
            && $record->payment_method === VipSubscription::METHOD_VIETQR;
    }

    public static function isRecoverableExpiredVietQr(VipSubscription $record): bool
    {
        return $record->status === VipSubscription::STATUS_EXPIRED
            && $record->payment_method === VipSubscription::METHOD_VIETQR
            && $record->starts_at === null
            && $record->ends_at === null;
    }

    public static function makeApproveVietQrAction(): Action
    {
        return Action::make('approveVietQr')
            ->label(fn (VipSubscription $record): string => self::isRecoverableExpiredVietQr($record) ? 'Duyệt ngoại lệ' : 'Duyệt VietQR')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (VipSubscription $record): bool => self::isPendingVietQr($record) || self::isRecoverableExpiredVietQr($record))
            ->modalHeading(fn (VipSubscription $record): string => (self::isRecoverableExpiredVietQr($record) ? 'Duyệt ngoại lệ đơn VIP hết hạn — ' : 'Duyệt đơn VIP VietQR — ').($record->transfer_code ?: "#{$record->id}"))
            ->modalDescription(function (VipSubscription $record): string {
                $amount = number_format((int) $record->paid_amount_vnd, 0, ',', '.').'đ';
                $planName = $record->plan?->name ?? 'VIP';
                $grace = AdminStepUp::operationalGraceNotice();
                $suffix = $grace ? ' '.$grace : '';

                if (self::isRecoverableExpiredVietQr($record)) {
                    return "CẢNH BÁO: đơn VietQR này đã tự động hết hạn sau 24 giờ chưa nhận thanh toán (mã KM đã được trả lại nếu có). Chỉ duyệt ngoại lệ nếu đã đối chiếu sao kê và xác nhận khách đã chuyển đủ {$amount} cho gói {$planName}. Hệ thống sẽ kích hoạt/cộng dồn thời hạn VIP, áp dụng lại mã KM, ghi nhận hoa hồng giới thiệu tiền mặt (nếu có) và lưu nhật ký kiểm toán ngoại lệ.{$suffix}";
                }

                return "Xác nhận đã nhận {$amount} cho gói {$planName}. Hệ thống sẽ kích hoạt/cộng dồn thời hạn VIP, ghi nhận hoa hồng giới thiệu tiền mặt (nếu có) và lưu nhật ký kiểm toán.{$suffix}";
            })
            ->modalSubmitActionLabel('Xác nhận đã nhận tiền & Kích hoạt VIP')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Textarea::make('note')
                    ->label('Ghi chú đối soát (không bắt buộc)')
                    ->placeholder('Ví dụ: Đã nhận CK VCB mã FT2612...')
                    ->maxLength(500),
            ])
            ->action(function (VipSubscription $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                try {
                    $approved = app(VipService::class)->approveVietQrOrder(
                        $record,
                        $admin,
                        filled($data['note'] ?? null) ? (string) $data['note'] : null,
                    );
                    $record->refresh();
                    AdminNavigationBadgeService::flush();

                    $endsFmt = $approved->ends_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') ?? '—';

                    Notification::make()
                        ->title("Đã duyệt đơn VIP #{$approved->id}")
                        ->body("Gói VIP đã được kích hoạt đến {$endsFmt}.")
                        ->success()
                        ->send();
                } catch (PDOException $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể duyệt đơn VIP. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (DomainException|RuntimeException|InvalidArgumentException|ValidationException $e) {
                    Notification::make()
                        ->title('Không thể duyệt đơn VIP')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể duyệt đơn VIP. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    public static function makeRejectVietQrAction(): Action
    {
        return Action::make('rejectVietQr')
            ->label('Từ chối VietQR')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (VipSubscription $record): bool => self::isPendingVietQr($record))
            ->modalHeading(fn (VipSubscription $record): string => 'Từ chối đơn VIP VietQR — '.($record->transfer_code ?: "#{$record->id}"))
            ->modalDescription(fn (): string => 'Từ chối đơn chuyển khoản chưa hợp lệ, đồng thời hoàn lại lượt sử dụng mã khuyến mãi đã giữ (nếu có) và ghi nhật ký kiểm toán.'.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
            ->modalSubmitActionLabel('Xác nhận từ chối')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Textarea::make('reason')
                    ->label('Lý do từ chối (bắt buộc)')
                    ->placeholder('Ví dụ: Không tìm thấy giao dịch chuyển khoản sau 24 giờ')
                    ->required()
                    ->minLength(3)
                    ->maxLength(500),
            ])
            ->action(function (VipSubscription $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                try {
                    app(VipService::class)->rejectVietQrOrder(
                        $record,
                        $admin,
                        (string) $data['reason'],
                    );
                    $record->refresh();
                    AdminNavigationBadgeService::flush();

                    Notification::make()
                        ->title("Đã từ chối đơn VIP #{$record->id}")
                        ->body('Đơn đã chuyển sang trạng thái Từ chối và hoàn lại mã khuyến mãi (nếu có).')
                        ->success()
                        ->send();
                } catch (PDOException $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể từ chối đơn VIP. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (DomainException|RuntimeException|InvalidArgumentException|ValidationException $e) {
                    Notification::make()
                        ->title('Không thể từ chối đơn VIP')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể từ chối đơn VIP. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    public static function makeGrantTrialDaysAction(): Action
    {
        return Action::make('grantTrialDays')
            ->label('Tặng ngày VIP')
            ->icon(Heroicon::OutlinedGift)
            ->color('primary')
            ->modalHeading('Tặng ngày trải nghiệm VIP miễn phí')
            ->modalDescription(fn (): string => 'Cộng dồn số ngày VIP miễn phí cho thành viên mà không trừ số dư ví và không phát sinh hoa hồng giới thiệu.'.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
            ->modalSubmitActionLabel('Xác nhận tặng VIP')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Select::make('user_id')
                    ->label('Thành viên nhận VIP')
                    ->searchable()
                    ->getSearchResultsUsing(function (string $search): array {
                        $trimmed = trim($search);

                        return User::query()
                            ->where(function (Builder $query) use ($trimmed): void {
                                $query->where('name', 'like', "%{$trimmed}%")
                                    ->orWhere('email', 'like', "%{$trimmed}%");

                                if (preg_match('/^[uU]?(\d+)$/', $trimmed, $matches) === 1) {
                                    $query->orWhere('id', (int) $matches[1]);
                                }
                            })
                            ->orderByDesc('id')
                            ->limit(25)
                            ->get(['id', 'name', 'email'])
                            ->mapWithKeys(fn (User $user): array => [
                                $user->id => "{$user->name} (u{$user->id})".($user->email ? " · {$user->email}" : ''),
                            ])
                            ->all();
                    })
                    ->getOptionLabelUsing(function (mixed $value): ?string {
                        $user = User::query()->find($value, ['id', 'name', 'email']);

                        return $user instanceof User
                            ? "{$user->name} (u{$user->id})".($user->email ? " · {$user->email}" : '')
                            : null;
                    })
                    ->required(),

                TextInput::make('days')
                    ->label('Số ngày VIP tặng')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(3650)
                    ->default(7)
                    ->suffix('ngày')
                    ->required(),

                TextInput::make('reason')
                    ->label('Lý do tặng VIP')
                    ->placeholder('Ví dụ: Tri ân KOC / hỗ trợ CSKH')
                    ->required()
                    ->minLength(3)
                    ->maxLength(200),
            ])
            ->action(function (array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                $targetUser = User::query()->find((int) $data['user_id']);
                if (! $targetUser instanceof User) {
                    Notification::make()
                        ->title('Không tìm thấy thành viên được chọn.')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                try {
                    $subscription = app(VipService::class)->grantTrialDays(
                        user: $targetUser,
                        days: (int) $data['days'],
                        source: trim((string) $data['reason']),
                        idempotencyKey: 'admin_grant:'.Str::uuid(),
                        admin: $admin,
                    );

                    $endsFmt = $subscription->ends_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') ?? '—';

                    Notification::make()
                        ->title("Đã tặng {$data['days']} ngày VIP cho {$targetUser->name}")
                        ->body("Hiệu lực VIP mới kéo dài đến {$endsFmt} và đã ghi nhật ký quản trị.")
                        ->success()
                        ->send();
                } catch (PDOException $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể tặng ngày VIP. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (DomainException|RuntimeException|InvalidArgumentException|ValidationException $e) {
                    Notification::make()
                        ->title('Không thể tặng ngày VIP')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể tặng ngày VIP. Vui lòng thử lại sau.')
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
            static fn (): AdminLoadingRegion => VipSubscriptionsTable::loadingRegion(),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVipSubscriptions::route('/'),
            'view' => ViewVipSubscription::route('/{record}'),
        ];
    }
}
