<?php

namespace App\Filament\Resources\AccountMergeRequests;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\AccountMergeRequests\Pages\ManageAccountMergeRequests;
use App\Models\AccountMergeRequest;
use App\Models\User;
use App\Services\MemberNotificationOutbox;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class AccountMergeRequestResource extends Resource
{
    protected static ?string $model = AccountMergeRequest::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pháp lý & Riêng tư';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Hợp nhất tài khoản';

    protected static ?string $modelLabel = 'Yêu cầu hợp nhất';

    protected static ?string $pluralModelLabel = 'Yêu cầu hợp nhất';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        'issued' => 'Đã cấp mã',
        'claimed' => 'Đã nhận mã',
        'pending' => 'Chờ xác nhận',
        'confirmed' => 'Đã xác nhận Telegram',
        'review' => 'Cần xét duyệt',
        'completed' => 'Hoàn tất',
        'cancelled' => 'Đã hủy',
        'expired' => 'Hết hạn',
        'review_closed' => 'Đã đóng xét duyệt',
    ];

    /**
     * Maps all 12 canonical conflict codes produced by AccountMergeService::preview()
     * (plus legacy alias keys) into operator-friendly Vietnamese labels.
     *
     * @var array<string, string>
     */
    public const CONFLICT_LABELS = [
        'identity_conflict' => 'Xung đột danh tính tài khoản (quản trị viên hoặc trạng thái liên kết Telegram không hợp lệ)',
        'credential_conflict' => 'Tài khoản nguồn đã có thông tin đăng nhập riêng hoặc tài khoản đích chưa xác minh email/mật khẩu',
        'bank_review' => 'Tài khoản nguồn đang gắn thông tin ngân hàng cần đối soát thủ công',
        'restriction_or_policy' => 'Một tài khoản đang bị khóa rút tiền hoặc có tỷ lệ hoàn VIP khác nhau',
        'terms_required' => 'Một trong hai tài khoản chưa chấp thuận điều khoản sử dụng mới nhất',
        'pending_withdrawal' => 'Một trong hai tài khoản đang có lệnh rút tiền chờ duyệt',
        'open_review' => 'Đang có yêu cầu quyền riêng tư, hỗ trợ hoặc đơn hàng chờ rà soát chưa đóng',
        'alias_chain' => 'Tài khoản nguồn đã từng nhận hợp nhất từ tài khoản khác (không hỗ trợ gộp dây chuyền)',
        'active_shopping' => 'Đang có yêu cầu đổi nhiều link chưa xử lý xong',
        'duplicate_order' => 'Hai tài khoản cùng có mã đơn hàng Shopee trùng nhau',
        'duplicate_favorite' => 'Hai tài khoản cùng lưu chung một sản phẩm yêu thích',
        'ledger_mismatch' => 'Số dư ví âm hoặc sổ cái đang có chênh lệch cần đối soát',
        // Legacy/alias fallbacks
        'different_bank' => 'Hai tài khoản đang gắn thông tin ngân hàng khác nhau',
        'bank_conflict' => 'Thông tin ngân hàng giữa hai tài khoản không trùng khớp',
        'open_withdrawal' => 'Một trong hai tài khoản đang có lệnh rút tiền chờ xử lý',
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

    public static function getNavigationBadge(): ?string
    {
        $count = AccountMergeRequest::query()->where('status', 'review')->count();

        return $count ? (string) $count : null;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')
                ->label('Mã yêu cầu')
                ->searchable()
                ->copyable()
                ->limit(18),
            TextColumn::make('source_user_id')
                ->label('Tài khoản nguồn')
                ->formatStateUsing(fn (?int $state): string => $state !== null ? "u{$state}" : '—'),
            TextColumn::make('target_user_id')
                ->label('Tài khoản giữ lại')
                ->formatStateUsing(fn (?int $state): string => $state !== null ? "u{$state}" : '—'),
            TextColumn::make('status')
                ->label('Trạng thái')
                ->badge()
                ->formatStateUsing(fn (?string $state): string => self::STATUS_LABELS[(string) $state] ?? (string) $state)
                ->color(fn (?string $state): string => match ($state) {
                    'review' => 'warning',
                    'completed' => 'success',
                    'confirmed', 'claimed' => 'info',
                    'review_closed' => 'danger',
                    default => 'gray',
                }),
            TextColumn::make('source_confirmed_at')
                ->label('Telegram xác nhận')
                ->dateTime('d/m/Y H:i', 'Asia/Ho_Chi_Minh')
                ->placeholder('—'),
            TextColumn::make('created_at')
                ->label('Ngày tạo')
                ->dateTime('d/m/Y H:i', 'Asia/Ho_Chi_Minh')
                ->sortable(),
        ])->filters([
            SelectFilter::make('status')->label('Trạng thái')->options(self::STATUS_LABELS),
        ])->recordActions([
            Action::make('review')
                ->label('Xem đối chiếu')
                ->modalDescription(fn (): ?string => AdminStepUp::operationalGraceNotice())
                ->schema([
                    Textarea::make('preview')
                        ->label('Bản đối chiếu khi xác nhận')
                        ->rows(12)
                        ->disabled()
                        ->dehydrated(false),
                    AdminStepUp::operationalPasswordField(),
                    Textarea::make('reason')
                        ->label('Kết quả xét duyệt / lý do đóng')
                        ->required()
                        ->minLength(10)
                        ->maxLength(500),
                ])
                ->fillForm(fn (AccountMergeRequest $record): array => [
                    'preview' => self::formatMergePreview($record->preview),
                ])
                ->modalSubmitActionLabel('Đóng yêu cầu (không chuyển tiền)')
                ->visible(fn (AccountMergeRequest $record): bool => $record->status === 'review')
                ->action(function (AccountMergeRequest $record, array $data): void {
                    $admin = auth('admin')->user();
                    abort_unless($admin instanceof User && $admin->is_admin, 403);

                    AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                    $reason = trim((string) $data['reason']);
                    $changed = DB::transaction(function () use ($record, $admin, $reason): int {
                        $updated = DB::table('account_merge_requests')
                            ->where('id', $record->id)
                            ->where('status', 'review')
                            ->update([
                                'status' => 'review_closed',
                                'reviewed_by' => $admin->id,
                                'review_note' => $reason,
                                'reviewed_at' => now(),
                                'updated_at' => now(),
                            ]);

                        if ($updated === 0) {
                            return 0;
                        }

                        $auditId = DB::table('telegram_operations_audit')->insertGetId([
                            'actor_id' => $admin->id,
                            'action' => 'merge_review_closed',
                            'subject' => (string) $record->id,
                            'reason' => $reason,
                            'created_at' => now(),
                        ]);

                        if (MemberNotificationOutbox::configured()) {
                            $shortCode = 'MERGE-'.strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', (string) $record->id) ?? '', 0, 8));
                            $userIds = array_values(array_unique(array_filter([$record->target_user_id, $record->source_user_id])));
                            $members = User::query()->whereIn('id', $userIds)->whereNull('merged_into_user_id')->get();
                            $outbox = app(MemberNotificationOutbox::class);
                            foreach ($members as $member) {
                                $outbox->emit($member, 'support_updated', 'merge-closed-'.$auditId.'-'.$member->id, ['code' => $shortCode]);
                            }
                        }

                        return $updated;
                    });

                    Notification::make()
                        ->title($changed > 0 ? 'Đã đóng yêu cầu xét duyệt, không thay đổi số dư.' : 'Yêu cầu đã thay đổi trạng thái trước đó.')
                        ->status($changed > 0 ? 'success' : 'warning')
                        ->send();
                }),
        ])->defaultSort('created_at', 'desc');
    }

    /**
     * Formats AccountMergeService::preview() ({source, target, total, reasons}) into readable Vietnamese lines.
     *
     * @param  array<string, mixed>|null  $preview
     */
    public static function formatMergePreview(?array $preview): string
    {
        if (! is_array($preview) || $preview === []) {
            return 'Chưa có dữ liệu đối chiếu.';
        }

        $lines = [];
        $reasons = $preview['reasons'] ?? $preview['conflicts'] ?? $preview['blockers'] ?? null;
        if (is_array($reasons) && $reasons !== []) {
            $lines[] = 'Lý do cần xét duyệt thủ công:';
            foreach ($reasons as $code) {
                $key = is_scalar($code) ? (string) $code : '';
                if ($key === '') {
                    continue;
                }
                $lines[] = '• '.(self::CONFLICT_LABELS[$key] ?? $key);
            }
        }

        if (isset($preview['source']) && is_array($preview['source'])) {
            $lines[] = '';
            $lines[] = self::formatAccountSnapshot('Tài khoản nguồn (Telegram)', $preview['source']);
        }

        if (isset($preview['target']) && is_array($preview['target'])) {
            $lines[] = '';
            $lines[] = self::formatAccountSnapshot('Tài khoản giữ lại (Website)', $preview['target']);
        }

        if (isset($preview['total']) && is_array($preview['total'])) {
            $totalAvail = self::formatVnd((int) ($preview['total']['available'] ?? 0));
            $totalPending = self::formatVnd((int) ($preview['total']['pending'] ?? 0));
            $lines[] = '';
            $lines[] = "Tổng dự kiến sau gộp: Khả dụng {$totalAvail} · Chờ duyệt {$totalPending}";
        }

        $handledKeys = ['reasons', 'conflicts', 'blockers', 'source', 'target', 'total'];
        $flatLabels = [
            'source_user_id' => 'Tài khoản nguồn',
            'target_user_id' => 'Tài khoản giữ lại',
            'source_available_balance' => 'Số dư khả dụng nguồn',
            'source_pending_balance' => 'Số dư chờ duyệt nguồn',
            'target_available_balance' => 'Số dư khả dụng đích',
            'target_pending_balance' => 'Số dư chờ duyệt đích',
            'orders_count' => 'Số đơn hoàn tiền liên quan',
            'links_count' => 'Số link đã tạo liên quan',
            'note' => 'Ghi chú',
        ];

        foreach ($preview as $key => $value) {
            if (in_array((string) $key, $handledKeys, true)) {
                continue;
            }
            $label = $flatLabels[$key] ?? str_replace('_', ' ', ucfirst((string) $key));
            if (is_bool($value)) {
                $formatted = $value ? 'Có' : 'Không';
            } elseif (is_int($value) && str_contains((string) $key, 'balance')) {
                $formatted = self::formatVnd($value);
            } elseif (is_scalar($value) || $value === null) {
                $formatted = $value === null || $value === '' ? '—' : (string) $value;
            } else {
                continue;
            }
            $lines[] = "{$label}: {$formatted}";
        }

        return trim(implode("\n", $lines));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private static function formatAccountSnapshot(string $heading, array $snapshot): string
    {
        $code = (string) ($snapshot['member_code'] ?? '—');
        $available = self::formatVnd((int) ($snapshot['available'] ?? 0));
        $pending = self::formatVnd((int) ($snapshot['pending'] ?? 0));
        $orders = (int) ($snapshot['orders'] ?? 0);
        $links = (int) ($snapshot['links'] ?? 0);
        $withdrawals = (int) ($snapshot['withdrawals'] ?? 0);

        return implode("\n", [
            "{$heading} ({$code}):",
            "  • Số dư khả dụng: {$available} · Chờ duyệt: {$pending}",
            "  • Dữ liệu: {$orders} đơn hàng · {$links} link đã tạo · {$withdrawals} lệnh rút",
        ]);
    }

    private static function formatVnd(int $amount): string
    {
        return number_format($amount, 0, ',', '.').' đ';
    }

    public static function getPages(): array
    {
        return ['index' => ManageAccountMergeRequests::route('/')];
    }
}
