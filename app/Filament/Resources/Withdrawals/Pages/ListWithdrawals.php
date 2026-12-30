<?php

namespace App\Filament\Resources\Withdrawals\Pages;

use App\Filament\Resources\Pages\AdminListRecords;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\Withdrawal;
use App\Services\AdminNavigationBadgeService;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListWithdrawals extends AdminListRecords
{
    protected static string $resource = WithdrawalResource::class;

    public function getDefaultActiveTab(): string|int|null
    {
        $statusFilter = request()->query('filters');
        if (is_array($statusFilter)) {
            $value = $statusFilter['status']['value'] ?? null;
            if (is_string($value) && $value !== '' && $value !== Withdrawal::STATUS_PENDING) {
                return 'all';
            }
        }

        return 'pending';
    }

    public function updatedTableFilters(): void
    {
        $statusFilter = $this->tableFilters['status']['value'] ?? null;

        if (
            is_string($statusFilter)
            && $statusFilter !== ''
            && $this->activeTab !== null
            && $this->activeTab !== 'all'
            && $this->activeTab !== $statusFilter
        ) {
            $this->activeTab = 'all';
        }

        parent::updatedTableFilters();
    }

    public function updatedActiveTab(): void
    {
        if ($this->activeTab !== 'all' && is_array($this->tableFilters ?? null)) {
            unset($this->tableFilters['status']);
        }
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = AdminNavigationBadgeService::withdrawalTabCounts();

        return [
            'pending' => Tab::make('Chờ duyệt')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', Withdrawal::STATUS_PENDING))
                ->badge($counts['pending'].' lệnh')
                ->badgeColor('warning'),
            'paid' => Tab::make('Đã chuyển khoản')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', Withdrawal::STATUS_PAID))
                ->badge($counts['paid'].' lệnh')
                ->badgeColor('success'),
            'rejected' => Tab::make('Đã từ chối')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', Withdrawal::STATUS_REJECTED))
                ->badge($counts['rejected'].' lệnh')
                ->badgeColor('danger'),
            'all' => Tab::make('Tất cả')
                ->badge($counts['all'].' lệnh')
                ->badgeColor('gray'),
        ];
    }
}
