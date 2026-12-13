<?php

namespace App\Filament\Resources\PrivacyRequests;

use App\Filament\Resources\PrivacyRequests\Pages\ManagePrivacyRequests;
use App\Models\PrivacyRequest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnitEnum;

class PrivacyRequestResource extends Resource
{
    protected static ?string $model = PrivacyRequest::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pháp lý & quyền riêng tư';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Yêu cầu dữ liệu và khiếu nại';

    protected static ?string $modelLabel = 'Yêu cầu dữ liệu và khiếu nại';

    protected static ?string $pluralModelLabel = 'Yêu cầu dữ liệu và khiếu nại';

    public static function getNavigationBadge(): ?string
    {
        $open = PrivacyRequest::query()
            ->whereIn('status', ['received', 'reviewing'])
            ->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        $overdue = PrivacyRequest::query()
            ->whereIn('status', ['received', 'reviewing'])
            ->where('response_due_at', '<', now())
            ->exists();

        return $overdue ? 'danger' : 'warning';
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('reference')->label('Mã')->searchable()->copyable(),
            TextColumn::make('user_id')->label('Tài khoản'),
            TextColumn::make('kind')->label('Loại')->formatStateUsing(fn (string $state): string => PrivacyRequest::KINDS[$state]),
            TextColumn::make('status')->label('Trạng thái')->formatStateUsing(fn (string $state): string => PrivacyRequest::STATUSES[$state])->badge(),
            TextColumn::make('response_due_at')->label('Mốc phản hồi nội bộ')->dateTime('d/m/Y H:i'),
            TextColumn::make('completion_due_at')->label('Mốc hoàn tất nội bộ')->dateTime('d/m/Y H:i')->sortable(),
            TextColumn::make('first_response_at')->label('Phản hồi đầu tiên')->dateTime('d/m/Y H:i'),
            TextColumn::make('created_at')->label('Tiếp nhận')->dateTime('d/m/Y H:i'),
        ])->filters([
            SelectFilter::make('status')
                ->label('Trạng thái')
                ->options(PrivacyRequest::STATUSES),
        ])->recordActions([
            Action::make('respond')->label('Xem và phản hồi')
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
                ->action(function (PrivacyRequest $record, array $data): void {
                    try {
                        $record->respond(auth()->user(), $data['status'], $data['message']);
                        Notification::make()->title('Đã gửi phản hồi và cập nhật trạng thái')->success()->send();
                    } catch (ValidationException $e) {
                        $message = $e->validator->errors()->first();

                        Notification::make()->title($message !== '' ? $message : 'Phản hồi không hợp lệ.')->danger()->send();
                    } catch (Throwable $e) {
                        report($e);

                        Notification::make()->title('Không thể gửi phản hồi. Vui lòng thử lại sau.')->danger()->send();
                    }
                }),
        ])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ManagePrivacyRequests::route('/')];
    }
}
