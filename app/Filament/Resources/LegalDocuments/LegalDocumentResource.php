<?php

namespace App\Filament\Resources\LegalDocuments;

use App\Filament\Resources\LegalDocuments\Pages\ManageLegalDocuments;
use App\Models\LegalDocument;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use UnitEnum;

class LegalDocumentResource extends Resource
{
    protected static ?string $model = LegalDocument::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pháp lý & quyền riêng tư';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Tài liệu pháp lý';

    protected static ?string $modelLabel = 'Tài liệu pháp lý';

    protected static ?string $pluralModelLabel = 'Tài liệu pháp lý';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('kind')->label('Loại')->options(['terms' => 'Điều khoản', 'privacy' => 'Bảo mật'])->required(),
            TextInput::make('version')->label('Phiên bản')->required()->maxLength(32)->rule('regex:/^[0-9]+(?:\.[0-9]+){1,3}$/'),
            TextInput::make('title')->label('Tiêu đề')->required()->maxLength(200),
            Repeater::make('sections')->label('Nội dung')->schema([
                TextInput::make('title')->required()->maxLength(200),
                Textarea::make('body')->required()->maxLength(12000)->rows(5),
            ])->minItems(1)->maxItems(40)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('kind')->label('Loại'),
            TextColumn::make('version')->label('Phiên bản'),
            TextColumn::make('title')->label('Tiêu đề'),
            TextColumn::make('effective_at')->label('Hiệu lực')->dateTime('d/m/Y H:i')->placeholder('Bản nháp'),
        ])->recordActions([
            EditAction::make()->visible(fn (LegalDocument $record): bool => $record->published_at === null)
                ->using(function (LegalDocument $record, array $data): LegalDocument {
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

                        return $record->fresh() ?? $record;
                    }
                }),
            Action::make('publish')->label('Xuất bản ngay')->requiresConfirmation()
                ->modalDescription('Kiểm tra nội dung trước khi xuất bản. Bản đã xuất bản không được chỉnh sửa.')
                ->visible(fn (LegalDocument $record): bool => $record->published_at === null)
                ->action(function (LegalDocument $record): void {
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

                        return;
                    }

                    Notification::make()->title('Đã xuất bản tài liệu pháp lý')->success()->send();
                }),
        ])->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ManageLegalDocuments::route('/')];
    }
}
