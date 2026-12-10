<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\Withdrawal;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class DashboardStatsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = -10;

    protected static ?bool $isLazyLoaded = false;

    protected ?string $heading = 'Tổng quan vận hành';

    protected ?string $pollingInterval = '60s';

    protected function getStats(): array
    {
        $startOfDay = now()->startOfDay();
        $sevenDaysAgo = now()->subDays(7);
        $startOfMonth = now()->startOfMonth();

        // 1. Link conversions: today / 7 days (Web vs Telegram)
        $todayLinks = ConvertedLink::query()
            ->where('created_at', '>=', $startOfDay)
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN source = ? THEN 1 ELSE 0 END) as tg_count', [ConvertedLink::SOURCE_TELEGRAM])
            ->first();

        $weekLinks = ConvertedLink::query()
            ->where('created_at', '>=', $sevenDaysAgo)
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN source = ? THEN 1 ELSE 0 END) as tg_count', [ConvertedLink::SOURCE_TELEGRAM])
            ->first();

        $todayTotal = (int) ($todayLinks->total ?? 0);
        $todayTg = (int) ($todayLinks->tg_count ?? 0);
        $todayWeb = max(0, $todayTotal - $todayTg);

        $weekTotal = (int) ($weekLinks->total ?? 0);
        $weekTg = (int) ($weekLinks->tg_count ?? 0);
        $weekWeb = max(0, $weekTotal - $weekTg);

        // 2. Monthly Shopee Net Commission, User Cashback, and Net Profit
        $monthlyFinance = CashbackOrder::query()
            ->where('payout_status', '!=', CashbackOrder::PAYOUT_CANCELLED)
            ->where(function ($query) use ($startOfMonth): void {
                $query->where('ordered_at', '>=', $startOfMonth)
                    ->orWhere(function ($q) use ($startOfMonth): void {
                        $q->whereNull('ordered_at')
                            ->where('created_at', '>=', $startOfMonth);
                    });
            })
            ->selectRaw('COALESCE(SUM(net_commission_vnd), 0) as shopee_net, COALESCE(SUM(cashback_amount_vnd), 0) as user_cashback')
            ->first();

        $shopeeNet = (int) ($monthlyFinance->shopee_net ?? 0);
        $userCashback = (int) ($monthlyFinance->user_cashback ?? 0);
        $netProfit = $shopeeNet - $userCashback;

        // 3. Pending withdrawals
        $pendingWithdrawals = Withdrawal::query()
            ->where('status', Withdrawal::STATUS_PENDING)
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(amount_vnd), 0) as total_amount')
            ->first();

        $pendingCount = (int) ($pendingWithdrawals->total_count ?? 0);
        $pendingAmount = (int) ($pendingWithdrawals->total_amount ?? 0);

        $withdrawalUrl = $pendingCount > 0
            ? WithdrawalResource::getUrl('index', ['filters' => ['status' => ['value' => Withdrawal::STATUS_PENDING]]])
            : WithdrawalResource::getUrl('index');

        // 4. Clawback alert
        $clawbackCount = CashbackOrder::query()
            ->where('has_clawback', true)
            ->count();

        $clawbackUrl = CashbackOrderResource::getUrl('index', [
            'filters' => ['has_clawback' => ['value' => '1']],
        ]);

        return [
            Stat::make(
                'Đổi link (Hôm nay / 7 ngày)',
                number_format($todayTotal, 0, ',', '.').' / '.number_format($weekTotal, 0, ',', '.')
            )
                ->description("7 ngày: Web {$weekWeb} · Telegram {$weekTg} | Hôm nay: Web {$todayWeb} · TG {$todayTg}")
                ->descriptionIcon(Heroicon::OutlinedLink)
                ->color('primary')
                ->url(ConvertedLinkResource::getUrl('index')),

            Stat::make(
                'Lãi ròng tháng này',
                number_format($netProfit, 0, ',', '.').'đ'
            )
                ->description(
                    'HH Shopee: '.number_format($shopeeNet, 0, ',', '.').'đ · Hoàn khách: '.number_format($userCashback, 0, ',', '.').'đ'
                )
                ->descriptionIcon(Heroicon::OutlinedCurrencyDollar)
                ->color($netProfit >= 0 ? 'success' : 'danger')
                ->url(CashbackOrderResource::getUrl('index')),

            Stat::make(
                'Lệnh rút chờ duyệt',
                number_format($pendingCount, 0, ',', '.').' lệnh'
            )
                ->description(
                    $pendingCount > 0
                        ? 'Tổng '.number_format($pendingAmount, 0, ',', '.').'đ · Bấm để duyệt ngay'
                        : 'Không có lệnh rút chờ xử lý'
                )
                ->descriptionIcon(Heroicon::OutlinedBanknotes)
                ->color($pendingCount > 0 ? 'warning' : 'success')
                ->url($withdrawalUrl),

            Stat::make(
                'Cảnh báo Clawback',
                number_format($clawbackCount, 0, ',', '.').' đơn'
            )
                ->description(
                    $clawbackCount > 0
                        ? 'Có đơn bị truy thu sau khi mở khóa, cần kiểm tra'
                        : 'An toàn: chưa có đơn truy thu'
                )
                ->descriptionIcon($clawbackCount > 0 ? Heroicon::OutlinedExclamationTriangle : Heroicon::OutlinedCheckCircle)
                ->color($clawbackCount > 0 ? 'danger' : 'success')
                ->url($clawbackUrl),
        ];
    }
}
