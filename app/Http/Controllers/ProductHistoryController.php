<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Services\AddLiveTagClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ProductHistoryController extends Controller
{
    public function show(Request $request, string $itemId, AddLiveTagClient $client): JsonResponse
    {
        $cleanId = preg_replace('/\D+/', '', $itemId) ?? '';
        if ($cleanId === '' || strlen($cleanId) < 5 || strlen($cleanId) > 20) {
            return response()->json([
                'ok' => false,
                'error' => 'Mã sản phẩm Shopee không hợp lệ.',
            ], 422);
        }

        if (! AppSetting::current()->isShopeeDataApiConfigured()) {
            return response()->json([
                'ok' => false,
                'error' => 'Hệ thống chưa cấu hình AddLiveTag API Key.',
            ], 503);
        }

        $days = (int) $request->integer('days', 90);
        if (! in_array($days, [30, 90, 180, 365], true)) {
            $days = 90;
        }

        $isAdmin = (bool) $request->user()?->is_admin;
        $requestedType = (string) $request->string('type', 'price', strict: true);
        $type = ($isAdmin && in_array($requestedType, ['both', 'commission'], true))
            ? 'both'
            : 'price';

        $result = $client->getPriceCommissionHistory($cleanId, $type, $days, changesOnly: true);
        if (! $result['ok']) {
            $httpStatus = (int) ($result['http_status'] ?? 0);
            Log::warning('Price history lookup failed.', [
                'item_id' => $cleanId,
                'type' => $type,
                'days' => $days,
                'http_status' => $httpStatus,
                'error' => $result['error'] ?? null,
            ]);

            $rateLimited = $httpStatus === 429;

            return response()->json([
                'ok' => false,
                'error' => $rateLimited
                    ? 'Hệ thống đang giới hạn tra cứu lịch sử giá. Vui lòng thử lại sau ít phút.'
                    : 'Không tải được lịch sử giá sản phẩm. Vui lòng thử lại sau.',
            ], $rateLimited ? 429 : 502);
        }

        return response()->json([
            'ok' => true,
            'item_id' => $result['item_id'],
            'status' => $result['status'],
            'range' => $result['range'],
            'normalized' => $result['normalized'],
            'notice' => $isAdmin ? $result['notice'] : null,
            'price' => $result['price'],
            'commission' => $isAdmin ? $result['commission'] : null,
        ]);
    }
}
