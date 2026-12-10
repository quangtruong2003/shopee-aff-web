<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Services\TelegramBotService;
use Illuminate\Console\Command;

class TelegramSetWebhookCommand extends Command
{
    protected $signature = 'telegram:set-webhook
        {--url= : Override webhook URL (defaults to APP_URL/api/telegram/webhook)}
        {--delete : Delete the currently registered Telegram webhook}
        {--drop-pending : Drop pending updates on Telegram servers}';

    protected $description = 'Register or delete the Telegram Bot webhook with secret_token verification';

    public function handle(TelegramBotService $botService): int
    {
        if ($botService->botToken() === '') {
            $this->error('Bot Token chưa được cấu hình (hãy nhập tại Filament Admin -> Cài đặt hệ thống hoặc .env).');

            return self::FAILURE;
        }

        $dropPending = (bool) $this->option('drop-pending');

        if ($this->option('delete')) {
            $response = $botService->deleteWebhook($dropPending);

            if (! empty($response['ok'])) {
                $this->info('Telegram webhook deleted successfully.');

                return self::SUCCESS;
            }

            $this->error('Failed to delete Telegram webhook: '.($response['description'] ?? 'Unknown error'));

            return self::FAILURE;
        }

        $settings = AppSetting::current(fresh: true);
        $customUrl = trim((string) ($this->option('url') ?? ''));
        $webhookUrl = $customUrl !== ''
            ? $customUrl
            : $settings->effectiveTelegramWebhookUrl();

        if (! filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
            $this->error("Invalid webhook URL: {$webhookUrl}");

            return self::FAILURE;
        }

        if (! str_starts_with(strtolower($webhookUrl), 'https://')) {
            $this->warn("Warning: Telegram requires an HTTPS webhook URL in production (got {$webhookUrl}).");
        }

        $secret = $settings->effectiveTelegramWebhookSecret();
        if ($secret === '') {
            $this->warn('Warning: Webhook Secret chưa được đặt (nên tạo trong Cài đặt hệ thống hoặc TELEGRAM_WEBHOOK_SECRET).');
        }

        $response = $botService->setWebhook(
            url: $webhookUrl,
            secretToken: $secret !== '' ? $secret : null,
            dropPendingUpdates: $dropPending,
        );

        if (! empty($response['ok'])) {
            $secretState = $secret !== '' ? 'enabled' : 'disabled';
            $this->info("Telegram webhook registered: {$webhookUrl} (secret_token: {$secretState})");

            return self::SUCCESS;
        }

        $this->error('Failed to set Telegram webhook: '.($response['description'] ?? 'Unknown error'));

        return self::FAILURE;
    }
}
