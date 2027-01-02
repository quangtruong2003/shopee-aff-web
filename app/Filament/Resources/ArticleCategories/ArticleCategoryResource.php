<?php

namespace App\Filament\Resources\ArticleCategories;

use App\Filament\Resources\ArticleCategories\Pages\ManageArticleCategories;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\ArticleCategory;
use BackedEnum;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use UnitEnum;

class ArticleCategoryResource extends Resource
{
    protected static ?string $model = ArticleCategory::class;

    protected static string|UnitEnum|null $navigationGroup = 'Nội dung & Blog';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Danh mục bài viết';

    protected static ?string $modelLabel = 'Danh mục bài viết';

    protected static ?string $pluralModelLabel = 'Danh mục bài viết';

    private const LAYOUT_OWNER = 'article-categories';

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(parent::getNavigationItems(), static fn (): AdminLoadingRegion => self::loadingRegion());
    }

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminTableLayout::loadingRegion(
            self::columnDefinitions(),
            toolbar: ['long', 'control', 'control'],
            afterActions: true,
        );
    }

    /**
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', column: Closure(string, string): Column}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'name' => [
                'label' => 'Tên danh mục',
                'width' => 'long',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('medium')
                    ->searchable(),
            ],
            'slug' => [
                'label' => 'Đường dẫn',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'copy',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    // A long identifier gets the full readable rail only on narrow screens.
                    ->extraCellAttributes(fn (ArticleCategory $record): array => strlen((string) $record->slug) >= 40
                        ? ['class' => 'admin-category-long-slug']
                        : [])
                    ->disabledClick()
                    ->searchable(),
            ],
            'articles_count' => [
                'label' => 'Số bài viết',
                'width' => 'short',
                'align' => 'end',
                'sortable' => true,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->counts('articles')
                    ->badge()
                    ->color('info'),
            ],
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('Tên danh mục')
                ->placeholder('VD: Hướng dẫn')
                ->required()
                ->maxLength(120)
                ->live(onBlur: true)
                ->afterStateUpdated(function (string $operation, ?string $state, Set $set, Get $get): void {
                    if ($operation === 'create' && blank($get('slug')) && filled($state)) {
                        $set('slug', Str::slug($state));
                    }
                }),
            TextInput::make('slug')
                ->label('Đường dẫn (slug)')
                ->placeholder('huong-dan')
                ->helperText('Tự tạo từ tên danh mục. Chỉ gồm chữ thường không dấu, số và dấu gạch ngang (-).')
                ->required()
                ->maxLength(120)
                ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D')
                ->unique(ignoreRecord: true),
            Textarea::make('description')
                ->label('Mô tả danh mục')
                ->helperText('Đoạn giới thiệu ngắn hiển thị trên trang danh mục bài viết.')
                ->rows(3)
                ->maxLength(1000)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $table = $table
            ->searchPlaceholder('Tìm tên danh mục hoặc đường dẫn (slug)...')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->recordActions([
                EditAction::make()
                    ->extraAttributes(['x-on:click.capture' => 'if ($event.detail > 0) $el.focus({ preventScroll: true })'], merge: true)
                    ->extraModalWindowAttributes(['class' => 'admin-category-action-modal'], merge: true),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            'Chưa có danh mục bài viết nào',
            'Tạo danh mục để nhóm các bài viết hướng dẫn và chia sẻ kinh nghiệm theo chủ đề.',
            Heroicon::OutlinedFolder,
            [
                CreateAction::make('createEmpty')
                    ->label('Tạo danh mục bài viết')
                    ->icon(Heroicon::OutlinedPlus)
                    ->extraAttributes(['x-on:click.capture' => 'if ($event.detail > 0) $el.focus({ preventScroll: true })'], merge: true)
                    ->extraModalWindowAttributes(['class' => 'admin-category-action-modal'], merge: true)
                    ->visible(fn (): bool => self::canCreate()),
            ],
        );
    }

    public static function getPages(): array
    {
        return ['index' => ManageArticleCategories::route('/')];
    }
}
