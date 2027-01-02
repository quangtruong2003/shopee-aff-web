<?php

namespace App\Filament\Resources\AdminAuditLogs;

use App\Filament\Resources\AdminAuditLogs\Pages\ListAdminAuditLogs;
use App\Filament\Resources\AdminAuditLogs\Pages\ViewAdminAuditLog;
use App\Filament\Resources\AdminAuditLogs\Schemas\AdminAuditLogInfolist;
use App\Filament\Resources\AdminAuditLogs\Tables\AdminAuditLogsTable;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTableLayout;
use App\Models\AdminAuditLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class AdminAuditLogResource extends Resource
{
    protected static ?string $model = AdminAuditLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Cài đặt & Hệ thống';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Nhật ký kiểm toán';

    protected static ?string $modelLabel = 'Nhật ký kiểm toán';

    protected static ?string $pluralModelLabel = 'Nhật ký kiểm toán';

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

    /**
     * @return Builder<AdminAuditLog>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'admin:id,name,email',
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AdminAuditLogInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AdminAuditLogsTable::configure($table);
    }

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(
            parent::getNavigationItems(),
            static fn (): AdminLoadingRegion => AdminAuditLogsTable::loadingRegion(),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdminAuditLogs::route('/'),
            'view' => ViewAdminAuditLog::route('/{record}'),
        ];
    }
}
