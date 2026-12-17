<?php

namespace App\Filament\Resources\Missions;

use App\Filament\Resources\Missions\Pages\CreateMission;
use App\Filament\Resources\Missions\Pages\EditMission;
use App\Filament\Resources\Missions\Pages\ListMissions;
use App\Filament\Resources\Missions\Schemas\MissionForm;
use App\Filament\Resources\Missions\Tables\MissionsTable;
use App\Models\Mission;
use App\Models\User;
use App\Services\AdminAuditLogService;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class MissionResource extends Resource
{
    /**
     * @var list<string>
     */
    public const AUDITED_ATTRIBUTES = [
        'key',
        'title',
        'description',
        'mission_type',
        'target_count',
        'min_net_commission_vnd',
        'reward_type',
        'reward_value',
        'boost_ticket_ttl_hours',
        'period',
        'is_active',
        'sort_order',
    ];

    protected static ?string $model = Mission::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    protected static string|UnitEnum|null $navigationGroup = 'Khuyến mãi & Nhiệm vụ';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Nhiệm vụ thành viên';

    protected static ?string $modelLabel = 'Nhiệm vụ';

    protected static ?string $pluralModelLabel = 'Nhiệm vụ thành viên';

    /**
     * @return Builder<Mission>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount('claims');
    }

    public static function form(Schema $schema): Schema
    {
        return MissionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MissionsTable::configure($table);
    }

    public static function makeDeleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->after(function (Mission $record): void {
                /** @var User|null $admin */
                $admin = auth()->user();

                app(AdminAuditLogService::class)->record(
                    action: 'mission.deleted',
                    admin: $admin instanceof User ? $admin : null,
                    subject: $record,
                    oldValues: $record->only(self::AUDITED_ATTRIBUTES),
                    newValues: null,
                    reason: "Xóa nhiệm vụ {$record->title} ({$record->key})",
                );
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMissions::route('/'),
            'create' => CreateMission::route('/create'),
            'edit' => EditMission::route('/{record}/edit'),
        ];
    }
}
