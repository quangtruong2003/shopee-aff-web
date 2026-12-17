<?php

namespace App\Filament\Resources\Missions\Pages;

use App\Filament\Resources\Missions\MissionResource;
use App\Models\User;
use App\Services\AdminAuditLogService;
use Filament\Resources\Pages\CreateRecord;

class CreateMission extends CreateRecord
{
    protected static string $resource = MissionResource::class;

    protected function afterCreate(): void
    {
        /** @var User|null $admin */
        $admin = auth()->user();

        app(AdminAuditLogService::class)->record(
            action: 'mission.created',
            admin: $admin instanceof User ? $admin : null,
            subject: $this->record,
            oldValues: null,
            newValues: $this->record->only(MissionResource::AUDITED_ATTRIBUTES),
            reason: "Tạo nhiệm vụ {$this->record->title} ({$this->record->key})",
        );
    }
}
