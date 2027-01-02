<?php

namespace App\Filament\Resources\LegalDocuments;

use App\Filament\Resources\LegalDocuments\Pages\ManageLegalDocuments;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\LegalDocument;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use UnitEnum;

class LegalDocumentResource extends Resource
{
    protected static ?string $model = LegalDocument::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pháp lý & Riêng tư';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Tài liệu pháp lý';

    protected static ?string $modelLabel = 'Tài liệu pháp lý';

    protected static ?string $pluralModelLabel = 'Tài liệu pháp lý';

    private const string FOCUS_ON_TRUSTED_POINTER = 'if ($event.isTrusted && $event.detail > 0) $el.focus({ preventScroll: true })';

    private const LAYOUT_OWNER = 'legal-documents';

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
            'title' => [
                'label' => 'Tiêu đề',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->searchable()
                    ->weight('semibold')
                    ->wrap(),
            ],
            'effective_at' => [
                'label' => 'Trạng thái / hiệu lực',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->state(static fn (LegalDocument $record): string => self::publicationLabel($record))
                    ->badge()
                    ->color(static fn (string $state): string => $state === 'Bản nháp' ? 'warning' : 'success')
                    ->description(static fn (LegalDocument $record): ?string => self::effectiveDateDescription($record)),
            ],
            'kind' => [
                'label' => 'Loại tài liệu',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::kindLabel($state))
                    ->color(fn (string $state): string => $state === 'privacy' ? 'success' : 'info'),
            ],
            'version' => [
                'label' => 'Phiên bản',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->badge()
                    ->color('gray'),
            ],
        ];
    }

    public static function draftCreateAction(CreateAction $action): CreateAction
    {
        return $action
            ->label('Tạo bản nháp')
            ->modalHeading('Tạo bản nháp')
            ->modalCancelActionLabel('Hủy')
            ->createAnotherAction(static fn (Action $another): Action => $another
                ->label('Tạo & thêm')
                ->extraAttributes(['aria-label' => 'Tạo & tạo thêm'], merge: true))
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraAttributes(['x-on:click.capture' => self::FOCUS_ON_TRUSTED_POINTER], merge: true)
            ->extraModalWindowAttributes(['data-admin-legal-modal' => 'create'], merge: true);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('kind')
                ->label('Loại tài liệu')
                ->options([
                    'terms' => 'Điều khoản sử dụng',
                    'privacy' => 'Chính sách bảo mật',
                ])
                ->required(),
            TextInput::make('version')
                ->label('Phiên bản')
                ->placeholder('VD: 1.0')
                ->helperText('Định dạng số phiên bản (VD: 1.0, 1.2.1).')
                ->required()
                ->maxLength(32)
                ->rule('regex:/^[0-9]+(?:\.[0-9]+){1,3}$/'),
            TextInput::make('title')
                ->label('Tiêu đề tài liệu')
                ->placeholder('VD: Điều khoản')
                ->required()
                ->maxLength(200)
                ->columnSpanFull(),
            Repeater::make('sections')
                ->label('Các mục nội dung')
                ->helperText('Chia văn bản thành từng mục rõ ràng để hiển thị mục lục tự động trên trang công khai.')
                ->schema([
                    TextInput::make('title')
                        ->label('Tiêu đề mục')
                        ->placeholder('VD: Phạm vi')
                        ->required()
                        ->maxLength(200),
                    Textarea::make('body')
                        ->label('Nội dung chi tiết')
                        ->required()
                        ->maxLength(12000)
                        ->rows(5),
                ])
                ->itemLabel(fn (array $state): ?string => filled($state['title'] ?? null) ? (string) $state['title'] : 'Mục nội dung mới')
                ->addActionLabel('Thêm mục nội dung')
                ->addAction(static fn (Action $action): Action => $action
                    ->extraAttributes(['data-admin-legal-repeater-add' => 'true'], merge: true))
                ->collapseAllAction(static fn (Action $action): Action => $action
                    ->extraAttributes(['data-admin-legal-repeater-all' => 'true'], merge: true))
                ->expandAllAction(static fn (Action $action): Action => $action
                    ->extraAttributes(['data-admin-legal-repeater-all' => 'true'], merge: true))
                ->truncateItemLabel(false)
                ->collapsible()
                ->minItems(1)
                ->maxItems(40)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $table = $table
            ->searchPlaceholder('Tìm tiêu đề tài liệu pháp lý...')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                SelectFilter::make('kind')
                    ->label('Loại tài liệu')
                    ->options([
                        'terms' => 'Điều khoản sử dụng',
                        'privacy' => 'Chính sách bảo mật',
                    ]),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label(static fn (LegalDocument $record): string => $record->published_at === null ? 'Xem' : 'Xem nội dung')
                    ->extraAttributes(['aria-label' => 'Xem nội dung'], merge: true)
                    ->modalHeading('Xem tài liệu')
                    ->modalWidth('4xl')
                    ->stickyModalHeader()
                    ->stickyModalFooter()
                    ->extraModalWindowAttributes([
                        'autofocus' => true,
                        'tabindex' => '-1',
                        'data-admin-legal-modal' => 'view',
                    ], merge: true)
                    ->schema([
                        Section::make()
                            ->columns(4)
                            ->schema([
                                TextEntry::make('title')
                                    ->label('Tiêu đề tài liệu')
                                    ->hiddenLabel()
                                    ->weight('bold')
                                    ->extraAttributes(['class' => 'admin-legal-title-entry'])
                                    ->columnSpanFull(),
                                TextEntry::make('publication_status')
                                    ->label('Trạng thái')
                                    ->state(static fn (LegalDocument $record): string => self::publicationLabel($record))
                                    ->badge()
                                    ->color(static fn (string $state): string => $state === 'Bản nháp' ? 'warning' : 'success'),
                                TextEntry::make('kind')
                                    ->label('Loại tài liệu')
                                    ->badge()
                                    ->formatStateUsing(fn (string $state): string => self::kindLabel($state))
                                    ->color(fn (string $state): string => $state === 'privacy' ? 'success' : 'info'),
                                TextEntry::make('version')
                                    ->label('Phiên bản')
                                    ->badge()
                                    ->color('gray'),
                                TextEntry::make('effective_at')
                                    ->label('Hiệu lực từ')
                                    ->dateTime('d/m/Y H:i')
                                    ->placeholder('Chưa có ngày hiệu lực'),
                            ]),
                        Section::make('Nội dung chi tiết')
                            ->schema([
                                RepeatableEntry::make('sections')
                                    ->hiddenLabel()
                                    ->schema([
                                        TextEntry::make('title')
                                            ->label('Tiêu đề mục')
                                            ->hiddenLabel()
                                            ->weight('bold'),
                                        TextEntry::make('body')
                                            ->label('Nội dung')
                                            ->hiddenLabel()
                                            ->prose(),
                                    ]),
                            ]),
                    ]),
                EditAction::make()
                    ->visible(fn (LegalDocument $record): bool => $record->published_at === null)
                    ->modalHeading('Chỉnh sửa bản nháp')
                    ->modalSubmitActionLabel('Lưu nháp')
                    ->modalCancelActionLabel('Hủy')
                    ->stickyModalHeader()
                    ->stickyModalFooter()
                    ->extraAttributes(['x-on:click.capture' => self::FOCUS_ON_TRUSTED_POINTER], merge: true)
                    ->extraModalWindowAttributes(['data-admin-legal-modal' => 'edit'], merge: true)
                    ->using(function (LegalDocument $record, array $data, Action $action): LegalDocument {
                        abort_unless(auth()->user()?->is_admin, 403);

                        try {
                            return DB::transaction(function () use ($record, $data): LegalDocument {
                                $draft = LegalDocument::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                                abort_if($draft->published_at !== null, 409);
                                $draft->update($data);

                                return $draft;
                            });
                        } catch (HttpException $e) {
                            throw $e;
                        } catch (Throwable $e) {
                            report($e);
                            Notification::make()->title('Không thể lưu tài liệu. Vui lòng thử lại sau.')->danger()->send();
                            $action->halt();

                            return $record->fresh() ?? $record;
                        }
                    }),
                Action::make('publish')
                    ->label('Xuất bản')
                    ->icon(Heroicon::OutlinedRocketLaunch)
                    ->color('success')
                    ->requiresConfirmation()
                    ->extraAttributes([
                        'aria-label' => 'Xuất bản ngay',
                        'x-on:click.capture' => self::FOCUS_ON_TRUSTED_POINTER,
                    ], merge: true)
                    ->extraModalWindowAttributes(['data-admin-legal-modal' => 'publish'], merge: true)
                    ->modalHeading(static fn (LegalDocument $record): string => "Xuất bản v{$record->version}?")
                    ->modalDescription(static fn (LegalDocument $record): string => "Kiểm tra nội dung tài liệu \"{$record->title}\" trước khi xuất bản. Bản đã xuất bản không được chỉnh sửa.")
                    ->modalSubmitActionLabel('Xuất bản ngay')
                    ->visible(fn (LegalDocument $record): bool => $record->published_at === null)
                    ->action(function (LegalDocument $record, Action $action): void {
                        abort_unless(auth()->user()?->is_admin, 403);

                        try {
                            DB::transaction(function () use ($record): void {
                                $draft = LegalDocument::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                                abort_if($draft->published_at !== null, 409);
                                $draft->update(['published_at' => now(), 'effective_at' => now()]);
                            });
                        } catch (HttpException $e) {
                            throw $e;
                        } catch (Throwable $e) {
                            report($e);
                            Notification::make()->title('Không thể xuất bản tài liệu. Vui lòng thử lại sau.')->danger()->send();
                            $action->halt();
                        }

                        Notification::make()->title('Đã xuất bản tài liệu pháp lý')->success()->send();
                    }),
            ])
            ->defaultSort('id', 'desc');

        return AdminTable::applyEmptyState(
            $table,
            'Chưa có tài liệu pháp lý nào',
            'Tạo bản nháp Điều khoản sử dụng hoặc Chính sách bảo mật và xuất bản khi đã kiểm duyệt xong.',
            Heroicon::OutlinedDocumentText,
            [
                self::draftCreateAction(CreateAction::make('createEmpty'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => self::canCreate()),
            ],
        );
    }

    public static function getPages(): array
    {
        return ['index' => ManageLegalDocuments::route('/')];
    }

    private static function publicationLabel(LegalDocument $record): string
    {
        return $record->published_at === null ? 'Bản nháp' : 'Đã xuất bản';
    }

    private static function effectiveDateDescription(LegalDocument $record): ?string
    {
        if ($record->effective_at === null) {
            return $record->published_at === null ? null : 'Chưa có ngày hiệu lực';
        }

        $prefix = $record->published_at === null ? 'Ngày hiệu lực dự kiến: ' : 'Hiệu lực: ';

        return $prefix.$record->effective_at->format('d/m/Y H:i');
    }

    private static function kindLabel(string $kind): string
    {
        return match ($kind) {
            'terms' => 'Điều khoản sử dụng',
            'privacy' => 'Chính sách bảo mật',
            default => $kind,
        };
    }
}
