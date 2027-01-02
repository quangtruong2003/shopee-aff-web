<?php

namespace App\Filament\Resources\PrivacyRequests;

use App\Filament\Resources\PrivacyRequests\Pages\ManagePrivacyRequests;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\PrivacyRequest;
use App\Services\AdminNavigationBadgeService;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnitEnum;

class PrivacyRequestResource extends Resource
{
    protected static ?string $model = PrivacyRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Pháp lý & Riêng tư';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Yêu cầu & Khiếu nại';

    protected static ?string $modelLabel = 'Yêu cầu & Khiếu nại';

    protected static ?string $pluralModelLabel = 'Yêu cầu & Khiếu nại';

    private const LAYOUT_OWNER = 'privacy-requests';

    public static function getNavigationBadge(): ?string
    {
        $open = AdminNavigationBadgeService::openPrivacyRequestsCount();

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return AdminNavigationBadgeService::hasOverduePrivacyRequests() ? 'danger' : 'warning';
    }

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(parent::getNavigationItems(), static fn (): AdminLoadingRegion => self::loadingRegion());
    }

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminTableLayout::loadingRegion(
            self::columnDefinitions(),
            tabs: ['short', 'short', 'short', 'short'],
            toolbar: ['long', 'control', 'control'],
            preferencesKey: self::LAYOUT_OWNER,
            tabLabels: ['Tất cả', 'Đang mở', 'Quá hạn', 'Đã đóng'],
            afterActions: true,
        );
    }

    /**
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', toggleable?: bool, hiddenByDefault?: true, column: Closure(string, string): Column}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'reference' => [
                'label' => 'Mã yêu cầu',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'copy',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (string $state): string => strlen($state) > 13
                        ? substr($state, 0, 8).'…'.substr($state, -4)
                        : $state)
                    ->tooltip(fn (PrivacyRequest $record): string => $record->reference)
                    ->searchable()
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->copyableState(fn (PrivacyRequest $record): string => $record->reference)
                    ->disabledClick(),
            ],
            'status' => [
                'label' => 'Trạng thái',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'badge',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (string $state): string => PrivacyRequest::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'received' => 'warning',
                        'reviewing' => 'info',
                        'responded' => 'success',
                        'closed' => 'gray',
                        default => 'gray',
                    })
                    ->badge(),
            ],
            'response_due_at' => [
                'label' => 'Mốc phản hồi nội bộ',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->color(fn (PrivacyRequest $record): ?string => self::isOverdue($record) ? 'danger' : null)
                    ->weight(fn (PrivacyRequest $record): ?string => self::isOverdue($record) ? 'bold' : null)
                    ->description(fn (PrivacyRequest $record): ?string => self::isOverdue($record) ? 'Quá mốc phản hồi' : null),
            ],
            'completion_due_at' => [
                'label' => 'Mốc hoàn tất nội bộ',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ],
            'kind' => [
                'label' => 'Loại yêu cầu',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (string $state): string => PrivacyRequest::KINDS[$state] ?? $state)
                    ->wrap(),
            ],
            'user.name' => [
                'label' => 'Thành viên',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(fn (?string $state, PrivacyRequest $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "u{$record->user_id}")
                    ->placeholder('—')
                    ->searchable(),
            ],
            'first_response_at' => [
                'label' => 'Phản hồi đầu tiên',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Chưa phản hồi'),
            ],
            'created_at' => [
                'label' => 'Tiếp nhận',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
        ];
    }

    public static function table(Table $table): Table
    {
        $table = $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user:id,name'))
            ->searchPlaceholder('Tìm mã yêu cầu hoặc tên thành viên...')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                SelectFilter::make('status')
                    ->label('Trạng thái')
                    ->options(PrivacyRequest::STATUSES),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Xem chi tiết')
                    ->modalHeading('Chi tiết yêu cầu')
                    ->modalWidth('3xl')
                    ->schema([
                        Section::make('Thông tin chung')
                            ->columns(2)
                            ->schema([
                                TextEntry::make('reference')
                                    ->label('Mã yêu cầu')
                                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                                    ->iconPosition(IconPosition::After)
                                    ->copyable()
                                    ->wrap()
                                    ->columnSpanFull(),
                                TextEntry::make('user.name')
                                    ->label('Thành viên')
                                    ->formatStateUsing(fn (?string $state, PrivacyRequest $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "u{$record->user_id}"),
                                TextEntry::make('kind')
                                    ->label('Loại yêu cầu')
                                    ->formatStateUsing(fn (string $state): string => PrivacyRequest::KINDS[$state] ?? $state),
                                TextEntry::make('status')
                                    ->label('Trạng thái')
                                    ->badge()
                                    ->formatStateUsing(fn (string $state): string => PrivacyRequest::STATUSES[$state] ?? $state)
                                    ->color(fn (string $state): string => match ($state) {
                                        'received' => 'warning',
                                        'reviewing' => 'info',
                                        'responded' => 'success',
                                        'closed' => 'gray',
                                        default => 'gray',
                                    }),
                                TextEntry::make('created_at')
                                    ->label('Tiếp nhận lúc')
                                    ->dateTime('d/m/Y H:i'),
                                TextEntry::make('response_due_at')
                                    ->label('Mốc phản hồi nội bộ')
                                    ->dateTime('d/m/Y H:i')
                                    ->color(fn (PrivacyRequest $record): ?string => self::isOverdue($record) ? 'danger' : null),
                                TextEntry::make('first_response_at')
                                    ->label('Phản hồi đầu tiên')
                                    ->dateTime('d/m/Y H:i')
                                    ->placeholder('Chưa phản hồi'),
                                TextEntry::make('closed_at')
                                    ->label('Đóng yêu cầu lúc')
                                    ->dateTime('d/m/Y H:i')
                                    ->placeholder('Chưa đóng'),
                            ]),
                        Section::make('Nội dung & Lịch sử trao đổi')
                            ->schema([
                                TextEntry::make('message')
                                    ->label('Nội dung yêu cầu ban đầu')
                                    ->prose(),
                                TextEntry::make('event_history')
                                    ->label('Lịch sử xử lý')
                                    ->state(fn (PrivacyRequest $record): string => $record->events()
                                        ->orderBy('id')
                                        ->get()
                                        ->map(fn ($event): string => $event->created_at->format('d/m/Y H:i').' — '.$event->message)
                                        ->implode("\n") ?: 'Chưa có lịch sử xử lý.')
                                    ->prose(),
                            ]),
                    ]),
                Action::make('respond')
                    ->label('Xem và phản hồi')
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->color('primary')
                    ->modalHeading('Phản hồi')
                    ->modalDescription(fn (PrivacyRequest $record): string => 'Mã yêu cầu: '.$record->reference)
                    ->schema([
                        Textarea::make('request_message')->label('Nội dung yêu cầu')->disabled()->dehydrated(false),
                        Textarea::make('history')->label('Lịch sử')->disabled()->dehydrated(false),
                        Select::make('status')->label('Trạng thái mới')->options([
                            'reviewing' => 'Đang xác minh', 'responded' => 'Đã phản hồi', 'closed' => 'Đã kết thúc',
                        ])->required(),
                        Textarea::make('message')->label('Phản hồi cho người dùng')->required()->maxLength(3000)
                            ->helperText('Không gửi bí mật hoặc dữ liệu nhạy cảm chưa được xác minh. Trạng thái không tự động xóa dữ liệu.'),
                    ])->fillForm(fn (PrivacyRequest $record): array => [
                        'request_message' => $record->message,
                        'history' => $record->events()->orderBy('id')->get()->map(fn ($event) => $event->created_at->format('d/m/Y H:i').' — '.$event->message)->implode("\n"),
                    ])->visible(fn (PrivacyRequest $record): bool => $record->status !== 'closed')
                    ->action(function (PrivacyRequest $record, array $data, Action $action): void {
                        try {
                            $record->respond(auth()->user(), $data['status'], $data['message']);
                            Notification::make()->title('Đã gửi phản hồi và cập nhật trạng thái')->success()->send();
                        } catch (ValidationException $e) {
                            $message = $e->validator->errors()->first();

                            Notification::make()->title($message !== '' ? $message : 'Phản hồi không hợp lệ.')->danger()->send();
                            $action->halt();
                        } catch (Throwable $e) {
                            report($e);

                            Notification::make()->title('Không thể gửi phản hồi. Vui lòng thử lại sau.')->danger()->send();
                            $action->halt();
                        }
                    }),
            ])
            ->defaultSort('created_at', 'desc');

        return AdminTable::applyEmptyState(
            $table,
            'Chưa có yêu cầu dữ liệu hoặc khiếu nại nào',
            'Các yêu cầu quyền riêng tư và khiếu nại do thành viên gửi sẽ xuất hiện tại đây để theo dõi và phản hồi.',
            Heroicon::OutlinedShieldCheck,
        );
    }

    public static function getPages(): array
    {
        return ['index' => ManagePrivacyRequests::route('/')];
    }

    private static function isOverdue(PrivacyRequest $record): bool
    {
        return in_array($record->status, ['received', 'reviewing'], true)
            && $record->response_due_at !== null
            && $record->response_due_at->isPast();
    }
}
