<?php

namespace App\Filament\Resources\VipPlans;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\VipPlans\Pages\CreateVipPlan;
use App\Filament\Resources\VipPlans\Pages\EditVipPlan;
use App\Filament\Resources\VipPlans\Pages\ListVipPlans;
use App\Filament\Resources\VipPlans\Schemas\VipPlanForm;
use App\Filament\Resources\VipPlans\Tables\VipPlansTable;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTableLayout;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\VipPlan;
use App\Services\AdminAuditLogService;
use App\Services\VipService;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class VipPlanResource extends Resource
{
    /**
     * @var list<string>
     */
    public const AUDITED_ATTRIBUTES = [
        'slug',
        'name',
        'tagline',
        'badge_text',
        'duration_days',
        'price_vnd',
        'original_price_vnd',
        'cashback_boost_percent',
        'monthly_boost_cap_vnd',
        'first_withdrawal_min_vnd',
        'zero_withdrawal_fee',
        'priority_withdrawal',
        'is_popular',
        'is_active',
        'sort_order',
        'perks_json',
    ];

    protected static ?string $model = VipPlan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|UnitEnum|null $navigationGroup = 'Khuyến mãi & Nhiệm vụ';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Gói VIP';

    protected static ?string $modelLabel = 'Gói VIP';

    protected static ?string $pluralModelLabel = 'Gói VIP';

    public static function shouldRegisterNavigation(): bool
    {
        return AppSetting::current()->isVipEnabled()
            || VipPlan::query()->whereHas('subscriptions')->exists();
    }

    /**
     * @return Builder<VipPlan>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount('subscriptions');
    }

    public static function form(Schema $schema): Schema
    {
        return VipPlanForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return VipPlansTable::configure($table);
    }

    public static function makeDeleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(fn (): ?string => AdminStepUp::operationalGraceNotice())
            ->schema([
                AdminStepUp::operationalPasswordField(),
            ])
            ->before(function (VipPlan $record, array $data, DeleteAction $action): void {
                if ($record->subscriptions()->exists()) {
                    Notification::make()
                        ->title('Không thể xóa gói VIP đang có lịch sử đăng ký')
                        ->body('Gói VIP này đã phát sinh đơn đăng ký thành viên. Vui lòng tắt trạng thái "Đang mở bán" thay vì xóa.')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                /** @var User|null $admin */
                $admin = auth('admin')->user() ?? auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);
            })
            ->after(function (VipPlan $record): void {
                app(VipService::class)->clearPlansCache();

                /** @var User|null $admin */
                $admin = auth()->user();

                app(AdminAuditLogService::class)->record(
                    action: 'vip_plan.deleted',
                    admin: $admin instanceof User ? $admin : null,
                    subject: $record,
                    oldValues: $record->only(self::AUDITED_ATTRIBUTES),
                    newValues: null,
                    reason: "Xóa gói VIP {$record->name} ({$record->slug})",
                );
            });
    }

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(
            parent::getNavigationItems(),
            static fn (): AdminLoadingRegion => VipPlansTable::loadingRegion(),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVipPlans::route('/'),
            'create' => CreateVipPlan::route('/create'),
            'edit' => EditVipPlan::route('/{record}/edit'),
        ];
    }
}
