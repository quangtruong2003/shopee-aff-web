<?php

namespace App\Filament\Resources\AffiliateAccounts;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\AffiliateAccounts\Pages\CreateAffiliateAccount;
use App\Filament\Resources\AffiliateAccounts\Pages\EditAffiliateAccount;
use App\Filament\Resources\AffiliateAccounts\Pages\ListAffiliateAccounts;
use App\Filament\Resources\AffiliateAccounts\Schemas\AffiliateAccountForm;
use App\Filament\Resources\AffiliateAccounts\Tables\AffiliateAccountsTable;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTableLayout;
use App\Models\AffiliateAccount;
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

class AffiliateAccountResource extends Resource
{
    /**
     * @var list<string>
     */
    public const AUDITED_ATTRIBUTES = [
        'name',
        'affiliate_id',
        'default_sub1',
        'default_sub2',
        'default_sub3',
        'is_active',
    ];

    protected static ?string $model = AffiliateAccount::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Affiliate';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Tài khoản Affiliate';

    protected static ?string $modelLabel = 'Tài khoản Affiliate';

    protected static ?string $pluralModelLabel = 'Tài khoản Affiliate';

    public static function form(Schema $schema): Schema
    {
        return AffiliateAccountForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AffiliateAccountsTable::configure($table);
    }

    public static function makeDeleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(fn (): ?string => AdminStepUp::operationalGraceNotice())
            ->schema([
                AdminStepUp::operationalPasswordField(),
            ])
            ->before(function (AffiliateAccount $record, array $data, DeleteAction $action): void {
                if ($record->is_active) {
                    Notification::make()
                        ->title('Không thể xóa tài khoản Affiliate đang kích hoạt')
                        ->body('Hãy tắt trạng thái "Kích hoạt" thay vì xóa để tránh gián đoạn tạo link cho toàn hệ thống và bảo toàn lịch sử liên kết.')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                /** @var User|null $admin */
                $admin = auth('admin')->user() ?? auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);
            })
            ->after(function (AffiliateAccount $record): void {
                /** @var User|null $admin */
                $admin = auth('admin')->user() ?? auth()->user();

                app(AdminAuditLogService::class)->record(
                    action: 'affiliate_account.deleted',
                    admin: $admin instanceof User ? $admin : null,
                    subject: $record,
                    oldValues: $record->only(self::AUDITED_ATTRIBUTES),
                    newValues: null,
                    reason: "Xóa tài khoản Affiliate {$record->name} ({$record->affiliate_id})",
                );
            });
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(
            parent::getNavigationItems(),
            static fn (): AdminLoadingRegion => AffiliateAccountsTable::loadingRegion(),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAffiliateAccounts::route('/'),
            'create' => CreateAffiliateAccount::route('/create'),
            'edit' => EditAffiliateAccount::route('/{record}/edit'),
        ];
    }
}
