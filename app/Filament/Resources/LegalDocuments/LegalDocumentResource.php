<?php

namespace App\Filament\Resources\LegalDocuments;

use App\Filament\Resources\LegalDocuments\Pages\ManageLegalDocuments;
use App\Filament\Support\AdminTable;
use App\Models\LegalDocument;
use BackedEnum;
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
                ->placeholder('Ví dụ: 1.0 hoặc 2.1')
                ->helperText('Định dạng số phiên bản (VD: 1.0, 1.2.1).')
                ->required()
                ->maxLength(32)
                ->rule('regex:/^[0-9]+(?:\.[0-9]+){1,3}$/'),
            TextInput::make('title')
                ->label('Tiêu đề tài liệu')
                ->placeholder('Ví dụ: Điều khoản sử dụng dịch vụ Hoàn Tiền Shopee')
                ->required()
                ->maxLength(200)
                ->columnSpanFull(),
            Repeater::make('sections')
                ->label('Các mục nội dung')
                ->helperText('Chia văn bản thành từng mục rõ ràng để hiển thị mục lục tự động trên trang công khai.')
                ->schema([
                    TextInput::make('title')
                        ->label('Tiêu đề mục')
                        ->placeholder('Ví dụ: 1. Phạm vi áp dụng')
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
            ->columns([
                TextColumn::make('kind')
                    ->label('Loại tài liệu')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::kindLabel($state))
                    ->color(fn (string $state): string => $state === 'privacy' ? 'success' : 'info'),
                TextColumn::make('version')
                    ->label('Phiên bản')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('title')
                    ->label('Tiêu đề')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('effective_at')
                    ->label('Hiệu lực')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Bản nháp')
                    ->sortable(),
            ])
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
                    ->label('Xem nội dung')
                    ->modalHeading(fn (LegalDocument $record): string => "{$record->title} (v{$record->version})")
                    ->modalWidth('4xl')
                    ->stickyModalHeader()
                    ->stickyModalFooter()
                    ->extraModalWindowAttributes(['autofocus' => true, 'tabindex' => '-1'])
                    ->schema([
                        Section::make('Thông tin phiên bản')
                            ->columns(3)
                            ->schema([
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
                                    ->placeholder('Bản nháp (chưa xuất bản)'),
                            ]),
                        Section::make('Nội dung chi tiết')
                            ->schema([
                                RepeatableEntry::make('sections')
                                    ->hiddenLabel()
                                    ->schema([
                                        TextEntry::make('title')
                                            ->label('Tiêu đề mục')
                                            ->weight('bold'),
                                        TextEntry::make('body')
                                            ->label('Nội dung')
                                            ->prose(),
                                    ]),
                            ]),
                    ]),
                EditAction::make()->visible(fn (LegalDocument $record): bool => $record->published_at === null)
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
                    ->label('Xuất bản ngay')
                    ->icon(Heroicon::OutlinedRocketLaunch)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('Kiểm tra nội dung trước khi xuất bản. Bản đã xuất bản không được chỉnh sửa.')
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
                CreateAction::make('createEmpty')
                    ->label('Tạo tài liệu pháp lý')
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => self::canCreate()),
            ],
        );
    }

    public static function getPages(): array
    {
        return ['index' => ManageLegalDocuments::route('/')];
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
