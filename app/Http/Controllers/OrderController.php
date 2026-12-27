<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Services\OrderHistoryService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderController extends Controller
{
    public function index(Request $request, OrderHistoryService $history): Response
    {
        $user = $request->user();
        $filters = $history->filters($request);
        $settings = AppSetting::current();
        $counts = $history->counts($user);
        $orders = $history->groups($user, $filters)->paginate($settings->effectiveOrdersPerPage())->appends(array_filter($filters, fn ($value) => $value !== null && $value !== ''));
        $items = $history->items($user, $orders->pluck('order_id')->all());
        $data = [
            'appSetting' => $settings,
            'orders' => $orders,
            'items' => $items,
            'filters' => $filters,
            'activeStatus' => $filters['status'],
            'tabs' => OrderHistoryService::TABS,
            'counts' => $counts,
            'summary' => $history->summary($user, $counts),
            'lastReconciledAt' => $settings->last_reconciled_at,
            'supportUrl' => $settings->support_url,
            'orderSyncMeta' => $history->syncMeta($settings),
            'awaitingLinks' => $history->awaitingLinks($user),
        ];

        return response()->view($request->boolean('partial') || $request->ajax() ? 'orders._content' : 'orders.index', $data)->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function show(Request $request, OrderHistoryService $history): Response
    {
        $data = $request->validate([
            'order_id' => ['required', 'string', 'max:64'],
        ], [
            'order_id.required' => 'Vui lòng cung cấp mã đơn hàng.',
            'order_id.string' => 'Mã đơn hàng không hợp lệ.',
            'order_id.max' => 'Mã đơn hàng không hợp lệ.',
        ]);
        $items = $history->items($request->user(), [$data['order_id']], true)->get($data['order_id']);
        abort_if(! $items || $items->isEmpty(), 404);
        $settings = AppSetting::current();

        return response()->view($request->ajax() ? 'orders._detail' : 'orders.show', [
            'appSetting' => $settings,
            'orderId' => $data['order_id'],
            'items' => $items,
            'tabs' => OrderHistoryService::TABS,
            'supportUrl' => $settings->support_url,
            'orderSyncMeta' => $history->syncMeta($settings),
        ])->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function export(Request $request, OrderHistoryService $history): StreamedResponse
    {
        $user = $request->user();
        $filters = $history->filters($request);

        return response()->streamDownload(function () use ($history, $user, $filters): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [
                'Mã đơn',
                'Sản phẩm',
                'Ngày đặt (Việt Nam)',
                'Giá trị sản phẩm (VND)',
                'Trạng thái',
                'Tiền hoàn hiện tại (VND)',
                'Còn chờ (VND)',
                'Đã cộng ròng theo bản ghi (VND)',
                'Đã cộng lũy kế theo sổ ví (VND)',
                'Thu hồi lũy kế theo sổ ví (VND)',
                'Trạng thái Shopee',
                'Số lượng',
                'Thưởng thêm (VND)',
                'Ngày hoàn thành (Việt Nam)',
                'Lý do hủy / không hợp lệ',
            ], ',', '"', '');
            $history->groups($user, $filters)->chunk(100, function ($groups) use ($history, $user, $output): void {
                $items = $history->items($user, $groups->pluck('order_id')->all(), true, false);
                foreach ($groups as $group) {
                    foreach ($items->get($group->order_id, []) as $item) {
                        fputcsv($output, [
                            $history->csvCell($item->order_id),
                            $history->csvCell($item->item_name),
                            $item->ordered_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i'),
                            $item->order_amount_vnd,
                            OrderHistoryService::TABS[$item->payout_status] ?? 'Chưa xác định',
                            $item->cashback_amount_vnd,
                            $item->remaining,
                            $item->unlocked_amount_vnd,
                            $item->credited_total,
                            $item->deducted_total,
                            $history->csvCell($item->shopeeStatusLabel()),
                            max(1, (int) ($item->quantity ?? 1)),
                            max(0, (int) ($item->boost_amount_vnd ?? 0)),
                            $item->completed_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i'),
                            $history->csvCell($item->invalid_reason),
                        ], ',', '"', '');
                    }
                }
            });
            fclose($output);
        }, 'don-hang-hoan-tien.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
