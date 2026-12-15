<?php

namespace App\Filament\Resources\MemberSupportRequests;

use App\Filament\Resources\MemberSupportRequests\Pages\ManageMemberSupportRequests;
use App\Models\MemberSupportRequest;
use App\Models\User;
use App\Services\MemberNotificationOutbox;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

class MemberSupportRequestResource extends Resource
{
    protected static ?string $model = MemberSupportRequest::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pháp lý & Riêng tư';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-lifebuoy';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Yêu cầu hỗ trợ';

    protected static ?string $modelLabel = 'Yêu cầu hỗ trợ';

    protected static ?string $pluralModelLabel = 'Yêu cầu hỗ trợ';

    public static function canViewAny(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('reference')->label('Mã')->searchable()->copyable(),
            TextColumn::make('user_id')->label('Thành viên'),
            TextColumn::make('kind')->label('Loại')->formatStateUsing(fn ($state) => $state === 'missing_order' ? 'Báo thiếu đơn' : 'Hỗ trợ chung'),
            TextColumn::make('status')->label('Trạng thái')->formatStateUsing(fn ($state) => MemberSupportRequest::STATUSES[$state])->badge(),
            TextColumn::make('created_at')->label('Tiếp nhận')->dateTime('d/m/Y H:i'),
        ])->filters([SelectFilter::make('status')->options(MemberSupportRequest::STATUSES)])
            ->recordActions([
                Action::make('respond')->label('Xem và phản hồi')->schema([
                    Textarea::make('details')->label('Nội dung yêu cầu')->disabled()->dehydrated(false),
                    Select::make('status')->label('Trạng thái')->options(MemberSupportRequest::STATUSES)->required(),
                    Textarea::make('reply')->label('Phản hồi')->required()->maxLength(2000)->helperText('Không nhập OTP, tỷ lệ hoa hồng, thông tin ngân hàng. Không cộng tiền từ bằng chứng.'),
                ])->fillForm(fn (MemberSupportRequest $record) => ['details' => json_encode($record->details, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), 'status' => $record->status, 'reply' => $record->reply])
                    ->visible(fn (MemberSupportRequest $record) => $record->status !== 'resolved')
                    ->action(function (MemberSupportRequest $record, array $data): void {
                        $admin = auth('admin')->user();
                        abort_unless($admin?->is_admin, 403);
                        DB::transaction(function () use ($record, $data, $admin): void {
                            $user = User::query()->whereKey($record->user_id)->lockForUpdate()->firstOrFail();
                            $row = MemberSupportRequest::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                            abort_unless($row->user_id === $user->id && $row->status !== 'resolved' && in_array($data['status'], ['reviewing', 'needs_info', 'resolved'], true) && filled(trim($data['reply'])), 409);
                            $row->forceFill(['status' => $data['status'], 'reply' => trim($data['reply'])])->save();
                            $audit = DB::table('telegram_operations_audit')->insertGetId(['actor_id' => $admin->id, 'action' => 'support_reply', 'subject' => $row->reference, 'reason' => $data['status'], 'created_at' => now()]);
                            if (MemberNotificationOutbox::configured()) {
                                app(MemberNotificationOutbox::class)->emit($user, 'support_updated', (string) $audit, ['code' => $row->reference]);
                            }
                        });
                        Notification::make()->title('Đã cập nhật yêu cầu')->success()->send();
                    }),
                Action::make('evidence')->label('Tải ảnh chứng minh')->visible(fn (MemberSupportRequest $record) => filled($record->evidence_path))
                    ->action(function (MemberSupportRequest $record) {
                        abort_unless(auth('admin')->user()?->is_admin, 403);
                        $path = $record->fresh()?->evidence_path;
                        abort_unless(is_string($path) && preg_match('/^support-evidence\/[a-f0-9-]{36}\.enc$/D', $path) && Storage::disk('local')->exists($path), 404);
                        $content = Crypt::decryptString(Storage::disk('local')->get($path));

                        return response()->streamDownload(fn () => print ($content), 'evidence-'.$record->reference.'.bin', ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
                    }),
            ])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ManageMemberSupportRequests::route('/')];
    }
}
