<?php

namespace App\Filament\Resources\Missions\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Missions\MissionResource;
use App\Models\User;
use App\Services\AdminAuditLogService;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditMission extends EditRecord
{
    protected static string $resource = MissionResource::class;

    /**
     * @var array<string, mixed>
     */
    private array $previousValues = [];

    public function getTitle(): string
    {
        return 'Sửa nhiệm vụ: '.$this->getRecord()->title;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = AdminStepUp::confirmFormOperation($data);
        $this->previousValues = $this->record->only(MissionResource::AUDITED_ATTRIBUTES);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var User|null $admin */
        $admin = auth()->user();

        app(AdminAuditLogService::class)->record(
            action: 'mission.updated',
            admin: $admin instanceof User ? $admin : null,
            subject: $this->record,
            oldValues: $this->previousValues,
            newValues: $this->record->only(MissionResource::AUDITED_ATTRIBUTES),
            reason: "Cập nhật nhiệm vụ {$this->record->title} ({$this->record->key})",
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([MissionResource::makeDeleteAction()])
                ->label('Tùy chọn')
                ->icon(Heroicon::OutlinedEllipsisHorizontal)
                ->color('gray')
                ->button(),
        ];
    }
}
