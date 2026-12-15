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
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use UnitEnum;

class SeoMetadataResource extends Resource
{
    protected static ?string $model = SeoMetadata::class;

    protected static string|UnitEnum|null $navigationGroup = 'SEO & Tăng trưởng';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Metadata SEO';

    protected static ?string $modelLabel = 'Metadata SEO';

    protected static ?string $pluralModelLabel = 'Metadata SEO';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('route_name')
                ->label('Trang áp dụng')
                ->options(self::pageOptions())
                ->searchable()
                ->helperText('Chọn trang công khai muốn tùy chỉnh tiêu đề, mô tả hoặc trạng thái lập chỉ mục Google.')
                ->required()
                ->unique(ignoreRecord: true)
                ->columnSpanFull(),
            TextInput::make('title')
                ->label('Tiêu đề SEO')
                ->placeholder('Để trống để dùng tiêu đề mặc định của trang')
                ->helperText('Khuyến nghị 50–60 ký tự để hiển thị trọn vẹn trên kết quả tìm kiếm Google.')
                ->maxLength(180)
                ->columnSpanFull(),
            Textarea::make('description')
                ->label('Mô tả SEO (Meta Description)')
                ->placeholder('Mô tả ngắn gọn giá trị trang mang lại cho người tìm kiếm...')
                ->helperText('Khuyến nghị 120–160 ký tự để tối ưu tỷ lệ nhấp (CTR).')
                ->rows(3)
                ->maxLength(300)
                ->columnSpanFull(),
            Toggle::make('noindex')
                ->label('Ẩn khỏi công cụ tìm kiếm (noindex)')
                ->helperText('Khi bật, thẻ meta robots noindex sẽ yêu cầu Google không đưa trang này vào kết quả tìm kiếm.')
                ->inline(false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('route_name')
                    ->label('Trang áp dụng')
                    ->formatStateUsing(fn (string $state): string => self::formatPageLabel($state))
                    ->description(fn (SeoMetadata $record): ?string => self::pagePath($record->route_name))
                    ->weight('medium')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('title')
                    ->label('Tiêu đề SEO')
                    ->limit(60)
                    ->placeholder('Dùng mặc định')
                    ->searchable(),
                TextColumn::make('description')
                    ->label('Mô tả SEO')
                    ->limit(60)
                    ->placeholder('Dùng mặc định')
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('noindex')
                    ->label('Ẩn tìm kiếm')
                    ->boolean()
                    ->trueColor('warning')
                    ->falseColor('success'),
            ])
            ->filters([
                TernaryFilter::make('noindex')
                    ->label('Trạng thái lập chỉ mục')
                    ->trueLabel('Đang ẩn (noindex)')
                    ->falseLabel('Cho phép lập chỉ mục'),
            ])
            ->emptyStateHeading('Chưa có bản ghi đè Metadata SEO nào')
            ->emptyStateDescription('Thêm bản ghi để tùy chỉnh tiêu đề, mô tả hoặc cấu hình noindex cho từng trang công khai.')
            ->emptyStateIcon(Heroicon::OutlinedTag)
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageSeoMetadata::route('/')];
    }

    /**
     * @return array<string, string>
     */
    private static function pageOptions(): array
    {
        return collect(config('seo.pages', []))
            ->filter(fn (mixed $page): bool => is_array($page) && isset($page['title'], $page['path']))
            ->mapWithKeys(fn (array $page, string $routeName): array => [
                $routeName => "{$page['path']} — ".self::shortTitle((string) $page['title']),
            ])
            ->all();
    }

    private static function formatPageLabel(string $routeName): string
    {
        $page = config("seo.pages.{$routeName}");
        if (is_array($page) && filled($page['title'] ?? null)) {
            return self::shortTitle((string) $page['title']);
        }

        return $routeName;
    }

    private static function pagePath(string $routeName): ?string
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
