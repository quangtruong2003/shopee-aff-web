<?php

namespace App\Filament\Resources\AccountMergeRequests;

use App\Filament\Resources\AccountMergeRequests\Pages\ManageAccountMergeRequests;
use App\Models\AccountMergeRequest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class AccountMergeRequestResource extends Resource
{
    protected static ?string $model = AccountMergeRequest::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pháp lý & quyền riêng tư';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Hợp nhất tài khoản';

    protected static ?string $modelLabel = 'Yêu cầu hợp nhất';

    protected static ?string $pluralModelLabel = 'Yêu cầu hợp nhất';

    public static function canViewAny(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = AccountMergeRequest::query()->where('status', 'review')->count();

        return $count ? (string) $count : null;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('Mã yêu cầu')->searchable()->copyable(),
            TextColumn::make('source_user_id')->label('Nguồn'),
            TextColumn::make('target_user_id')->label('Giữ lại'),
            TextColumn::make('status')->label('Trạng thái')->badge(),
            TextColumn::make('source_confirmed_at')->label('Telegram xác nhận')->dateTime('d/m/Y H:i'),
            TextColumn::make('created_at')->label('Ngày tạo')->dateTime('d/m/Y H:i')->sortable(),
        ])->filters([
            SelectFilter::make('status')->options(['review' => 'Cần xét duyệt', 'completed' => 'Hoàn tất', 'confirmed' => 'Đã xác nhận Telegram', 'cancelled' => 'Đã hủy', 'review_closed' => 'Đã đóng xét duyệt']),
        ])->recordActions([
            Action::make('review')->label('Xem đối chiếu')->schema([
                Textarea::make('preview')->label('Bản đối chiếu khi xác nhận')->rows(12)->disabled()->dehydrated(false),
                Textarea::make('reason')->label('Kết quả xét duyệt / lý do đóng')->required()->minLength(10)->maxLength(500),
            ])->fillForm(fn (AccountMergeRequest $record) => ['preview' => json_encode($record->preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)])
                ->modalSubmitActionLabel('Đóng yêu cầu (không chuyển tiền)')
                ->visible(fn (AccountMergeRequest $record) => $record->status === 'review')
                ->action(function (AccountMergeRequest $record, array $data): void {
                    $admin = auth('admin')->user();
                    abort_unless($admin?->is_admin, 403);
                    $changed = DB::table('account_merge_requests')->where('id', $record->id)->where('status', 'review')->update([
                        'status' => 'review_closed', 'reviewed_by' => $admin->id, 'review_note' => trim($data['reason']), 'reviewed_at' => now(), 'updated_at' => now(),
                    ]);
                    Notification::make()->title($changed ? 'Đã đóng yêu cầu, không thay đổi số dư.' : 'Yêu cầu đã thay đổi.')->send();
                }),
        ])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ManageAccountMergeRequests::route('/')];
    }
}
