<?php

namespace App\Filament\Resources\Referrals\Pages;

use App\Filament\Resources\Pages\AdminListRecords;
use App\Filament\Resources\Referrals\ReferralResource;
use App\Models\Referral;
use App\Services\AdminNavigationBadgeService;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListReferrals extends AdminListRecords
{
    protected static string $resource = ReferralResource::class;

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
        $fraudFilter = is_array($this->tableFilters) ? ($this->tableFilters['fraud_status']['value'] ?? null) : null;

        if ((filled($statusFilter) || filled($fraudFilter)) && $this->activeTab !== null && $this->activeTab !== 'all') {
            $this->activeTab = 'all';
        }

        parent::updatedTableFilters();
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = AdminNavigationBadgeService::referralTabCounts();

        return [
            'all' => Tab::make('Tất cả')
                ->badge($counts['all'] > 0 ? (string) $counts['all'] : null)
                ->badgeColor('gray'),
            'fraud_flagged' => Tab::make('Nghi ngờ gian lận')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('fraud_status', Referral::FRAUD_FLAGGED))
                ->badge($counts['fraud_flagged'] > 0 ? (string) $counts['fraud_flagged'] : null)
                ->badgeColor('warning'),
            'status_flagged' => Tab::make('Chờ kiểm duyệt')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', Referral::STATUS_FLAGGED))
                ->badge($counts['status_flagged'] > 0 ? (string) $counts['status_flagged'] : null)
                ->badgeColor('warning'),
            'flagged_any' => Tab::make('Đánh dấu (hoặc)')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where(static function (Builder $sub): void {
                    $sub->where('fraud_status', Referral::FRAUD_FLAGGED)
                        ->orWhere('status', Referral::STATUS_FLAGGED);
                }))
                ->badge($counts['flagged_any'] > 0 ? (string) $counts['flagged_any'] : null)
                ->badgeColor('danger'),
        ];
    }
}
