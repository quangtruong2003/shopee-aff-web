<?php

namespace App\Filament\Resources\VipSubscriptions\Pages;

use App\Filament\Resources\Pages\AdminListRecords;
use App\Filament\Resources\VipSubscriptions\VipSubscriptionResource;
use App\Models\VipSubscription;
use App\Services\AdminNavigationBadgeService;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListVipSubscriptions extends AdminListRecords
{
    protected static string $resource = VipSubscriptionResource::class;

    public function getDefaultActiveTab(): string|int|null
    {
        return 'all';
    }

    public function mount(): void
    {
        parent::mount();

        if (filled($this->activeTab) && ! array_key_exists($this->activeTab, $this->getCachedTabs())) {
            $this->activeTab = $this->getDefaultActiveTab();
        }
    }

    public function updatedActiveTab(): void
    {
        $this->resetPage();

        if (filled($this->activeTab) && ! array_key_exists($this->activeTab, $this->getCachedTabs())) {
            $this->activeTab = $this->getDefaultActiveTab();
        }
    }

    public function updatedTableFilters(): void
    {
        $statusFilter = is_array($this->tableFilters) ? ($this->tableFilters['status']['value'] ?? null) : null;
        $methodFilter = is_array($this->tableFilters) ? ($this->tableFilters['payment_method']['value'] ?? null) : null;

        if ((filled($statusFilter) || filled($methodFilter)) && $this->activeTab !== null && $this->activeTab !== 'all') {
            $this->activeTab = 'all';
        }

        parent::updatedTableFilters();
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = AdminNavigationBadgeService::vipTabCounts();

        return [
            'all' => Tab::make('Tất cả')
                ->badge($counts['all'] > 0 ? (string) $counts['all'] : null)
                ->badgeColor('gray'),
            'pending_vietqr' => Tab::make('Chờ thanh toán VietQR')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->where('payment_method', VipSubscription::METHOD_VIETQR)
                    ->where('status', VipSubscription::STATUS_PENDING_PAYMENT))
                ->badge($counts['pending_vietqr'] > 0 ? (string) $counts['pending_vietqr'] : null)
                ->badgeColor('warning'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            VipSubscriptionResource::makeGrantTrialDaysAction(),
        ];
    }
}
