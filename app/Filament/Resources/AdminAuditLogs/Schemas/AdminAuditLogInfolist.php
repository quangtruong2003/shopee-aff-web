<?php

namespace App\Filament\Resources\AdminAuditLogs\Schemas;

use App\Filament\Resources\AdminAuditLogs\Tables\AdminAuditLogsTable;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminTable;
use App\Models\AdminAuditLog;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;

class AdminAuditLogInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Bản ghi kiểm toán quản trị bất biến')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->schema([
                        TextEntry::make('id')
                            ->label('Mã nhật ký')
                            ->formatStateUsing(static fn (int $state): string => "#{$state}"),

                        TextEntry::make('created_at')
                            ->label('Thời gian ghi nhận')
                            ->dateTime('d/m/Y H:i:s'),

                        TextEntry::make('admin.name')
                            ->label('Quản trị viên thực hiện')
                            ->formatStateUsing(static fn (?string $state, AdminAuditLog $record): string => $record->admin_id === null
                                ? 'Hệ thống'
                                : AdminTable::memberLabel($record->admin, $record->admin_id))
                            ->url(static fn (AdminAuditLog $record): ?string => self::resolveAdminUrl($record))
                            ->color(static fn (AdminAuditLog $record): ?string => self::resolveAdminUrl($record) !== null ? 'primary' : null)
                            ->icon(static fn (AdminAuditLog $record): ?Heroicon => self::resolveAdminUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                            ->placeholder('Hệ thống'),

                        TextEntry::make('action')
                            ->label('Hành động')
                            ->badge()
                            ->color(static fn (string $state): string => AdminAuditLogsTable::actionColor($state)),

                        TextEntry::make('subject_type')
                            ->label('Đối tượng tác động')
                            ->formatStateUsing(static fn (?string $state, AdminAuditLog $record): string => AdminAuditLogsTable::formatSubject($state, $record->subject_id)),

                        TextEntry::make('ip_address')
                            ->label('Địa chỉ IP')
                            ->fontFamily(FontFamily::Mono)
                            ->placeholder('—'),

                        TextEntry::make('reason')
                            ->label('Lý do / Ghi chú')
                            ->placeholder('—')
                            ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 3]),

                        TextEntry::make('user_agent')
                            ->label('User-Agent')
                            ->fontFamily(FontFamily::Mono)
                            ->placeholder('—')
                            ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 3]),
                    ]),

                Section::make('So sánh dữ liệu trước & sau thay đổi (JSON)')
                    ->description('Mọi giá trị bí mật như mật khẩu, khóa API, token hay số tài khoản nhạy cảm đều đã được che ẩn tự động trước khi lưu.')
                    ->columns(['default' => 1, 'lg' => 2])
                    ->schema([
                        TextEntry::make('old_values_json')
                            ->label('Giá trị trước thay đổi (Old JSON)')
                            ->state(static fn (AdminAuditLog $record): string => self::formatJsonPayload($record->old_values_json))
                            ->fontFamily(FontFamily::Mono)
                            ->extraAttributes(['style' => 'white-space: pre-wrap; overflow-wrap: anywhere; font-size: 0.8125rem; line-height: 1.5;']),

                        TextEntry::make('new_values_json')
                            ->label('Giá trị sau thay đổi (New JSON)')
                            ->state(static fn (AdminAuditLog $record): string => self::formatJsonPayload($record->new_values_json))
                            ->fontFamily(FontFamily::Mono)
                            ->extraAttributes(['style' => 'white-space: pre-wrap; overflow-wrap: anywhere; font-size: 0.8125rem; line-height: 1.5;']),
                    ]),
            ]);
    }

    private static function resolveAdminUrl(AdminAuditLog $record): ?string
    {
        if ($record->admin_id === null || $record->admin === null || ! UserResource::canEdit($record->admin)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $record->admin_id]);
    }

    private static function formatJsonPayload(mixed $payload): string
    {
        if (! is_array($payload) || $payload === []) {
            return '— (Không có dữ liệu)';
        }

        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : '—';
    }
}
