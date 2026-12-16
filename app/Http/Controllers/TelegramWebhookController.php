<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Services\TelegramUpdateInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramUpdateInbox $inbox): JsonResponse
    {
        $settings = AppSetting::current();
        $expectedSecret = $settings->effectiveTelegramWebhookSecret();
        $providedSecret = $request->header('X-Telegram-Bot-Api-Secret-Token');
        if ($expectedSecret === '' || ! is_string($providedSecret) || ! hash_equals($expectedSecret, $providedSecret)) {
            return response()->json(['ok' => false], 403);
        }

        $payload = $request->all();
        $updateId = $payload['update_id'] ?? null;
        if (! is_int($updateId) || $updateId < 0) {
            return response()->json(['ok' => false], 422);
        }

        try {
            $inbox->accept($payload, $settings->effectiveTelegramBotToken());
        } catch (Throwable $exception) {
            Log::error('Telegram update acceptance failed', ['update_id' => $updateId, 'exception_class' => $exception::class]);

            return response()->json(['ok' => false], 503);
        }

        return response()->json(['ok' => true]);
    }
}
