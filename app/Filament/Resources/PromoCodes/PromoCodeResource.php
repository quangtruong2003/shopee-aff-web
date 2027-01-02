<?php

namespace App\Filament\Resources\PromoCodes;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
use App\Filament\Resources\PromoCodes\Schemas\PromoCodeForm;
use App\Filament\Resources\PromoCodes\Tables\PromoCodesTable;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTableLayout;
use App\Models\AppSetting;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\AdminAuditLogService;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class PromoCodeResource extends Resource
{
    /**
     * @var list<string>
     */
    public const AUDITED_ATTRIBUTES = [
        'code',
        'name',
        'description',
        'reward_type',
        'reward_value',
        'max_discount_vnd',
        'min_commission_vnd',
        'ticket_ttl_hours',
        'max_total_uses',
        'max_uses_per_user',
        'budget_cap_vnd',
        'first_order_only',
        'vip_only',
        'is_active',
        'starts_at',
        'ends_at',
    ];

    protected static ?string $model = PromoCode::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|UnitEnum|null $navigationGroup = 'Khuyến mãi & Nhiệm vụ';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Mã khuyến mãi';

    protected static ?string $modelLabel = 'Mã khuyến mãi';

    protected static ?string $pluralModelLabel = 'Mã khuyến mãi';

    public static function shouldRegisterNavigation(): bool
    {
        return AppSetting::current()->isPromoCodesEnabled()
            || PromoCode::query()->exists();
    }

    public static function form(Schema $schema): Schema
    {
        return PromoCodeForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PromoCodesTable::configure($table);
    }

    public static function makeDeleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(fn (): ?string => AdminStepUp::operationalGraceNotice())
            ->schema([
                AdminStepUp::operationalPasswordField(),
            ])
            ->before(function (PromoCode $record, array $data, DeleteAction $action): void {
                if ($record->redemptions()->exists() || (int) $record->used_count > 0) {
                    Notification::make()
                        ->title('Không thể xóa mã khuyến mãi đã có lịch sử sử dụng')
                        ->body('Mã khuyến mãi này đã phát sinh lượt đổi thưởng của thành viên. Vui lòng tắt trạng thái "Đang kích hoạt" thay vì xóa để bảo toàn dữ liệu đối soát.')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                /** @var User|null $admin */
                $admin = auth('admin')->user() ?? auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);
            })
            ->after(function (PromoCode $record): void {
                /** @var User|null $admin */
                $admin = auth('admin')->user() ?? auth()->user();

                app(AdminAuditLogService::class)->record(
                    action: 'promo_code.deleted',
                    admin: $admin instanceof User ? $admin : null,
                    subject: $record,
                    oldValues: $record->only(self::AUDITED_ATTRIBUTES),
                    newValues: null,
                    reason: "Xóa mã khuyến mãi {$record->code}",
                );
            });
    }

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(
            parent::getNavigationItems(),
            static fn (): AdminLoadingRegion => PromoCodesTable::loadingRegion(),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPromoCodes::route('/'),
            'create' => CreatePromoCode::route('/create'),
            'edit' => EditPromoCode::route('/{record}/edit'),
        ];
    }
}
