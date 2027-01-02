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

    /**
     * Unbound layout for the native tabs; badges are populated only on the
     * actual list page, not while describing an authorized link.
     *
     * @return array<string, array{label: string, status: ?string, color: string, width: 'short'|'medium'|'long'}>
     */
    public static function tabDefinitions(): array
    {
        return [
            'pending' => ['label' => 'Chờ duyệt', 'status' => Withdrawal::STATUS_PENDING, 'color' => 'warning', 'width' => 'medium'],
            'paid' => ['label' => 'Đã chuyển khoản', 'status' => Withdrawal::STATUS_PAID, 'color' => 'success', 'width' => 'long'],
            'rejected' => ['label' => 'Đã từ chối', 'status' => Withdrawal::STATUS_REJECTED, 'color' => 'danger', 'width' => 'long'],
            'all' => ['label' => 'Tất cả', 'status' => null, 'color' => 'gray', 'width' => 'short'],
        ];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = AdminNavigationBadgeService::withdrawalTabCounts();
        $tabs = [];

        foreach (self::tabDefinitions() as $key => $definition) {
            $tab = Tab::make($definition['label'])
                ->badge($counts[$key] > 0 ? (string) $counts[$key] : null)
                ->badgeColor($definition['color']);

            if (($status = $definition['status']) !== null) {
                $tab->modifyQueryUsing(static fn (Builder $query): Builder => $query->where('status', $status));
            }

            $tabs[$key] = $tab;
        }

        return $tabs;
    }
}
