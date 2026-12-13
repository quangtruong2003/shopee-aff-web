<?php

namespace App\Filament\Resources\SeoMetadata;

use App\Filament\Resources\SeoMetadata\Pages\ManageSeoMetadata;
use App\Models\SeoMetadata;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class SeoMetadataResource extends Resource
{
    protected static ?string $model = SeoMetadata::class;

    protected static string|UnitEnum|null $navigationGroup = 'SEO & Phân tích';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Metadata SEO';

    protected static ?string $modelLabel = 'Metadata SEO';

    protected static ?string $pluralModelLabel = 'Metadata SEO';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('route_name')->label('Trang')->options(collect(config('seo.pages'))->filter(fn ($p) => isset($p['title']))->mapWithKeys(fn ($p, $k) => [$k => $p['path']])->all())->required()->unique(ignoreRecord: true),
            TextInput::make('title')->label('SEO title')->maxLength(180),
            Textarea::make('description')->label('Description')->maxLength(300),
            Toggle::make('noindex')->label('Ẩn khỏi công cụ tìm kiếm'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('route_name'), TextColumn::make('title')->limit(60), IconColumn::make('noindex')->boolean()])->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageSeoMetadata::route('/')];
    }
}
