<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Services\TelegramBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class TelegramWebhookController extends Controller
{
    public function __construct(
        private readonly TelegramBotService $botService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $expectedSecret = AppSetting::current()->effectiveTelegramWebhookSecret();

        $providedSecret = $request->header('X-Telegram-Bot-Api-Secret-Token');
        if ($expectedSecret === '' || ! is_string($providedSecret) || ! hash_equals($expectedSecret, $providedSecret)) {
            return response()->json(['ok' => false, 'message' => 'Invalid Telegram webhook secret token.'], 403);
        }

        $payload = $request->all();
        $updateId = $payload['update_id'] ?? null;
        if (! is_int($updateId) || $updateId < 0) {
            return response()->json(['ok' => false, 'message' => 'Invalid Telegram update.'], 422);
        }

        // Claim each update before executing side effects.
        if (! Cache::add('telegram:update:'.hash('sha256', $expectedSecret).':'.$updateId, true, now()->addDays(2))) {
            return response()->json(['ok' => true]);
        }

        try {
            if (is_array($payload)) {
                $this->botService->handleUpdate($payload);
            }
        } catch (Throwable $e) {
            Log::error('Telegram webhook update handling failed', [
                'update_id' => $payload['update_id'] ?? null,
                'exception_class' => $e::class,
            ]);
        }

        // Always return HTTP 200 on valid webhook calls so Telegram does not enter retry loops.
        return response()->json(['ok' => true]);
    }
}
