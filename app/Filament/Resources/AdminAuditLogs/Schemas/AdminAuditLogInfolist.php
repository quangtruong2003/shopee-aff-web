<?php

namespace App\Filament\Resources\AdminAuditLogs\Schemas;

use App\Filament\Resources\AdminAuditLogs\Tables\AdminAuditLogsTable;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Filament\Support\AdminTable;
use App\Models\AdminAuditLog;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;

class AdminAuditLogInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return self::layout()->apply($schema);
    }

    public static function loadingRegion(): AdminLoadingRegion
    {
        return self::layout()->loadingRegion('detail');
    }

    private static function layout(): AdminResourceLayout
    {
        $fullSpan = Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 3]);

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'So sánh thay đổi',
                    description: null,
                    columns: Tracks::fixed(1),
                    children: [
                        Node::entry(
                            kind: 'panel',
                            label: null,
                            span: Tracks::fixed('full'),
                            make: static fn (?string $label): ViewEntry => ViewEntry::make('stored_comparison')
                                ->hiddenLabel()
                                ->view('filament.partials.admin-audit-comparison')
                                ->viewData(static fn (AdminAuditLog $record): array => [
                                    'before' => $record->old_values_json ?? [],
                                    'after' => $record->new_values_json ?? [],
                                ])
                                ->columnSpanFull(),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Thông tin bản ghi',
                    description: null,
                    columns: $fullSpan,
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Mã nhật ký',
                            make: static fn (string $label): TextEntry => TextEntry::make('id')
                                ->label($label)
                                ->formatStateUsing(static fn (int $state): string => "#{$state}"),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thời gian ghi nhận',
                            make: static fn (string $label): TextEntry => TextEntry::make('created_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Quản trị viên thực hiện',
                            make: static fn (string $label): TextEntry => TextEntry::make('admin.name')
                                ->label($label)
                                ->state(static fn (AdminAuditLog $record): string => $record->admin_id === null
                                    ? 'Không ghi nhận'
                                    : AdminTable::memberLabel($record->admin, $record->admin_id))
                                ->url(static fn (AdminAuditLog $record): ?string => self::resolveAdminUrl($record))
                                ->color(static fn (AdminAuditLog $record): ?string => self::resolveAdminUrl($record) !== null ? 'primary' : null)
                                ->icon(static fn (AdminAuditLog $record): ?Heroicon => self::resolveAdminUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),
                        ),
                        Node::entry(
                            kind: 'copy',
                            label: 'Mã hành động (gốc)',
                            make: static fn (string $label): TextEntry => TextEntry::make('action')
                                ->label($label)
                                ->fontFamily(FontFamily::Mono)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->wrap()
                                ->color(static fn (string $state): string => AdminAuditLogsTable::actionColor($state)),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Đối tượng tác động',
                            make: static fn (string $label): TextEntry => TextEntry::make('subject_type')
                                ->label($label)
                                ->formatStateUsing(static fn (?string $state, AdminAuditLog $record): string => AdminAuditLogsTable::formatSubject($state, $record->subject_id)),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Địa chỉ IP',
                            make: static fn (string $label): TextEntry => TextEntry::make('ip_address')
                                ->label($label)
                                ->fontFamily(FontFamily::Mono)
                                ->placeholder('—'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Lý do / Ghi chú',
                            span: $fullSpan,
                            make: static fn (string $label): TextEntry => TextEntry::make('reason')
                                ->label($label)
                                ->placeholder('—')
                                ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 3]),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'User-Agent',
                            span: $fullSpan,
                            make: static fn (string $label): TextEntry => TextEntry::make('user_agent')
                                ->label($label)
                                ->fontFamily(FontFamily::Mono)
                                ->placeholder('—')
                                ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 3]),
                        ),
                    ],
                ),
            ],
        );
    }

    private static function resolveAdminUrl(AdminAuditLog $record): ?string
    {
        if ($record->admin_id === null || $record->admin === null || ! UserResource::canEdit($record->admin)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $record->admin_id]);
    }
}
