<?php

namespace App\Filament\Resources\PrivacyRequests\Pages;

use App\Filament\Resources\Pages\AdminManageRecords;
use App\Filament\Resources\PrivacyRequests\PrivacyRequestResource;
use App\Services\AdminNavigationBadgeService;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ManagePrivacyRequests extends AdminManageRecords
{
    protected static string $resource = PrivacyRequestResource::class;

    public function getDefaultActiveTab(): string|int|null
    {
        return 'all';
    }

    public function updatedTableFilters(): void
    {
        parent::updatedTableFilters();

        $statusFilter = is_array($this->tableFilters) ? ($this->tableFilters['status']['value'] ?? null) : null;
        if (filled($statusFilter) && $this->activeTab !== 'all') {
            $this->activeTab = 'all';
        }
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = AdminNavigationBadgeService::privacyRequestTabCounts();

        return [
            'all' => Tab::make('Tất cả')
                ->badge($counts['all'] > 0 ? (string) $counts['all'] : null)
                ->badgeColor('gray'),
            'open' => Tab::make('Đang mở')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', ['received', 'reviewing']))
                ->badge($counts['open'] > 0 ? (string) $counts['open'] : null)
                ->badgeColor('warning'),
            'overdue' => Tab::make('Quá hạn')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereIn('status', ['received', 'reviewing'])
                    ->whereNotNull('response_due_at')
                    ->where('response_due_at', '<', now()))
                ->badge($counts['overdue'] > 0 ? (string) $counts['overdue'] : null)
                ->badgeColor('danger'),
            'closed' => Tab::make('Đã đóng')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', ['responded', 'closed']))
                ->badge($counts['closed'] > 0 ? (string) $counts['closed'] : null)
                ->badgeColor('success'),
        ];
    }
}
