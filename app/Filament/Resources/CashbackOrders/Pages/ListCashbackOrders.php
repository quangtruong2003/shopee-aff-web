<?php

namespace App\Filament\Resources\CashbackOrders\Pages;

use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\CashbackOrders\Tables\CashbackOrdersTable;
use App\Filament\Resources\Pages\AdminListRecords;
use App\Models\CashbackOrder;
use App\Services\AdminNavigationBadgeService;
use Filament\Actions\Action;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListCashbackOrders extends AdminListRecords
{
    protected static string $resource = CashbackOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importReport')
                ->label('Import báo cáo Shopee')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('primary')
                ->url(ImportShopeeReport::getUrl())
                ->extraAttributes(ImportShopeeReport::loadingRegion()->navigationAttributes(), merge: true),
        ];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = AdminNavigationBadgeService::cashbackOrderTabCounts();

        return [
            'all' => Tab::make('Tất cả')
                ->badge($counts['all'] > 0 ? (string) $counts['all'] : null),
            'ready' => Tab::make('Chờ xác nhận')
                ->extraAttributes([
                    'aria-label' => 'Chờ xác nhận hoa hồng'.($counts['ready'] > 0 ? ' ('.$counts['ready'].')' : ''),
                    'title' => 'Chờ xác nhận hoa hồng',
                ], merge: true)
                ->modifyQueryUsing(fn (Builder $query): Builder => CashbackOrdersTable::applyGroupPayoutFilter($query, CashbackOrder::PAYOUT_READY))
                ->badge($counts['ready'] > 0 ? (string) $counts['ready'] : null)
                ->badgeColor('info'),
            'review' => Tab::make('Cần đối soát')
                ->modifyQueryUsing(fn (Builder $query): Builder => CashbackOrdersTable::applyGroupReviewFilter($query))
                ->badge($counts['review'] > 0 ? (string) $counts['review'] : null)
                ->badgeColor('warning'),
            'clawback' => Tab::make('Có truy thu')
                ->modifyQueryUsing(fn (Builder $query): Builder => CashbackOrdersTable::applyGroupClawbackFilter($query))
                ->badge($counts['clawback'] > 0 ? (string) $counts['clawback'] : null)
                ->badgeColor('danger'),
        ];
    }
}
