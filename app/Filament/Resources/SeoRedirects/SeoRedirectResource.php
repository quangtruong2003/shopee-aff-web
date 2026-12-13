<?php

namespace App\Filament\Resources\SeoRedirects;

use App\Filament\Resources\SeoRedirects\Pages\ManageSeoRedirects;
use App\Models\SeoRedirect;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class SeoRedirectResource extends Resource
{
    protected static ?string $model = SeoRedirect::class;

    protected static string|UnitEnum|null $navigationGroup = 'SEO & Phân tích';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-right-circle';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Redirect 301';

    protected static ?string $modelLabel = 'Redirect 301';

    protected static ?string $pluralModelLabel = 'Redirect 301';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('source_path')->label('URL cũ (chỉ path chưa có route)')->required()->maxLength(190)->regex('~^/[a-z0-9-]+(?:/[a-z0-9-]+)*$~D')->unique(ignoreRecord: true),
            Select::make('target_route')->label('Trang đích')->options(collect(config('seo.pages'))->filter(fn ($p) => isset($p['title']))->mapWithKeys(fn ($p, $k) => [$k => $p['path']])->all())->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('source_path'), TextColumn::make('target_route')])->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageSeoRedirects::route('/')];
    }
}
