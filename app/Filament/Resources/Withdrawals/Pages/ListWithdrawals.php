<?php

namespace App\Filament\Resources\Withdrawals\Pages;

use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\Withdrawal;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListWithdrawals extends ListRecords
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

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = Withdrawal::query()
            ->selectRaw(
                'COUNT(*) AS total_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS pending_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS paid_count, '
                .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS rejected_count',
                [Withdrawal::STATUS_PENDING, Withdrawal::STATUS_PAID, Withdrawal::STATUS_REJECTED],
            )
            ->first();

        $pending = (int) ($counts->pending_count ?? 0);
        $paid = (int) ($counts->paid_count ?? 0);
        $rejected = (int) ($counts->rejected_count ?? 0);
        $total = (int) ($counts->total_count ?? 0);

        return [
            'pending' => Tab::make('Chờ duyệt')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', Withdrawal::STATUS_PENDING))
                ->badge($pending > 0 ? (string) $pending : null)
                ->badgeColor('warning'),
            'paid' => Tab::make('Đã chuyển khoản')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', Withdrawal::STATUS_PAID))
                ->badge($paid > 0 ? (string) $paid : null)
                ->badgeColor('success'),
            'rejected' => Tab::make('Đã từ chối')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', Withdrawal::STATUS_REJECTED))
                ->badge($rejected > 0 ? (string) $rejected : null)
                ->badgeColor('danger'),
            'all' => Tab::make('Tất cả')
                ->badge($total > 0 ? (string) $total : null)
                ->badgeColor('gray'),
        ];
    }
}
