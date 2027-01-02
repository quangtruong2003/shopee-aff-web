<?php

namespace App\Filament\Resources\ConvertedLinks;

use App\Filament\Resources\ConvertedLinks\Pages\ListConvertedLinks;
use App\Filament\Resources\ConvertedLinks\Pages\ViewConvertedLink;
use App\Filament\Resources\ConvertedLinks\Schemas\ConvertedLinkInfolist;
use App\Filament\Resources\ConvertedLinks\Tables\ConvertedLinksTable;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTableLayout;
use App\Models\ConvertedLink;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ConvertedLinkResource extends Resource
{
    protected static ?string $model = ConvertedLink::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static string|UnitEnum|null $navigationGroup = 'Affiliate';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Lịch sử đổi link';

    protected static ?string $modelLabel = 'Link đã đổi';

    protected static ?string $pluralModelLabel = 'Lịch sử đổi link';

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
     * @return Builder<ConvertedLink>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['user:id,name', 'affiliateAccount:id,name']);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ConvertedLinkInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ConvertedLinksTable::configure($table);
    }

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(
            parent::getNavigationItems(),
            static fn (): AdminLoadingRegion => ConvertedLinksTable::loadingRegion(),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListConvertedLinks::route('/'),
            'view' => ViewConvertedLink::route('/{record}'),
        ];
    }
}
