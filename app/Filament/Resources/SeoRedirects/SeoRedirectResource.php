<?php

namespace App\Filament\Resources\SeoRedirects;

use App\Filament\Resources\SeoRedirects\Pages\ManageSeoRedirects;
use App\Filament\Support\AdminTable;
use App\Filament\Support\SeoPageOptions;
use App\Models\SeoRedirect;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class SeoRedirectResource extends Resource
{
    protected static ?string $model = SeoRedirect::class;

    protected static string|UnitEnum|null $navigationGroup = 'SEO & Tăng trưởng';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowRightCircle;

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Chuyển hướng 301';

    protected static ?string $modelLabel = 'Chuyển hướng 301';

    protected static ?string $pluralModelLabel = 'Chuyển hướng 301';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('source_path')
                ->label('Đường dẫn cũ')
                ->placeholder('/duong-dan-cu')
                ->helperText('Nhập đường dẫn bắt đầu bằng "/" (không gồm tên miền, chỉ chữ thường không dấu, số và dấu "-"). Chỉ áp dụng cho đường dẫn chưa trùng trang hiện có.')
                ->required()
                ->maxLength(190)
                ->regex('~^/[a-z0-9-]+(?:/[a-z0-9-]+)*$~D')
                ->unique(ignoreRecord: true)
                ->columnSpanFull(),
            Select::make('target_route')
                ->label('Trang đích chuyển hướng')
                ->options(SeoPageOptions::pageKeyOptions())
                ->searchable()
                ->helperText('Người dùng và Google truy cập đường dẫn cũ sẽ tự động được chuyển hướng vĩnh viễn (HTTP 301) sang trang này.')
                ->required()
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $table = $table
            ->searchPlaceholder('Tìm đường dẫn cũ hoặc trang đích...')
            ->columns([
                TextColumn::make('source_path')
                    ->label('Đường dẫn cũ')
                    ->weight('medium')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('target_route')
                    ->label('Trang đích')
                    ->formatStateUsing(fn (string $state): string => SeoPageOptions::pageKeyLabel($state))
                    ->description(fn (SeoRedirect $record): ?string => SeoPageOptions::pagePath($record->target_route))
                    ->searchable(),
            ])
            ->recordActions([
                EditAction::make(),
                ActionGroup::make([DeleteAction::make()])
                    ->label('Tùy chọn')
                    ->icon(Heroicon::OutlinedEllipsisHorizontal)
                    ->color('gray')
                    ->button(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            'Chưa có quy tắc chuyển hướng 301 nào',
            'Thiết lập chuyển hướng 301 để giữ thứ hạng SEO khi thay đổi đường dẫn cũ sang trang mới.',
            Heroicon::OutlinedArrowRightCircle,
            [
                CreateAction::make('createEmpty')
                    ->label('Tạo chuyển hướng 301')
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => self::canCreate()),
            ],
        );
    }

    public static function getPages(): array
    {
        return ['index' => ManageSeoRedirects::route('/')];
    }
}
