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
                TextColumn::make('id')
                    ->label('#')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Thời gian')
                    ->dateTime('d/m/Y H:i:s')
                    ->sortable(),

                TextColumn::make('admin.name')
                    ->label('Quản trị viên')
                    ->formatStateUsing(static fn (?string $state, AdminAuditLog $record): string => AdminTable::memberLabel($record->admin, $record->admin_id))
                    ->placeholder('Hệ thống')
                    ->searchable(),

                TextColumn::make('action')
                    ->label('Hành động')
                    ->badge()
                    ->color(static fn (string $state): string => self::actionColor($state))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('subject_type')
                    ->label('Đối tượng')
                    ->formatStateUsing(static fn (?string $state, AdminAuditLog $record): string => self::formatSubject($state, $record->subject_id))
                    ->placeholder('—'),

                TextColumn::make('diff_preview')
                    ->label('Thay đổi (Old / New)')
                    ->state(static fn (AdminAuditLog $record): string => self::summarizeDiff($record))
                    ->limit(52)
                    ->tooltip(static fn (AdminAuditLog $record): ?string => self::summarizeDiff($record))
                    ->placeholder('—'),

                TextColumn::make('reason')
                    ->label('Lý do')
                    ->limit(45)
                    ->tooltip(static fn (AdminAuditLog $record): ?string => $record->reason)
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('ip_address')
                    ->label('IP')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),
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

        $short = filled($subjectType) ? class_basename((string) $subjectType) : 'Bản ghi';

        return filled($subjectId) ? "{$short} #{$subjectId}" : $short;
    }

    private static function summarizeDiff(AdminAuditLog $record): string
    {
        $old = is_array($record->old_values_json) ? $record->old_values_json : [];
        $new = is_array($record->new_values_json) ? $record->new_values_json : [];
        $keys = array_values(array_unique([...array_keys($old), ...array_keys($new)]));

        if ($keys === []) {
            return '—';
        }

        $displayKeys = array_values(array_filter($keys, static fn (int|string $k): bool => $k !== 'section'));
        if ($displayKeys === [] && isset($new['section'])) {
            return 'section: '.(string) $new['section'];
        }

        $shown = array_slice($displayKeys, 0, 4);
        $extra = count($displayKeys) - count($shown);
        $summary = implode(', ', array_map('strval', $shown));

        return $extra > 0 ? "{$summary} (+{$extra} trường)" : $summary;
    }
}
