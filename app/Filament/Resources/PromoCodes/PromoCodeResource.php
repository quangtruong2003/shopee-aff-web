<?php

namespace App\Filament\Resources\PromoCodes;

use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
use App\Filament\Resources\PromoCodes\Schemas\PromoCodeForm;
use App\Filament\Resources\PromoCodes\Tables\PromoCodesTable;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\AdminAuditLogService;
use BackedEnum;
use Filament\Actions\DeleteAction;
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
            ->after(function (PromoCode $record): void {
                /** @var User|null $admin */
                $admin = auth()->user();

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

    public static function getPages(): array
    {
        return [
            'index' => ListPromoCodes::route('/'),
            'create' => CreatePromoCode::route('/create'),
            'edit' => EditPromoCode::route('/{record}/edit'),
        ];
    }
}
