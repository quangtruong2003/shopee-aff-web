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
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class SeoRedirectResource extends Resource
{
    protected static ?string $model = SeoRedirect::class;

    protected static string|UnitEnum|null $navigationGroup = 'SEO & Tăng trưởng';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-right-circle';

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
                ->options(self::targetOptions())
                ->searchable()
                ->helperText('Người dùng và Google truy cập đường dẫn cũ sẽ tự động được chuyển hướng vĩnh viễn (HTTP 301) sang trang này.')
                ->required()
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('source_path')
                    ->label('Đường dẫn cũ')
                    ->weight('medium')
                    ->copyable()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('target_route')
                    ->label('Trang đích')
                    ->formatStateUsing(fn (string $state): string => self::formatTargetLabel($state))
                    ->description(fn (SeoRedirect $record): ?string => self::targetPath($record->target_route))
                    ->searchable(),
            ])
            ->emptyStateHeading('Chưa có quy tắc chuyển hướng 301 nào')
            ->emptyStateDescription('Thiết lập chuyển hướng 301 để giữ thứ hạng SEO khi thay đổi đường dẫn cũ sang trang mới.')
            ->emptyStateIcon(Heroicon::OutlinedArrowRightCircle)
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageSeoRedirects::route('/')];
    }

    /**
     * @return array<string, string>
     */
    private static function targetOptions(): array
    {
        return collect(config('seo.pages', []))
            ->filter(fn (mixed $page): bool => is_array($page) && isset($page['title'], $page['path']))
            ->mapWithKeys(fn (array $page, string $routeName): array => [
                $routeName => "{$page['path']} — ".self::shortTitle((string) $page['title']),
            ])
            ->all();
    }

    private static function formatTargetLabel(string $routeName): string
    {
        $page = config("seo.pages.{$routeName}");
        if (is_array($page) && filled($page['title'] ?? null)) {
            return self::shortTitle((string) $page['title']);
        }

        return $routeName;
    }

    private static function targetPath(string $routeName): ?string
    {
        $page = config("seo.pages.{$routeName}");

        return is_array($page) && filled($page['path'] ?? null) ? (string) $page['path'] : null;
    }

    private static function shortTitle(string $title): string
    {
        $parts = preg_split('/\s+[–—-]\s+/u', $title, 2);

        return trim((string) ($parts[0] ?? $title));
    }
}
