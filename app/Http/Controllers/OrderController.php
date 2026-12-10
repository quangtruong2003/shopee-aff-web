<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OrderController extends Controller
{
    private const ALLOWED_STATUSES = [
        'all',
        CashbackOrder::PAYOUT_PENDING,
        CashbackOrder::PAYOUT_READY,
        CashbackOrder::PAYOUT_UNLOCKED,
        CashbackOrder::PAYOUT_CANCELLED,
        CashbackOrder::PAYOUT_CLAWBACK,
    ];

    public function index(Request $request): View
    {
        $user = $request->user();
        $settings = AppSetting::current();

        $statusInput = $request->query('status');
        $status = is_string($statusInput) ? strtolower($statusInput) : 'all';
        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            $status = 'all';
        }

        $query = $user->cashbackOrders()
            ->orderByDesc('ordered_at')
            ->orderByDesc('id');

        if ($status !== 'all') {
            $query->where('payout_status', $status);
        }

        $orders = $query->paginate(10)->appends(['status' => $status]);

        if ($request->boolean('partial') || $request->ajax()) {
            return view('orders._list', [
                'orders' => $orders,
                'activeStatus' => $status,
                'trackingCode' => $user->trackingCode(),
                'supportUrl' => $settings->support_url,
            ]);
        }

        // Counts per status for filter badges
        $rawCounts = $user->cashbackOrders()
            ->selectRaw('payout_status, COUNT(*) as aggregate')
            ->groupBy('payout_status')
            ->pluck('aggregate', 'payout_status');

        $counts = [
            'all' => (int) $rawCounts->sum(),
            CashbackOrder::PAYOUT_PENDING => (int) ($rawCounts[CashbackOrder::PAYOUT_PENDING] ?? 0),
            CashbackOrder::PAYOUT_READY => (int) ($rawCounts[CashbackOrder::PAYOUT_READY] ?? 0),
            CashbackOrder::PAYOUT_UNLOCKED => (int) ($rawCounts[CashbackOrder::PAYOUT_UNLOCKED] ?? 0),
            CashbackOrder::PAYOUT_CANCELLED => (int) ($rawCounts[CashbackOrder::PAYOUT_CANCELLED] ?? 0),
            CashbackOrder::PAYOUT_CLAWBACK => (int) ($rawCounts[CashbackOrder::PAYOUT_CLAWBACK] ?? 0),
        ];

        $data = [
            'appSetting' => $settings,
            'orders' => $orders,
            'activeStatus' => $status,
            'counts' => $counts,
            'trackingCode' => $user->trackingCode(),
            'lastReconciledAt' => $settings->last_reconciled_at,
            'supportUrl' => $settings->support_url,
        ];

        return view('orders.index', $data);
    }
}
