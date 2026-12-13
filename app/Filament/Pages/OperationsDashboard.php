<?php

namespace App\Filament\Pages;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\ImportBatch;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\TransactionalEmail;
use Filament\Pages\Dashboard;
use Livewire\Attributes\Url;

class OperationsDashboard extends Dashboard
{
    protected static ?string $slug = 'dashboard';

    protected static ?string $title = 'Tổng quan vận hành';

    protected string $view = 'filament.pages.operations-dashboard';

    #[Url(except: '30')]
    public string $days = '30';

    protected function getViewData(): array
    {
        $days = in_array($this->days, ['7', '30', '90'], true) ? (int) $this->days : 30;
        $today = now()->startOfDay();
        $start = $today->copy()->subDays($days - 1);
        $end = $today->copy()->addDay();

        $daily = WalletTransaction::query()
            ->where('type', WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE)
            ->where('balance_bucket', WalletTransaction::BUCKET_AVAILABLE)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw('DATE(created_at) as day, SUM(amount_vnd) as total')
            ->groupByRaw('DATE(created_at)')
            ->pluck('total', 'day');
        $series = [];
        for ($day = $start->copy(); $day->lt($end); $day->addDay()) {
            $series[] = ['date' => $day->format('d/m'), 'amount' => (int) ($daily[$day->toDateString()] ?? 0)];
        }

        $finance = CashbackOrder::query()
            ->where('payout_status', '!=', CashbackOrder::PAYOUT_CANCELLED)
            ->whereRaw('COALESCE(ordered_at, created_at) >= ?', [$start])
            ->whereRaw('COALESCE(ordered_at, created_at) < ?', [$end])
            ->selectRaw('COALESCE(SUM(net_commission_vnd), 0) AS commission, COALESCE(SUM(cashback_amount_vnd), 0) AS cashback')
            ->first();
        $settings = AppSetting::current();
        $mail = app(TransactionalEmail::class);
        $pendingUrl = WithdrawalResource::getUrl('index', ['filters' => ['status' => ['value' => Withdrawal::STATUS_PENDING]]]);
        $withdrawals = Withdrawal::query()
            ->where('status', Withdrawal::STATUS_PENDING)
            ->oldest()
            ->limit(6)
            ->get(['id', 'transfer_code', 'amount_vnd', 'net_amount_vnd', 'created_at']);

        return [
            'range' => (string) $days,
            'series' => $series,
            'maxAmount' => max(1, max(array_column($series, 'amount'))),
            'credited' => array_sum(array_column($series, 'amount')),
            'margin' => (int) $finance->commission - (int) $finance->cashback,
            'pendingUrl' => $pendingUrl,
            'withdrawals' => $withdrawals,
            'withdrawalUrls' => $withdrawals->mapWithKeys(fn (Withdrawal $withdrawal): array => [
                $withdrawal->id => WithdrawalResource::getUrl('view', ['record' => $withdrawal]),
            ]),
            'clawbacks' => CashbackOrder::query()->where('has_clawback', true)->count(),
            'clawbackUrl' => CashbackOrderResource::getUrl('index', ['filters' => ['has_clawback' => ['value' => '1']]]),
            'linkCount' => ConvertedLink::query()->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(),
            'linksUrl' => ConvertedLinkResource::getUrl('index'),
            'importUrl' => ImportShopeeReport::getUrl(),
            'lastImport' => ImportBatch::query()->latest('id')->value('created_at'),
            'lastMail' => $mail->lastResendOutcome(),
            'mailReady' => $mail->available(),
            'telegramReady' => $settings->effectiveTelegramBotToken() !== '',
            'emailUrl' => ManageSettings::getUrl(['section' => 'email']),
            'telegramUrl' => ManageSettings::getUrl(['section' => 'telegram']),
        ];
    }
}
