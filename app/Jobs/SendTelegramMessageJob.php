<?php

namespace App\Jobs;

use App\Models\AppSetting;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendTelegramMessageJob implements ShouldBeEncrypted, ShouldQueue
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
    ) {
        $this->onQueue('notifications');
    }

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

        try {
            $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage", $payload);
        } catch (ConnectionException) {
            Log::warning('Legacy Telegram delivery uncertain.');

            return;
        }

        if ($response->failed()) {
            Log::warning('Telegram sendMessage failed', [
                'status' => $response->status(),
            ]);

            // A 5xx or timeout is ambiguous; only a definitive rate limit is retryable.
            if ($response->status() === 429) {
                throw new RuntimeException('Telegram delivery received a retryable response.', $response->status());
            }
        }
    }
}
