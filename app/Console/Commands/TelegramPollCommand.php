<?php

namespace App\Console\Commands;

use App\Services\TelegramBotService;
use App\Services\TelegramUpdateInbox;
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

    public function handle(TelegramBotService $botService, TelegramUpdateInbox $inbox): int
    {
        // Shared storage across releases on the single LG origin. The OS
        // releases the lock if the process exits or is killed.
        $lockPath = storage_path('app/private/telegram-poll.lock');
        $lockDir = dirname($lockPath);
        if (! is_dir($lockDir) && ! @mkdir($lockDir, 0700, true) && ! is_dir($lockDir)) {
            $this->error('Không tạo được thư mục khóa polling.');

            return self::FAILURE;
        }
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            $this->error('Không tạo được khóa polling.');

            return self::FAILURE;
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                $this->error('Một tiến trình polling đang hoạt động.');

                return self::FAILURE;
            }

            return $this->poll($botService, $inbox);
        } finally {
            fclose($lock);
        }
    }

    private function poll(TelegramBotService $botService, TelegramUpdateInbox $inbox): int
    {
        if ($botService->botToken() === '') {
            $this->error('Bot Token chưa được cấu hình (hãy nhập tại Filament Admin -> Cài đặt hệ thống hoặc .env).');

            return self::FAILURE;
        }

        $webhookInfo = $botService->getWebhookInfo();
        if (empty($webhookInfo['ok'])) {
            $this->error('Không xác minh được trạng thái webhook.');

            return self::FAILURE;
        }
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
                $this->error('Polling request failed.');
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

                $updateId = $update['update_id'] ?? null;
                if (! is_int($updateId) || $updateId < 0) {
                    return self::FAILURE;
                }

                try {
                    $inbox->accept($update, $botService->botToken());
                    $offset = max($offset, $updateId + 1);
                    $this->line("Accepted update #{$updateId}");
                } catch (Throwable $e) {
                    Log::error('Telegram polling acceptance failed', [
                        'update_id' => $updateId,
                        'exception_class' => $e::class,
                    ]);
                    $this->error("Could not durably accept update #{$updateId}");

                    return self::FAILURE;
                }
            }
        } while (! $once && ! $this->shouldStop);

        return self::SUCCESS;
    }
}
