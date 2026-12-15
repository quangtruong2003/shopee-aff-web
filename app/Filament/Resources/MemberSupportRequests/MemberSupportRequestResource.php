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
use finfo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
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

    /**
     * @var array<string, string>
     */
    public const REPLY_STATUSES = [
        'reviewing' => 'Đang kiểm tra',
        'needs_info' => 'Cần bổ sung',
        'resolved' => 'Đã giải quyết',
    ];

    public static function canViewAny(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('reference')->label('Mã')->searchable()->copyable(),
            TextColumn::make('user_id')
                ->label('Thành viên')
                ->formatStateUsing(fn (int $state): string => "u{$state}"),
            TextColumn::make('kind')
                ->label('Loại')
                ->formatStateUsing(fn (string $state): string => $state === 'missing_order' ? 'Báo thiếu đơn' : 'Hỗ trợ chung'),
            TextColumn::make('status')
                ->label('Trạng thái')
                ->formatStateUsing(fn (string $state): string => MemberSupportRequest::STATUSES[$state] ?? $state)
                ->color(fn (string $state): string => match ($state) {
                    'received' => 'warning',
                    'reviewing' => 'info',
                    'needs_info' => 'danger',
                    'resolved' => 'success',
                    default => 'gray',
                })
                ->badge(),
            TextColumn::make('created_at')
                ->label('Tiếp nhận')
                ->dateTime('d/m/Y H:i', 'Asia/Ho_Chi_Minh')
                ->sortable(),
        ])->filters([
            SelectFilter::make('status')->label('Trạng thái')->options(MemberSupportRequest::STATUSES),
        ])
            ->recordActions([
                Action::make('respond')
                    ->label('Xem và phản hồi')
                    ->schema([
                        Textarea::make('details')->label('Nội dung yêu cầu')->rows(6)->disabled()->dehydrated(false),
                        Select::make('status')
                            ->label('Trạng thái xử lý')
                            ->options(self::REPLY_STATUSES)
                            ->required(),
                        Textarea::make('reply')
                            ->label('Phản hồi')
                            ->required()
                            ->maxLength(2000)
                            ->helperText('Không nhập OTP, tỷ lệ hoa hồng, thông tin ngân hàng. Không cộng tiền từ bằng chứng.'),
                    ])
                    ->fillForm(fn (MemberSupportRequest $record): array => [
                        'details' => self::formatSupportDetails($record->details),
                        'status' => array_key_exists($record->status, self::REPLY_STATUSES) ? $record->status : 'reviewing',
                        'reply' => $record->reply,
                    ])
                    ->visible(fn (MemberSupportRequest $record): bool => $record->status !== 'resolved')
                    ->action(function (MemberSupportRequest $record, array $data): void {
                        $admin = auth('admin')->user();
                        abort_unless($admin instanceof User && $admin->is_admin, 403);
                        DB::transaction(function () use ($record, $data, $admin): void {
                            $user = User::query()->whereKey($record->user_id)->lockForUpdate()->firstOrFail();
                            $row = MemberSupportRequest::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                            abort_unless(
                                $row->user_id === $user->id
                                && $row->status !== 'resolved'
                                && array_key_exists((string) $data['status'], self::REPLY_STATUSES)
                                && filled(trim((string) $data['reply'])),
                                409,
                            );
                            $row->forceFill(['status' => $data['status'], 'reply' => trim((string) $data['reply'])])->save();
                            $audit = DB::table('telegram_operations_audit')->insertGetId([
                                'actor_id' => $admin->id,
                                'action' => 'support_reply',
                                'subject' => $row->reference,
                                'reason' => (string) $data['status'],
                                'created_at' => now(),
                            ]);
                            if (MemberNotificationOutbox::configured()) {
                                app(MemberNotificationOutbox::class)->emit($user, 'support_updated', (string) $audit, ['code' => $row->reference]);
                            }
                        });
                        Notification::make()->title('Đã cập nhật yêu cầu hỗ trợ')->success()->send();
                    }),
                Action::make('evidence')
                    ->label('Tải ảnh chứng minh')
                    ->visible(fn (MemberSupportRequest $record): bool => filled($record->evidence_path))
                    ->action(function (MemberSupportRequest $record) {
                        $admin = auth('admin')->user();
                        abort_unless($admin instanceof User && $admin->is_admin, 403);
                        $path = $record->fresh()?->evidence_path;
                        abort_unless(is_string($path) && preg_match('/^support-evidence\/[a-f0-9-]{36}\.enc$/D', $path) && Storage::disk('local')->exists($path), 404);
                        $content = Crypt::decryptString(Storage::disk('local')->get($path));

                        [$mime, $ext] = self::detectEvidenceMimeAndExtension($content);
                        $filename = 'evidence-'.$record->reference.'.'.$ext;

                        DB::table('telegram_operations_audit')->insert([
                            'actor_id' => $admin->id,
                            'action' => 'support_evidence_downloaded',
                            'subject' => (string) $record->reference,
                            'reason' => 'Tải ảnh chứng minh hỗ trợ ('.$mime.')',
                            'created_at' => now(),
                        ]);

                        return response()->streamDownload(
                            static function () use ($content): void {
                                echo $content;
                            },
                            $filename,
                            [
                                'Content-Type' => $mime,
                                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                                'Cache-Control' => 'private, no-store',
                                'X-Content-Type-Options' => 'nosniff',
                            ],
                        );
                    }),
            ])->defaultSort('created_at', 'desc');
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function detectEvidenceMimeAndExtension(string $bytes): array
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return ['image/png', 'png'];
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return ['image/jpeg', 'jpg'];
        }
        if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return ['image/webp', 'webp'];
        }

        if (class_exists(finfo::class)) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detected = $finfo->buffer($bytes);
            if ($detected === 'image/png') {
                return ['image/png', 'png'];
            }
            if ($detected === 'image/jpeg') {
                return ['image/jpeg', 'jpg'];
            }
            if ($detected === 'image/webp') {
                return ['image/webp', 'webp'];
            }
        }

        return ['application/octet-stream', 'bin'];
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    public static function formatSupportDetails(?array $details): string
    {
        if (! is_array($details) || $details === []) {
            return 'Không có nội dung chi tiết.';
        }

        $kindLabels = [
            'missing_order' => 'Thiếu đơn hàng',
            'general' => 'Hỗ trợ chung',
        ];

        $labels = [
            'kind' => 'Phân loại',
            'order_code' => 'Mã đơn hàng',
            'ordered_on' => 'Ngày đặt hàng',
            'product' => 'Sản phẩm',
            'message' => 'Nội dung chi tiết',
        ];

        $lines = [];
        foreach ($details as $key => $value) {
            if ($key === 'followups' || $value === null || $value === '') {
                continue;
            }
            $label = $labels[$key] ?? (string) $key;
            if ($key === 'kind' && is_string($value)) {
                $text = $kindLabels[$value] ?? $value;
            } elseif (is_scalar($value)) {
                $text = (string) $value;
            } else {
                continue;
            }
            $lines[] = "{$label}: {$text}";
        }

        $followups = $details['followups'] ?? null;
        if (is_array($followups) && $followups !== []) {
            $lines[] = '';
            $lines[] = 'Thông tin bổ sung từ thành viên:';
            foreach ($followups as $idx => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $msg = trim((string) ($entry['message'] ?? ''));
                if ($msg === '') {
                    continue;
                }
                $time = filled($entry['created_at'] ?? null)
                    ? Carbon::parse((string) $entry['created_at'])->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y')
                    : '—';
                $evidenceNote = ! empty($entry['has_evidence']) ? ' [kèm ảnh chứng minh mới]' : '';
                $num = (int) $idx + 1;
                $lines[] = "{$num}. [{$time}]{$evidenceNote} {$msg}";
            }
        }

        return $lines !== [] ? trim(implode("\n", $lines)) : 'Không có nội dung chi tiết.';
    }

    public static function getPages(): array
    {
        return ['index' => ManageMemberSupportRequests::route('/')];
    }
}
