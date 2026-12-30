<?php

namespace App\Filament\Support;

use App\Models\CashbackOrder;
use App\Models\PrivacyRequest;
use App\Models\Withdrawal;
use App\Services\AdminNavigationBadgeService;
use Filament\Navigation\NavigationGroup;
use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\DB;

final class AdminNavigationGroup extends NavigationGroup
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->collapsed();
    }

    public function items(array|Arrayable $items): static
    {
        $hasQueue = false;

        foreach ($items as $item) {
            $resource = $item->getKey();
            if (! is_subclass_of($resource, Resource::class)) {
                continue;
            }

            $pending = $item->getBadge();
            $total = number_format(self::resourceTotals()[class_basename($resource)], 0, ',', '.');
            $hasQueue = $hasQueue || $pending !== null;

            $item->badge($total, $pending === null ? 'gray' : $item->getBadgeColor($pending))
                ->badgeTooltip($pending === null ? "Tổng cộng $total" : "$pending cần xử lý trong tổng số $total");
        }

        $this->extraSidebarAttributes([
            'data-has-queue' => $hasQueue ? 'true' : 'false',
            'style' => '--sidebar-item-count: '.count($items),
        ]);

        return parent::items($items);
    }

    /**
     * @return array<string, int>
     */
    private static function resourceTotals(): array
    {
        return once(static function (): array {
            $totals = [];
            $query = DB::query();

            foreach (filament()->getResources() as $resource) {
                $key = class_basename($resource);
                $total = match ($resource::getModel()) {
                    CashbackOrder::class => AdminNavigationBadgeService::cashbackOrderTabCounts()['all'],
                    Withdrawal::class => AdminNavigationBadgeService::withdrawalTabCounts()['all'],
                    PrivacyRequest::class => AdminNavigationBadgeService::privacyRequestTabCounts()['all'],
                    default => null,
                };

                if ($total !== null) {
                    $totals[$key] = $total;
                } else {
                    $query->selectSub($resource::getEloquentQuery()->select(DB::raw('COUNT(*)')), $key);
                }
            }

            return $totals + (array) $query->first();
        });
    }
}
