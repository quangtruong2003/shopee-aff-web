<?php

namespace App\Filament\Resources\AdminAuditLogs\Schemas;

use App\Filament\Resources\AdminAuditLogs\Tables\AdminAuditLogsTable;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminTable;
use App\Models\AdminAuditLog;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;

class AdminAuditLogInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('So sánh thay đổi')
                    ->schema([
                        ViewEntry::make('stored_comparison')
                            ->hiddenLabel()
                            ->view('filament.partials.admin-audit-comparison')
                            ->viewData(static fn (AdminAuditLog $record): array => [
                                'before' => $record->old_values_json ?? [],
                                'after' => $record->new_values_json ?? [],
                            ]),
                    ]),

                Section::make('Thông tin bản ghi')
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
                            ->state(static fn (AdminAuditLog $record): string => $record->admin_id === null
                                ? 'Không ghi nhận'
                                : AdminTable::memberLabel($record->admin, $record->admin_id))
                            ->url(static fn (AdminAuditLog $record): ?string => self::resolveAdminUrl($record))
                            ->color(static fn (AdminAuditLog $record): ?string => self::resolveAdminUrl($record) !== null ? 'primary' : null)
                            ->icon(static fn (AdminAuditLog $record): ?Heroicon => self::resolveAdminUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),

                        TextEntry::make('action')
                            ->label('Mã hành động (gốc)')
                            ->fontFamily(FontFamily::Mono)
                            ->icon(Heroicon::OutlinedDocumentDuplicate)
                            ->iconPosition(IconPosition::After)
                            ->copyable()
                            ->wrap()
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

            ]);
    }

    private static function resolveAdminUrl(AdminAuditLog $record): ?string
    {
        if ($record->admin_id === null || $record->admin === null || ! UserResource::canEdit($record->admin)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $record->admin_id]);
    }
}
