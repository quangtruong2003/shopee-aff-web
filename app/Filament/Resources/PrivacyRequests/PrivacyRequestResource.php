<?php

namespace App\Filament\Resources\PrivacyRequests;

use App\Filament\Resources\PrivacyRequests\Pages\ManagePrivacyRequests;
use App\Filament\Support\AdminTable;
use App\Models\PrivacyRequest;
use App\Services\AdminNavigationBadgeService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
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

    protected static string|UnitEnum|null $navigationGroup = 'Pháp lý & Riêng tư';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Yêu cầu & Khiếu nại';

    protected static ?string $modelLabel = 'Yêu cầu & Khiếu nại';

    protected static ?string $pluralModelLabel = 'Yêu cầu & Khiếu nại';

    public static function getNavigationBadge(): ?string
    {
        $open = AdminNavigationBadgeService::openPrivacyRequestsCount();

        return $open > 0 ? "{$open} yêu cầu" : null;
    }

    public static function getNavigationBadgeTooltip(): string
    {
        $open = AdminNavigationBadgeService::openPrivacyRequestsCount();

        if ($open <= 0) {
            return 'Không có yêu cầu nào đang mở';
        }

        return AdminNavigationBadgeService::hasOverduePrivacyRequests()
            ? "{$open} yêu cầu đang mở, có yêu cầu quá mốc phản hồi"
            : "{$open} yêu cầu đang mở";
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return AdminNavigationBadgeService::hasOverduePrivacyRequests() ? 'danger' : 'warning';
    }

    public static function table(Table $table): Table
    {
        $table = $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user:id,name'))
            ->searchPlaceholder('Tìm mã yêu cầu hoặc tên thành viên...')
            ->columns([
                TextColumn::make('reference')
                    ->label('Mã yêu cầu')
                    ->limit(18)
                    ->tooltip(fn (PrivacyRequest $record): string => $record->reference)
                    ->searchable()
                    ->copyable(),
                TextColumn::make('kind')
                    ->label('Loại yêu cầu')
                    ->formatStateUsing(fn (string $state): string => PrivacyRequest::KINDS[$state] ?? $state)
                    ->description(fn (PrivacyRequest $record): string => $record->user ? "Thành viên: {$record->user->name} (u{$record->user_id})" : 'Thành viên #'.$record->user_id)
                    ->wrap()
                    ->width('14rem'),
                TextColumn::make('status')
                    ->label('Trạng thái')
                    ->wrap()
                    ->formatStateUsing(fn (string $state): string => PrivacyRequest::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'received' => 'warning',
                        'reviewing' => 'info',
                        'responded' => 'success',
                        'closed' => 'gray',
                        default => 'gray',
                    })
                    ->badge(),
                TextColumn::make('response_due_at')
                    ->label('Hạn phản hồi')
                    ->dateTime('d/m/Y H:i')
                    ->color(fn (PrivacyRequest $record): ?string => self::isOverdue($record) ? 'danger' : null)
                    ->weight(fn (PrivacyRequest $record): ?string => self::isOverdue($record) ? 'bold' : null)
                    ->description(fn (PrivacyRequest $record): ?string => self::isOverdue($record) ? 'Quá mốc phản hồi' : null)
                    ->sortable(),
                TextColumn::make('completion_due_at')
                    ->label('Hạn hoàn tất')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->color(fn (PrivacyRequest $record): ?string => self::isCompletionOverdue($record) ? 'danger' : null)
                    ->weight(fn (PrivacyRequest $record): ?string => self::isCompletionOverdue($record) ? 'bold' : null)
                    ->description(fn (PrivacyRequest $record): ?string => self::isCompletionOverdue($record) ? 'Quá mốc hoàn tất' : null)
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Tiếp nhận')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('first_response_at')
                    ->label('Phản hồi đầu tiên')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Chưa phản hồi')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('user.name')
                    ->label('Thành viên')
                    ->formatStateUsing(fn (?string $state, PrivacyRequest $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "u{$record->user_id}")
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Trạng thái')
                    ->options(PrivacyRequest::STATUSES),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()
                        ->label('Xem chi tiết')
                        ->modalHeading(fn (PrivacyRequest $record): string => 'Chi tiết yêu cầu '.$record->reference)
                        ->modalWidth('3xl')
                        ->schema([
                            Section::make('Thông tin chung')
                                ->columns(2)
                                ->schema([
                                    TextEntry::make('reference')
                                        ->label('Mã yêu cầu')
                                        ->copyable(),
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
                        ->modalHeading(fn (PrivacyRequest $record): string => 'Yêu cầu '.$record->reference)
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
                ])->label('Xử lý')->button(),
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

    private static function isCompletionOverdue(PrivacyRequest $record): bool
    {
        return in_array($record->status, ['received', 'reviewing'], true)
            && $record->completion_due_at !== null
            && $record->completion_due_at->isPast();
    }
}
