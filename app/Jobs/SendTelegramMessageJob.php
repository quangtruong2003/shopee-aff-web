<?php

namespace App\Jobs;

use App\Models\AppSetting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SendTelegramMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    /**
     * @param  array<int, array<int, array<string, mixed>>>|null  $inlineKeyboard
     */
    public function __construct(
        public int|string $chatId,
        public string $htmlMessage,
        public ?array $inlineKeyboard = null,
        public bool $disableWebPagePreview = true,
    ) {}

    public function handle(): void
    {
        $token = AppSetting::current()->effectiveTelegramBotToken();
        $chatId = trim((string) $this->chatId);

        if ($token === '' || $chatId === '') {
            return;
        }

        $payload = [
            'chat_id' => $this->chatId,
            'text' => $this->htmlMessage,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => $this->disableWebPagePreview,
        ];

        if (! empty($this->inlineKeyboard)) {
            $payload['reply_markup'] = [
                'inline_keyboard' => $this->inlineKeyboard,
            ];
        }

        $response = Http::timeout(10)->post(
            "https://api.telegram.org/bot{$token}/sendMessage",
            $payload
        );

        if ($response->failed()) {
            Log::warning('Telegram sendMessage failed', [
                'chat_id' => $this->chatId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            // Retry only transient errors (429 / 5xx); ignore 400/403 (blocked bot / invalid chat).
            if ($response->status() === 429 || $response->status() >= 500) {
                $response->throw();
            }
        }
    }
}
