<?php

namespace App\Filament\Resources\FlashCampaigns;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\FlashCampaigns\Pages\CreateFlashCampaign;
use App\Filament\Resources\FlashCampaigns\Pages\EditFlashCampaign;
use App\Filament\Resources\FlashCampaigns\Pages\ListFlashCampaigns;
use App\Filament\Resources\FlashCampaigns\Schemas\FlashCampaignForm;
use App\Filament\Resources\FlashCampaigns\Tables\FlashCampaignsTable;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTableLayout;
use App\Models\AppSetting;
use App\Models\FlashCampaign;
use App\Models\User;
use App\Services\AdminAuditLogService;
use App\Services\PromoFlashService;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class FlashCampaignResource extends Resource
{
    /**
     * @var list<string>
     */
    public const AUDITED_ATTRIBUTES = [
        'slug',
        'title',
        'subtitle',
        'badge_text',
        'boost_percent',
        'max_bonus_per_order_vnd',
        'min_order_amount_vnd',
        'max_claims',
        'budget_cap_vnd',
        'target_category',
        'cta_url',
        'is_active',
        'starts_at',
        'ends_at',
    ];

    protected static ?string $model = FlashCampaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = 'Khuyến mãi & Nhiệm vụ';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Chiến dịch Flash Boost';

    protected static ?string $modelLabel = 'Chiến dịch Flash Boost';

    protected static ?string $pluralModelLabel = 'Chiến dịch Flash Boost';

    public static function shouldRegisterNavigation(): bool
    {
        return AppSetting::current()->isFlashDealsEnabled()
            || FlashCampaign::query()->exists();
    }

    public static function form(Schema $schema): Schema
    {
        return FlashCampaignForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FlashCampaignsTable::configure($table);
    }

    public static function makeDeleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(fn (): ?string => AdminStepUp::operationalGraceNotice())
            ->schema([
                AdminStepUp::operationalPasswordField(),
            ])
            ->before(function (FlashCampaign $record, array $data, DeleteAction $action): void {
                if ((int) $record->claimed_count > 0) {
                    Notification::make()
                        ->title('Không thể xóa chiến dịch Flash Boost đã có lượt áp dụng')
                        ->body('Chiến dịch này đã chi thưởng cho đơn hàng của thành viên. Vui lòng tắt trạng thái "Đang kích hoạt" thay vì xóa để giữ lịch sử đối soát.')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                /** @var User|null $admin */
                $admin = auth('admin')->user() ?? auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);
            })
            ->after(function (FlashCampaign $record): void {
                app(PromoFlashService::class)->clearFlashCache();

                /** @var User|null $admin */
                $admin = auth('admin')->user() ?? auth()->user();

                app(AdminAuditLogService::class)->record(
                    action: 'flash_campaign.deleted',
                    admin: $admin instanceof User ? $admin : null,
                    subject: $record,
                    oldValues: $record->only(self::AUDITED_ATTRIBUTES),
                    newValues: null,
                    reason: "Xóa chiến dịch Flash Boost {$record->title} ({$record->slug})",
                );
            });
    }

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(
            parent::getNavigationItems(),
            static fn (): AdminLoadingRegion => FlashCampaignsTable::loadingRegion(),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFlashCampaigns::route('/'),
            'create' => CreateFlashCampaign::route('/create'),
            'edit' => EditFlashCampaign::route('/{record}/edit'),
        ];
    }
}
