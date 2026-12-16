<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TelegramFinanceReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TelegramFinanceController extends Controller
{
    public function __construct(private TelegramFinanceReadService $finance) {}

    public function wallet(Request $request): JsonResponse
    {
        return $this->json($this->finance->wallet($this->user($request)));
    }

    public function orders(Request $request): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']]);

        return $this->json($this->finance->orders($this->user($request), $request));
    }

    public function order(Request $request): JsonResponse
    {
        $data = $request->validate(['order_id' => ['required', 'string', 'max:64']]);

        return $this->json($this->finance->order($this->user($request), $data['order_id']));
    }

    public function ledger(Request $request): JsonResponse
    {
        $request->validate(['ledger_page' => ['nullable', 'integer', 'min:1', 'max:10000'], 'withdrawal_page' => ['nullable', 'integer', 'min:1', 'max:10000']]);

        return $this->json($this->finance->ledger($this->user($request), $request));
    }

    public function transaction(Request $request, int $id): JsonResponse
    {
        return $this->json($this->finance->transaction($this->user($request), $id));
    }

    public function withdrawal(Request $request, int $id): JsonResponse
    {
        return $this->json($this->finance->withdrawal($this->user($request), $id));
    }

    private function user(Request $request): User
    {
        return $request->attributes->get('telegram_mini_user');
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data, 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
