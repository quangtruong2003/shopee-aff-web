<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\Withdrawal;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Contracts\View\View;

class DashboardStatsOverview extends StatsOverviewWidget
{
    protected static ?bool $isLazyLoaded = true;

    protected int|array|null $columns = ['default' => 2, 'lg' => 4];

    protected ?string $pollingInterval = '60s';

    #[Unexposed]
    public function placeholder(): View
    {
        return view('filament.widgets.dashboard-stats-placeholder', $this->getPlaceholderData());
    }

    protected function getStats(): array
    {
        $withdrawals = Withdrawal::query()->where('status', Withdrawal::STATUS_PENDING)
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(amount_vnd), 0) as amount')
            ->first();
        $cashback = CashbackOrder::query()->whereIn('payout_status', [CashbackOrder::PAYOUT_PENDING, CashbackOrder::PAYOUT_READY])
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(CASE WHEN cashback_amount_vnd > unlocked_amount_vnd THEN cashback_amount_vnd - unlocked_amount_vnd ELSE 0 END), 0) as amount')
            ->first();
        $available = User::query()->where('is_admin', false)->sum('available_balance');
        $pendingUrl = WithdrawalResource::getUrl('index', ['filters' => ['status' => ['value' => Withdrawal::STATUS_PENDING]]]);
        $money = static fn (mixed $amount): string => number_format((int) $amount, 0, ',', '.').' ₫';

        return [
            Stat::make('Lệnh rút chờ duyệt', (int) $withdrawals->total.' lệnh')
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->description('Mở danh sách chờ xử lý')
                ->color($withdrawals->total ? 'warning' : 'gray')
                ->url($pendingUrl)
                ->extraAttributes(['class' => 'admin-shimmer-fade-in']),
            Stat::make('Đang tạm giữ', $money($withdrawals->amount))
                ->icon(Heroicon::OutlinedLockClosed)
                ->description('Tiền đã giữ cho lệnh rút đang chờ')
                ->url($pendingUrl)
                ->extraAttributes(['class' => 'admin-shimmer-fade-in']),
            Stat::make('Tiền hoàn chờ đối soát', $money($cashback->amount))
                ->icon(Heroicon::OutlinedArrowsRightLeft)
                ->description((int) $cashback->total.' đơn chờ duyệt hoặc cộng ví')
                ->url(CashbackOrderResource::getUrl('index'))
                ->extraAttributes(['class' => 'admin-shimmer-fade-in']),
            Stat::make('Số dư khả dụng của khách', $money($available))
                ->icon(Heroicon::OutlinedWallet)
                ->description('Tổng số dư ví khả dụng hiện tại')
                ->url(UserResource::getUrl('index'))
                ->extraAttributes(['class' => 'admin-shimmer-fade-in']),
        ];
    }
}
