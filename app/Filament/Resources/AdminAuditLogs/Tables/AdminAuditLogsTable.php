<?php

namespace App\Filament\Resources\AdminAuditLogs\Tables;

use App\Filament\Support\AdminTable;
use App\Models\AdminAuditLog;
use App\Models\User;
use Carbon\Carbon;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AdminAuditLogsTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->deferFilters(true)
            ->searchPlaceholder('Tìm hành động, lý do, IP, quản trị viên...')
            ->columns([
                TextColumn::make('admin.name')
                    ->label('Ai thực hiện')
                    ->wrap()
                    ->formatStateUsing(static fn (?string $state, AdminAuditLog $record): string => $record->admin_id === null
                        ? 'Hệ thống'
                        : AdminTable::memberLabel($record->admin, $record->admin_id))
                    ->description(fn (AdminAuditLog $record): string => $record->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s') ?? '—')
                    ->searchable(),

                TextColumn::make('action')
                    ->label('Đã làm gì')
                    ->wrap()
                    ->badge()
                    ->color(static fn (string $state): string => self::actionColor($state))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('subject_type')
                    ->label('Trên đối tượng')
                    ->wrap()
                    ->formatStateUsing(static fn (?string $state, AdminAuditLog $record): string => self::formatSubject($state, $record->subject_id))
                    ->placeholder('—'),

                TextColumn::make('reason')
                    ->label('Lý do')
                    ->wrap()
                    ->limit(38)
                    ->tooltip(static fn (AdminAuditLog $record): ?string => $record->reason)
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('diff_preview')
                    ->label('Thay đổi')
                    ->wrap()
                    ->state(static fn (AdminAuditLog $record): string => self::summarizeDiff($record))
                    ->limit(48)
                    ->tooltip(static fn (AdminAuditLog $record): ?string => self::summarizeDiff($record, full: true))
                    ->placeholder('—'),

                TextColumn::make('id')
                    ->label('#')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Thời gian')
                    ->dateTime('d/m/Y H:i:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('ip_address')
                    ->label('IP')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('action')
                    ->label('Hành động')
                    ->options(static fn (): array => AdminAuditLog::query()
                        ->distinct()
                        ->orderBy('action')
                        ->pluck('action', 'action')
                        ->all())
                    ->searchable(),

                SelectFilter::make('admin_id')
                    ->label('Quản trị viên')
                    ->options(static fn (): array => User::query()
                        ->where('is_admin', true)
                        ->orderBy('name')
                        ->get(['id', 'name'])
                        ->mapWithKeys(static fn (User $admin): array => [$admin->id => AdminTable::memberLabel($admin)])
                        ->all())
                    ->searchable(),

                Filter::make('created_at')
                    ->label('Khoảng ngày ghi nhận')
                    ->schema([
                        DatePicker::make('from')->label('Từ ngày'),
                        DatePicker::make('until')->label('Đến ngày'),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                filled($data['from'] ?? null),
                                static fn (Builder $q): Builder => $q->whereDate('created_at', '>=', (string) $data['from']),
                            )
                            ->when(
                                filled($data['until'] ?? null),
                                static fn (Builder $q): Builder => $q->whereDate('created_at', '<=', (string) $data['until']),
                            );
                    })
                    ->indicateUsing(static function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators[] = Indicator::make('Từ '.Carbon::parse((string) $data['from'])->format('d/m/Y'))
                                ->removeField('from');
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators[] = Indicator::make('Đến '.Carbon::parse((string) $data['until'])->format('d/m/Y'))
                                ->removeField('until');
                        }

                        return $indicators;
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có nhật ký kiểm toán nào',
            description: 'Mọi thay đổi cài đặt, duyệt rút tiền, xử lý VIP, đóng băng chống gian lận và thao tác nhạy cảm của Admin đều được lưu bất biến tại đây.',
            icon: Heroicon::OutlinedClipboardDocumentList,
        );
    }

    public static function actionColor(string $action): string
    {
        $lower = strtolower($action);

        if (str_contains($lower, 'reject') || str_contains($lower, 'revers') || str_contains($lower, 'freeze') || str_contains($lower, 'frozen') || str_contains($lower, 'delete') || str_contains($lower, 'fraud')) {
            return 'danger';
        }

        if (str_contains($lower, 'reset') || str_contains($lower, 'flag') || str_contains($lower, 'override')) {
            return 'warning';
        }

        if (str_contains($lower, 'approve') || str_contains($lower, 'unfreez') || str_contains($lower, 'grant') || str_contains($lower, 'create') || str_contains($lower, 'release')) {
            return 'success';
        }

        if (str_starts_with($lower, 'settings.')) {
            return 'info';
        }

        return 'gray';
    }

    public static function formatSubject(?string $subjectType, mixed $subjectId): string
    {
        if (blank($subjectType) && blank($subjectId)) {
            return '—';
        }

        $label = match ($subjectType !== null ? class_basename((string) $subjectType) : '') {
            'CashbackOrder' => 'Đơn hoàn tiền',
            'Withdrawal' => 'Lệnh rút tiền',
            'User' => 'Thành viên',
            'PrivacyRequest' => 'Yêu cầu & khiếu nại',
            'VipSubscription' => 'Đơn VIP',
            'Referral' => 'Lượt giới thiệu',
            'ReferralCommission' => 'Hoa hồng giới thiệu',
            'WalletTransaction' => 'Giao dịch ví',
            'ImportBatch' => 'Đợt import',
            'AppSetting' => 'Cài đặt hệ thống',
            default => filled($subjectType) ? class_basename((string) $subjectType) : 'Bản ghi',
        };

        return filled($subjectId) ? "{$label} #{$subjectId}" : $label;
    }

    private static function summarizeDiff(AdminAuditLog $record, bool $full = false): string
    {
        $old = is_array($record->old_values_json) ? $record->old_values_json : [];
        $new = is_array($record->new_values_json) ? $record->new_values_json : [];
        $keys = array_values(array_unique([...array_keys($old), ...array_keys($new)]));

        if ($keys === []) {
            return '—';
        }

        $displayKeys = array_values(array_filter($keys, static fn (int|string $k): bool => $k !== 'section'));
        if ($displayKeys === []) {
            return isset($new['section']) ? 'Mục '.$new['section'] : '—';
        }

        $limit = $full ? 6 : 2;
        $shown = array_slice($displayKeys, 0, $limit);
        $parts = [];
        foreach ($shown as $key) {
            $before = self::shortValue($old[$key] ?? null, $full);
            $after = self::shortValue($new[$key] ?? null, $full);
            $parts[] = array_key_exists($key, $old) && array_key_exists($key, $new)
                ? "{$key}: {$before} → {$after}"
                : (array_key_exists($key, $new) ? "{$key}: {$after}" : "{$key}: {$before}");
        }

        $extra = count($displayKeys) - count($shown);
        $summary = implode('; ', $parts);

        return $extra > 0 ? "{$summary} (+{$extra} trường)" : $summary;
    }

    private static function shortValue(mixed $value, bool $full): string
    {
        if ($value === null) {
            return '—';
        }
        if (is_bool($value)) {
            return $value ? 'bật' : 'tắt';
        }
        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            $value = $encoded;
        }
        $text = trim((string) $value);
        $max = $full ? 80 : 28;

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max).'…' : ($text === '' ? '—' : $text);
    }
}
