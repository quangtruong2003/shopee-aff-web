<?php

namespace App\Filament\Resources\CashbackOrders\Pages;

use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Models\CashbackOrder;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListCashbackOrders extends ListRecords
{
    protected static string $resource = CashbackOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importReport')
                ->label('Import báo cáo Shopee')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('primary')
                ->url(ImportShopeeReport::getUrl()),
        ];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = CashbackOrder::query()
            ->selectRaw(
                'COUNT(*) AS total_count, '
                .'SUM(CASE WHEN payout_status = ? THEN 1 ELSE 0 END) AS ready_count, '
                .'SUM(CASE WHEN attribution_review = 1 AND user_id IS NULL THEN 1 ELSE 0 END) AS review_count, '
                .'SUM(CASE WHEN has_clawback = 1 THEN 1 ELSE 0 END) AS clawback_count',
                [CashbackOrder::PAYOUT_READY],
            )
            ->first();

        $total = (int) ($counts->total_count ?? 0);
        $ready = (int) ($counts->ready_count ?? 0);
        $review = (int) ($counts->review_count ?? 0);
        $clawback = (int) ($counts->clawback_count ?? 0);

        return [
            'all' => Tab::make('Tất cả')
                ->badge($total > 0 ? (string) $total : null),
            'ready' => Tab::make('Chờ chốt kỳ')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('payout_status', CashbackOrder::PAYOUT_READY))
                ->badge($ready > 0 ? (string) $ready : null)
                ->badgeColor('info'),
            'review' => Tab::make('Cần đối soát')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('attribution_review', true)->whereNull('user_id'))
                ->badge($review > 0 ? (string) $review : null)
                ->badgeColor('warning'),
            'clawback' => Tab::make('Có truy thu')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('has_clawback', true))
                ->badge($clawback > 0 ? (string) $clawback : null)
                ->badgeColor('danger'),
        ];
    }
}
