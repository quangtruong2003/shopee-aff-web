<?php

namespace App\Filament\Resources\AdminAuditLogs\Pages;

use App\Filament\Resources\AdminAuditLogs\AdminAuditLogResource;
use App\Filament\Resources\Pages\AdminListRecords;

class ListAdminAuditLogs extends AdminListRecords
{
    protected static string $resource = AdminAuditLogResource::class;
}
