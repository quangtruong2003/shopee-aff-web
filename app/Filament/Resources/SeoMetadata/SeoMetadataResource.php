<?php

namespace App\Filament\Resources\SeoMetadata;

use App\Filament\Resources\SeoMetadata\Pages\ManageSeoMetadata;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Filament\Support\SeoPageOptions;
use App\Models\SeoMetadata;
use BackedEnum;
use Closure;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class SeoMetadataResource extends Resource
{
    protected static ?string $model = SeoMetadata::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'SEO & Tăng trưởng';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Metadata SEO';

    protected static ?string $modelLabel = 'Metadata SEO';

    protected static ?string $pluralModelLabel = 'Metadata SEO';

    private const LAYOUT_OWNER = 'seo-metadata';

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(parent::getNavigationItems(), static fn (): AdminLoadingRegion => self::loadingRegion());
    }

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminTableLayout::loadingRegion(
            self::columnDefinitions(),
            toolbar: ['long', 'control', 'control'],
            preferencesKey: self::LAYOUT_OWNER,
            afterActions: true,
        );
    }

    /**
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', toggleable?: bool, hiddenByDefault?: true, column: Closure(string, string): Column}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'route_name' => [
                'label' => 'Trang áp dụng',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (string $state): string => SeoPageOptions::pageKeyLabel($state))
                    ->description(fn (SeoMetadata $record): ?string => SeoPageOptions::pagePath($record->route_name))
                    ->weight('medium')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $matches = collect(SeoPageOptions::pageKeyOptions())
                            ->filter(static fn (string $label): bool => mb_stripos($label, $search) !== false)
                            ->keys();

                        return $query->where(static fn (Builder $nested): Builder => $nested
                            ->where('route_name', 'like', "%{$search}%")
                            ->orWhereIn('route_name', $matches));
                    }),
            ],
            'title' => [
                'label' => 'Tiêu đề SEO',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->limit(60)
                    ->placeholder('Dùng mặc định')
                    ->searchable(),
            ],
            'description' => [
                'label' => 'Mô tả SEO',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->limit(60)
                    ->placeholder('Dùng mặc định'),
            ],
            'noindex' => [
                'label' => 'Ẩn khỏi tìm kiếm',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'toggle',
                'column' => static fn (string $name, string $label): ToggleColumn => ToggleColumn::make($name)
                    ->label($label)
                    ->extraAttributes(['class' => 'admin-indexing-toggle'])
                    ->disabledClick()
                    ->onColor('warning')
                    ->offColor('success')
                    ->authorize(fn (SeoMetadata $record): bool => self::canEdit($record))
                    ->disabled(fn (SeoMetadata $record): bool => ! self::canEdit($record))
                    ->afterStateUpdated(function (SeoMetadata $record, mixed $state): void {
                        Notification::make()
                            ->title((bool) $state ? 'Đã bật ẩn khỏi tìm kiếm (noindex)' : 'Đã cho phép lập chỉ mục')
                            ->body(SeoPageOptions::pageKeyLabel($record->route_name))
                            ->success()
                            ->send();
                    }),
            ],
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('route_name')
                ->label('Trang áp dụng')
                ->options(SeoPageOptions::pageKeyOptions())
                ->searchable()
                ->helperText('Chọn trang công khai muốn tùy chỉnh tiêu đề, mô tả hoặc trạng thái lập chỉ mục Google.')
                ->required()
                ->unique(ignoreRecord: true)
                ->columnSpanFull(),
            TextInput::make('title')
                ->label('Tiêu đề SEO')
                ->placeholder('Để trống để dùng tiêu đề mặc định của trang')
                ->live(debounce: 400)
                ->helperText(fn (?string $state): string => 'Khuyến nghị 50–60 ký tự để hiển thị trọn vẹn trên Google (hiện tại: '.mb_strlen((string) $state).'/180 ký tự).')
                ->maxLength(180)
                ->columnSpanFull(),
            Textarea::make('description')
                ->label('Mô tả SEO (Meta Description)')
                ->placeholder('Mô tả ngắn gọn giá trị trang mang lại cho người tìm kiếm...')
                ->live(debounce: 400)
                ->helperText(fn (?string $state): string => 'Khuyến nghị 120–160 ký tự để tối ưu tỷ lệ nhấp (hiện tại: '.mb_strlen((string) $state).'/300 ký tự).')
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
        $table = $table
            ->searchPlaceholder('Tìm trang áp dụng hoặc tiêu đề SEO...')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                TernaryFilter::make('noindex')
                    ->label('Trạng thái lập chỉ mục')
                    ->trueLabel('Đang ẩn (noindex)')
                    ->falseLabel('Cho phép lập chỉ mục'),
            ])
            ->recordActions([
                ViewAction::make()
                    ->schema([
                        TextEntry::make('route_name')
                            ->label('Trang áp dụng')
                            ->formatStateUsing(fn (string $state): string => SeoPageOptions::pageKeyLabel($state))
                            ->placeholder('—')
                            ->columnSpanFull(),
                        TextEntry::make('page_path')
                            ->label('Đường dẫn')
                            ->state(fn (SeoMetadata $record): ?string => SeoPageOptions::pagePath($record->route_name))
                            ->placeholder('Chưa có đường dẫn được cấu hình')
                            ->columnSpanFull(),
                        TextEntry::make('title')
                            ->label('Tiêu đề SEO')
                            ->placeholder('Dùng mặc định')
                            ->wrap()
                            ->columnSpanFull(),
                        TextEntry::make('description')
                            ->label('Mô tả SEO')
                            ->placeholder('Dùng mặc định')
                            ->wrap()
                            ->columnSpanFull(),
                        TextEntry::make('noindex')
                            ->label('Trạng thái yêu cầu lập chỉ mục')
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Đang ẩn (noindex)' : 'Cho phép lập chỉ mục'),
                    ]),
                EditAction::make(),
                ActionGroup::make([DeleteAction::make()])
                    ->label('Tùy chọn')
                    ->icon(Heroicon::OutlinedEllipsisHorizontal)
                    ->color('gray')
                    ->button(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            'Chưa có bản ghi đè Metadata SEO nào',
            'Thêm bản ghi để tùy chỉnh tiêu đề, mô tả hoặc cấu hình noindex cho từng trang công khai.',
            Heroicon::OutlinedTag,
            [
                CreateAction::make('createEmpty')
                    ->label('Tạo Metadata SEO')
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => self::canCreate()),
            ],
        );
    }

    public static function getPages(): array
    {
        return ['index' => ManageSeoMetadata::route('/')];
    }
}
