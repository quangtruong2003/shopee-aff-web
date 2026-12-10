<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Services\TelegramBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        if ($expectedSecret !== '') {
            $providedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

            if ($providedSecret === '' || ! hash_equals($expectedSecret, $providedSecret)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Invalid Telegram webhook secret token.',
                ], 403);
            }
        }

        $payload = $request->all();

        try {
            if (is_array($payload)) {
                $this->botService->handleUpdate($payload);
            }
        } catch (Throwable $e) {
            Log::error('Telegram webhook update handling failed', [
                'update_id' => $payload['update_id'] ?? null,
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }

        // Always return HTTP 200 on valid webhook calls so Telegram does not enter retry loops.
        return response()->json(['ok' => true]);
    }
}
