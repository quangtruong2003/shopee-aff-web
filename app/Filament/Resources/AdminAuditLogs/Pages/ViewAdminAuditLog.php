<?php

namespace App\Filament\Resources\AdminAuditLogs\Pages;

use App\Filament\Resources\AdminAuditLogs\AdminAuditLogResource;
use App\Filament\Resources\AdminAuditLogs\Tables\AdminAuditLogsTable;
use App\Filament\Resources\Pages\AdminViewRecord;

class ViewAdminAuditLog extends AdminViewRecord
{
    protected static string $resource = AdminAuditLogResource::class;

    protected function adminRecordSubheading(): ?string
    {
        $record = $this->getRecord();
        $time = $record->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i');

        $label = AdminAuditLogsTable::actionLabel((string) $record->action);

        return trim($label.($time ? ' · '.$time : ''));
    }
}
