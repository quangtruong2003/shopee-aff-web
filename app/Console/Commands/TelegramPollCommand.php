<?php

namespace App\Console\Commands;

use App\Services\TelegramBotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class TelegramPollCommand extends Command
{
    protected $signature = 'telegram:poll
        {--timeout=25 : Long-polling timeout in seconds (0-50)}
        {--once : Fetch and process a single batch of updates, then exit}
        {--drop-webhook : Automatically delete an active webhook before polling}';

    protected $description = 'Run Telegram Bot long-polling loop for local development without HTTPS webhook';

    private bool $shouldStop = false;

    public function handle(TelegramBotService $botService): int
    {
        if ($botService->botToken() === '') {
            $this->error('Bot Token chưa được cấu hình (hãy nhập tại Filament Admin -> Cài đặt hệ thống hoặc .env).');

            return self::FAILURE;
        }

        $webhookInfo = $botService->getWebhookInfo();
        $activeWebhookUrl = trim((string) ($webhookInfo['result']['url'] ?? ''));

        if ($activeWebhookUrl !== '') {
            if ($this->option('drop-webhook')) {
                $this->warn("Active webhook detected ({$activeWebhookUrl}). Deleting webhook before polling...");
                $deleted = $botService->deleteWebhook(false);

                if (empty($deleted['ok'])) {
                    $this->error('Failed to delete active webhook: '.($deleted['description'] ?? 'Unknown error'));

                    return self::FAILURE;
                }

                $this->info('Active webhook deleted.');
            } else {
                $this->warn("Telegram webhook is currently active at: {$activeWebhookUrl}");
                $this->error('Cannot run getUpdates polling while a webhook is set. Re-run with --drop-webhook or execute `php artisan telegram:set-webhook --delete`.');

                return self::FAILURE;
            }
        }

        $once = (bool) $this->option('once');
        $timeout = max(0, min(50, (int) $this->option('timeout')));
        $offset = 0;

        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, fn () => $this->shouldStop = true);
            pcntl_signal(SIGTERM, fn () => $this->shouldStop = true);
        }

        $this->info($once
            ? 'Fetching Telegram updates once...'
            : "Starting Telegram long-polling loop (timeout={$timeout}s). Press Ctrl+C to stop.");

        do {
            try {
                $response = $botService->getUpdates(
                    offset: $offset,
                    timeout: $once ? 0 : $timeout,
                );
            } catch (Throwable $e) {
                $this->error('Polling request failed: '.$e->getMessage());
                if ($once) {
                    return self::FAILURE;
                }
                sleep(3);

                continue;
            }

            if (empty($response['ok'])) {
                $description = (string) ($response['description'] ?? 'Unknown Telegram API error');
                $this->error("Telegram getUpdates error: {$description}");

                if ($once || str_contains(strtolower($description), 'conflict')) {
                    return self::FAILURE;
                }

                sleep(3);

                continue;
            }

            $updates = is_array($response['result'] ?? null) ? $response['result'] : [];

            foreach ($updates as $update) {
                if (! is_array($update)) {
                    continue;
                }

                $updateId = (int) ($update['update_id'] ?? 0);
                if ($updateId > 0) {
                    $offset = max($offset, $updateId + 1);
                }

                try {
                    $botService->handleUpdate($update);
                    $chatId = $update['message']['chat']['id'] ?? 'n/a';
                    $this->line("Processed update #{$updateId} (chat={$chatId})");
                } catch (Throwable $e) {
                    Log::error('Telegram polling update handling failed', [
                        'update_id' => $updateId,
                        'exception' => $e->getMessage(),
                    ]);
                    $this->error("Error handling update #{$updateId}: {$e->getMessage()}");
                }
            }
        } while (! $once && ! $this->shouldStop);

        return self::SUCCESS;
    }
}
